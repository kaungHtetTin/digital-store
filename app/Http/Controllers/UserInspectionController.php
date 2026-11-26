<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserInspectionController extends Controller
{
    public function show(Request $request, string $userId): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'support']);
        $user = User::findOrFail($userId);
        $filters = $request->validate(['section' => 'nullable|in:profile,wallet,topups,orders,subscriptions,support,sessions,audit', 'page' => 'nullable|integer|min:1|max:1000000']);
        $actor = $request->user();
        $sections = ['profile'];
        if (in_array('finance.read', Permissions::abilities($actor), true)) {
            $sections[] = 'wallet';
        }
        foreach (['topups', 'orders', 'subscriptions', 'audit'] as $section) {
            if (Permissions::allows($actor, $section)) {
                $sections[] = $section;
            }
        }
        if (Permissions::allows($actor, 'chat')) {
            $sections[] = 'support';
        }
        if (in_array('users.manage', Permissions::abilities($actor), true)) {
            $sections[] = 'sessions';
        }
        $section = $filters['section'] ?? 'profile';
        abort_unless(in_array($section, $sections, true), 403);

        return DB::transaction(function () use ($request, $user, $sections, $section, $filters): array {
            $user->refresh();
            $summary = $user->only(['id', 'name', 'email', 'phone', 'locale', 'role', 'status', 'email_verified_at', 'created_at', 'closed_at', 'anonymized_at']);
            if (in_array('wallet', $sections, true)) {
                $summary['wallet'] = ['balance' => $user->balance, 'reserved' => $user->reserved, 'available' => $user->balance - $user->reserved];
            }
            if (in_array('sessions', $sections, true)) {
            }
            $query = match ($section) {
                'wallet' => DB::table('journals')->where('user_id', $user->id)->select(['id', 'reference', 'type', 'description', 'amount', 'balance_after', 'reserved_after', 'created_at']),
                'topups' => DB::table('topups')->where('user_id', $user->id)->select(['id', 'reference', 'amount', 'status', 'method_snapshot', 'transferred_at', 'created_at']),
                'orders' => DB::table('orders')->where('user_id', $user->id)->select(['id', 'reference', 'product_name', 'total', 'status', 'payment_status', 'created_at']),
                'subscriptions' => DB::table('subscriptions')->where('user_id', $user->id)->select(['id', 'reference', 'authorized_amount', 'billing_status', 'entitlement_status', 'next_due_at', 'created_at']),
                'support' => DB::table('conversations')->where('user_id', $user->id)->select(['id', 'subject', 'status', 'created_at', 'updated_at']),
                'sessions' => DB::table('sessions')->where('user_id', $user->id)->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->timestamp)->select(['id', 'user_agent', 'last_activity']),
                'audit' => $this->audit($user),
                default => null,
            };
            $records = $query?->orderByDesc($section === 'sessions' ? 'last_activity' : 'id')->orderByDesc('id')->paginate(15, ['*'], 'page', $filters['page'] ?? 1)->withQueryString();
            $records?->through(function (object $record) use ($section, $request): array {
                $row = (array) $record;
                if ($section === 'sessions') {
                    $row['current'] = $record->id === $request->session()->getId();
                    $row['last_activity'] = CarbonImmutable::createFromTimestamp($record->last_activity)->utc()->toIso8601String();
                    unset($row['id']);
                }
                if ($section === 'topups') {
                    $method = json_decode($record->method_snapshot, true);
                    $row['payment_method'] = is_array($method) && is_string($method['name'] ?? null) ? $method['name'] : null;
                    unset($row['method_snapshot']);
                }

                return $row;
            });

            return ['user' => $summary, 'sections' => $sections, 'section' => $section, 'records' => $records, 'timezone' => 'Asia/Rangoon', 'currency' => 'MMK', 'generated_at' => now()->utc()->toIso8601String()];
        });
    }

    private function audit(User $user): Builder
    {
        return DB::table('audit_logs')->select(['id', 'action', 'target', 'actor_id', 'created_at'])->where(function (Builder $events) use ($user): void {
            $events->where('actor_id', $user->id)->orWhere(function (Builder $targeted) use ($user): void {
                $targeted->where('target', (string) $user->id)->where(function (Builder $actions): void {
                    $actions->where('action', 'like', 'user.%')->orWhere('action', 'like', 'account.%')->orWhere('action', 'like', 'security.mfa.%')->orWhereIn('action', ['wallet.adjust', 'staff.create']);
                });
            });
            foreach (['order' => 'orders', 'topup' => 'topups', 'subscription' => 'subscriptions'] as $prefix => $table) {
                $events->orWhere(fn (Builder $linked) => $linked->where('action', 'like', $prefix.'.%')->whereIn('target', DB::table($table)->where('user_id', $user->id)->select('reference')));
            }
            $conversations = DB::table('conversations')->where('user_id', $user->id)->select('id');
            $events->orWhere(fn (Builder $linked) => $linked->where('action', 'chat.update')->whereIn('target', clone $conversations));
            $events->orWhere(fn (Builder $linked) => $linked->where('action', 'chat.redact')->whereIn('target', DB::table('messages')->whereIn('conversation_id', clone $conversations)->select('id')));
        });
    }
}
