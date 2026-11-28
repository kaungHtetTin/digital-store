<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountSecurity;
use App\Services\FinancialMaintenance;
use App\Services\Settings;
use App\Services\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

class WithdrawalController extends Controller
{
    public function index(Request $request): array
    {
        $admin = $request->is('api/v1/admin/*');
        if ($admin) {
            ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        }
        $filters = $request->validate([
            'status' => 'nullable|in:pending,processing,paid,rejected,canceled',
            'search' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:1000000',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
        ]);
        $query = DB::table('withdrawals')->join('users', 'users.id', '=', 'withdrawals.user_id')->select('withdrawals.*', 'users.name as customer_name', 'users.email as customer_email');
        if (! $admin) {
            $query->where('user_id', $request->user()->id);
        }
        if (! empty($filters['status'])) {
            $query->where('withdrawals.status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $query->where(function ($query) use ($filters, $admin): void {
                $query->where('reference', 'like', '%'.$filters['search'].'%');
                if ($admin) {
                    $query->orWhere('users.name', 'like', '%'.$filters['search'].'%')->orWhere('users.email', 'like', '%'.$filters['search'].'%');
                }
            });
        }
        foreach (['from' => '>=', 'to' => '<='] as $field => $operator) {
            if (! empty($filters[$field])) {
                $time = CarbonImmutable::parse($filters[$field], 'Asia/Rangoon');
                $query->where('withdrawals.created_at', $operator, ($field === 'to' ? $time->endOfDay() : $time->startOfDay())->utc());
            }
        }
        $page = $query->orderByDesc('withdrawals.id')->paginate(25);
        $page->setCollection($page->getCollection()->map(fn (stdClass $row): array => $this->present($row)));

        return $page->toArray();
    }

    public function store(Request $request, Wallet $wallet): JsonResponse
    {
        ShopController::permit($request, ['customer']);
        ShopController::money($request);
        $data = $request->validate([
            'amount' => 'required|integer|min:1|max:100000000000',
            'provider' => 'required|string|max:100', 'account_name' => 'required|string|max:100',
            'account_number' => 'required|string|max:100', 'client_key' => 'required|uuid',
        ]);
        $destination = array_intersect_key($data, array_flip(['provider', 'account_name', 'account_number']));
        $hash = hash('sha256', json_encode([(int) $data['amount'], $destination]));

        return DB::transaction(function () use ($request, $wallet, $data, $destination, $hash): JsonResponse {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if ($old = DB::table('withdrawals')->where('user_id', $user->id)->where('client_key', $data['client_key'])->first()) {
                abort_unless(hash_equals($old->request_hash, $hash), 409, 'This request key belongs to different withdrawal details.');

                return response()->json($this->present($old));
            }
            FinancialMaintenance::assertOpen();
            abort_unless($user->role === 'customer' && $user->status === 'active' && $user->hasVerifiedEmail(), 403);
            $reference = 'WD-'.Str::upper(Str::random(12));
            $id = DB::table('withdrawals')->insertGetId([
                'user_id' => $user->id, 'reference' => $reference, 'client_key' => $data['client_key'],
                'request_hash' => $hash, 'amount' => (int) $data['amount'],
                'destination' => Crypt::encryptString(json_encode($destination)),
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $wallet->post($user, 'withdrawal:reserve:'.$id, 'withdrawal_reservation', (int) $data['amount'], $reference, 'Funds reserved for withdrawal', 0, (int) $data['amount'], 'wallet:'.$user->id.':available', 'wallet:'.$user->id.':reserved');
            Settings::audit('withdrawal.requested', $reference, ['amount' => (int) $data['amount']]);
            Settings::notify($user->id, 'withdrawal:requested:'.$id, 'Withdrawal requested', number_format($data['amount']).' MMK is reserved for your withdrawal. Awaiting manual review.', '/wallet');
            foreach (User::where('status', 'active')->whereIn('role', ['super_admin', 'admin', 'finance'])->pluck('id') as $reviewer) {
                Settings::notify($reviewer, 'withdrawal:review:'.$id.':'.$reviewer, 'Withdrawal awaiting review', $reference.' - '.number_format($data['amount']).' MMK. Review the payout destination in withdrawal management.', '/admin/withdrawals');
            }

            return response()->json($this->present(DB::table('withdrawals')->find($id)), 201);
        });
    }

    public function cancel(Request $request, int $withdrawal, Wallet $wallet): array
    {
        ShopController::permit($request, ['customer']);

        return DB::transaction(function () use ($request, $withdrawal, $wallet): array {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $row = DB::table('withdrawals')->where('id', $withdrawal)->where('user_id', $user->id)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->status === 'canceled') {
                return $this->present($row);
            }
            abort_unless($row->status === 'pending', 409, 'Only pending withdrawals can be canceled. Contact support if processing has started.');
            $this->release($row, $user, $wallet, 'canceled');
            DB::table('withdrawals')->where('id', $withdrawal)->update(['status' => 'canceled', 'processed_at' => now(), 'updated_at' => now()]);
            Settings::audit('withdrawal.canceled', $row->reference);

            return $this->present(DB::table('withdrawals')->find($withdrawal));
        });
    }

    public function review(Request $request, int $withdrawal, Wallet $wallet): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        $data = $request->validate([
            'status' => 'required|in:processing,paid,rejected', 'expected_status' => 'required|in:pending,processing',
            'reason' => 'required|string|max:1000', 'password' => 'required|string|max:1024',
            'transfer_reference' => 'required_if:status,paid|nullable|string|max:150',
            'confirm_no_transfer' => 'sometimes|boolean', 'client_key' => 'required|uuid',
        ]);
        app(AccountSecurity::class)->reauthenticate($request->user(), $data['password']);
        $hash = hash('sha256', json_encode([$withdrawal, $data['status'], $data['expected_status'], $data['reason'], $data['transfer_reference'] ?? null, (bool) ($data['confirm_no_transfer'] ?? false)]));

        return DB::transaction(function () use ($request, $withdrawal, $wallet, $data, $hash): array {
            $owner = DB::table('withdrawals')->where('id', $withdrawal)->value('user_id');
            abort_unless($owner, 404);
            $user = User::whereKey($owner)->lockForUpdate()->firstOrFail();
            $row = DB::table('withdrawals')->where('id', $withdrawal)->lockForUpdate()->first();
            if ($event = DB::table('withdrawal_events')->where('client_key', $data['client_key'])->first()) {
                abort_unless($event->actor_id === $request->user()->id && hash_equals($event->request_hash, $hash), 409, 'This decision key already belongs to a different operation.');

                return $this->present($row);
            }
            abort_unless($row->status === $data['expected_status'], 409, 'Withdrawal status changed. Reload the request before continuing.');
            abort_unless($row->status !== 'processing' || $row->reviewer_id === $request->user()->id, 409, 'This withdrawal is assigned to another reviewer. The assigned reviewer must finish or reject it.');
            if ($data['status'] === 'processing') {
                abort_unless($row->status === 'pending', 409, 'This withdrawal is already being processed.');
            } elseif ($data['status'] === 'paid') {
                abort_unless($row->status === 'processing', 409, 'Start processing before recording payment.');
                $wallet->post($user, 'withdrawal:paid:'.$row->id, 'withdrawal', (int) $row->amount, $row->reference, 'Withdrawal paid', -(int) $row->amount, -(int) $row->amount, 'wallet:'.$user->id.':reserved', 'bank_clearing');
            } else {
                abort_unless($data['confirm_no_transfer'] ?? false, 422, 'Confirm that no transfer was sent before releasing these funds.');
                $this->release($row, $user, $wallet, 'rejected');
            }
            DB::table('withdrawals')->where('id', $withdrawal)->update([
                'status' => $data['status'], 'reason' => $data['reason'],
                'transfer_reference' => $data['status'] === 'paid' ? Crypt::encryptString($data['transfer_reference']) : null,
                'reviewer_id' => $request->user()->id,
                'processed_at' => $data['status'] === 'processing' ? null : now(), 'updated_at' => now(),
            ]);
            DB::table('withdrawal_events')->insert(['withdrawal_id' => $withdrawal, 'actor_id' => $request->user()->id, 'client_key' => $data['client_key'], 'request_hash' => $hash, 'status' => $data['status'], 'reason' => $data['reason'], 'created_at' => now()]);
            Settings::audit('withdrawal.'.$data['status'], $row->reference, ['amount' => (int) $row->amount]);
            Settings::notify($user->id, 'withdrawal:'.$data['status'].':'.$row->id, 'Withdrawal '.$data['status'], number_format($row->amount).' MMK. '.$data['reason'], '/wallet');

            return $this->present(DB::table('withdrawals')->find($withdrawal));
        });
    }

    private function release(stdClass $row, User $user, Wallet $wallet, string $status): void
    {
        $wallet->post($user, 'withdrawal:release:'.$row->id, 'withdrawal_release', (int) $row->amount, $row->reference, 'Withdrawal '.$status.'; reserved funds released', 0, -(int) $row->amount, 'wallet:'.$user->id.':reserved', 'wallet:'.$user->id.':available');
    }

    private function present(stdClass $row): array
    {
        return [
            'id' => (int) $row->id, 'reference' => $row->reference, 'amount' => (int) $row->amount,
            'destination' => json_decode(Crypt::decryptString($row->destination), true),
            'status' => $row->status, 'reason' => $row->reason, 'reviewer_id' => $row->reviewer_id,
            'transfer_reference' => $row->transfer_reference ? Crypt::decryptString($row->transfer_reference) : null,
            'created_at' => $row->created_at, 'updated_at' => $row->updated_at, 'processed_at' => $row->processed_at,
            'customer_name' => $row->customer_name ?? null, 'customer_email' => $row->customer_email ?? null,
        ];
    }
}
