<?php

namespace App\Http\Controllers;

use App\Jobs\SendAccountSecurityEmail;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\Topup;
use App\Models\User;
use App\Rules\AccountPassword;
use App\Services\AdminRecords;
use App\Services\FinancialMaintenance;
use App\Services\Provider;
use App\Services\SessionIdentity;
use App\Services\Settings;
use App\Services\SubscriptionBilling;
use App\Services\Wallet;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class OperationsController extends Controller
{
    public function subscriptions(Request $r)
    {
        ShopController::permit($r, ['super_admin', 'admin', 'finance', 'support']);

        $records = app(AdminRecords::class);

        return $records->page('subscriptions', $records->filters($r, 'subscriptions'), $r->user());
    }

    public function pauseSubscription(Request $r, Subscription $subscription)
    {
        ShopController::permit($r, ['super_admin', 'admin']);
        $d = $r->validate(['reason' => 'required|string|max:1000']);
        app(SubscriptionBilling::class)->pause($subscription, $d['reason']);

        return $subscription;
    }

    public function resumeSubscription(Request $r, Subscription $subscription): Subscription
    {
        ShopController::permit($r, ['super_admin', 'admin']);
        $data = $r->validate(['reason' => 'required|string|max:1000']);
        app(SubscriptionBilling::class)->resumeEligibility($subscription, $data['reason']);

        return $subscription;
    }

    public function funding(Request $r, Wallet $wallet)
    {
        ShopController::permit($r, ['super_admin', 'admin', 'finance']);
        if ($r->isMethod('GET')) {
            $records = app(AdminRecords::class);

            return $records->page('funding', $records->filters($r), $r->user());
        }
        $d = $r->validate(['supplier_id' => 'sometimes|integer|exists:suppliers,id', 'reference' => 'required|string|max:100', 'currency' => 'required|in:USD,VND,USDT', 'native_amount' => 'required|numeric|gt:0', 'mmk_amount' => 'required|integer|min:1|max:100000000000', 'notes' => 'required|string|max:2000']);

        $d['supplier_id'] ??= app(Provider::class)->supplier()->id;

        return DB::transaction(function () use ($r, $d, $wallet) {
            if ($old = DB::table('provider_fundings')->where('supplier_id', $d['supplier_id'])->where('reference', $d['reference'])->first()) {
                abort_unless((string) $old->native_amount === (string) $d['native_amount'] && (int) $old->mmk_amount === (int) $d['mmk_amount'] && $old->currency === $d['currency'] && $old->notes === $d['notes'], 409, 'This reference already belongs to a different funding record.');

                return $old;
            }
            FinancialMaintenance::assertOpen();
            $id = DB::table('provider_fundings')->insertGetId([...$d, 'actor_id' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            $wallet->accounting('provider-funding:'.$id, 'provider_funding', $d['mmk_amount'], $d['reference'], 'supplier_prepaid', 'bank_clearing');
            Settings::audit('provider.funding', $d['reference'], ['currency' => $d['currency'], 'mmk' => $d['mmk_amount']]);

            return DB::table('provider_fundings')->find($id);
        });
    }

    public function staff(Request $r)
    {
        ShopController::permit($r, ['super_admin']);
        $r->merge(['email' => strtolower(trim((string) $r->input('email')))]);
        $d = $r->validate(['name' => 'required|string|max:100', 'email' => 'required|email|max:254|unique:users', 'role' => 'required|in:admin,finance,support,catalog']);

        return DB::transaction(function () use ($d): User {
            $user = User::create([...$d, 'password' => Str::random(40)]);
            Password::sendResetLink(['email' => $user->email]);
            $user->sendEmailVerificationNotification();
            Settings::audit('staff.create', (string) $user->id, ['role' => $d['role']]);

            return $user;
        });
    }

    public function history(Request $r)
    {
        $d = $r->validate(['type' => 'required|in:orders,topups,journals', 'search' => 'nullable|string|max:100', 'status' => 'nullable|string|max:50', 'from' => 'nullable|date_format:Y-m-d', 'to' => ['nullable', 'date_format:Y-m-d', ...($r->filled('from') ? ['after_or_equal:from'] : [])], 'page' => 'nullable|integer|min:1|max:1000000']);
        $table = $d['type'];
        $q = match ($table) {
            'orders' => Order::query(),'topups' => Topup::query(),default => DB::table('journals')->select(['id', 'type', 'reference', 'description', 'amount', 'balance_after', 'reserved_after', 'created_at'])
        };
        $q->where('user_id', $r->user()->id);
        if (! empty($d['search'])) {
            $q->where(function ($query) use ($d, $table): void {
                $query->where('reference', 'like', '%'.$d['search'].'%');
                if ($table === 'orders') {
                    $query->orWhere('product_name', 'like', '%'.$d['search'].'%');
                }
            });
        }
        if (! empty($d['status'])) {
            $allowed = match ($table) {
                'orders' => ['queued', 'purchasing', 'processing', 'completed', 'rejected', 'failed', 'review_required', 'refunded'],
                'topups' => ['pending', 'approved', 'rejected', 'canceled'],
                default => ['topup', 'purchase', 'reservation', 'release', 'refund', 'adjustment', 'withdrawal', 'withdrawal_reservation', 'withdrawal_release'],
            };
            abort_unless(in_array($d['status'], $allowed, true), 422, 'Choose a supported history status or transaction type.');
            $q->where($table === 'journals' ? 'type' : 'status', $d['status']);
        }
        foreach (['from' => '>=', 'to' => '<='] as $field => $op) {
            if (! empty($d[$field])) {
                $time = Carbon::parse($d[$field], 'Asia/Rangoon');
                $q->where('created_at', $op, ($field === 'to' ? $time->endOfDay() : $time->startOfDay())->utc());
            }
        }

        return $q->orderByDesc('id')->paginate(25)->withQueryString();
    }

    public function email(Request $request): array
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['password' => ['bail', 'required', 'string', new AccountPassword, 'current_password'], 'email' => 'required|email|max:254|unique:users']);
        abort_unless($request->user()->status === 'active', 403);
        DB::transaction(function () use ($request, $data): void {
            $user = User::findOrFail($request->user()->id);
            abort_unless($user->status === 'active' && AccountPassword::matches($data['password'], $user->password), 422, 'Re-enter your current password to authorize this change.');
            $token = Str::random(64);
            $user->forceFill(['pending_email' => $data['email'], 'pending_email_token' => hash('sha256', $token), 'pending_email_requested_at' => now()])->save();
            $url = URL::temporarySignedRoute('email.change', now()->addMinutes(30), ['user' => $user->id, 'email' => $data['email'], 'token' => $token]);
            SendAccountSecurityEmail::dispatch($data['email'], 'Confirm your new email', 'Open this link while signed in to confirm your email change. It expires in 30 minutes: '.$url)->beforeCommit();
            Settings::audit('user.email_change_requested', (string) $user->id);
        });

        return ['ok' => true];
    }

    public function cancelEmail(Request $request): array
    {
        User::whereKey($request->user()->id)->update(['pending_email' => null, 'pending_email_token' => null, 'pending_email_requested_at' => null]);

        return ['ok' => true];
    }

    public function confirmEmail(Request $request, User $user): array
    {
        abort_unless($request->user()->id === $user->id && $user->status === 'active', 403);
        $data = $request->validate(['email' => 'required|email|max:254|unique:users', 'token' => 'required|string|size:64']);
        DB::transaction(function () use ($request, $user, $data): void {
            $user = User::findOrFail($user->id);
            abort_unless($user->status === 'active', 403);
            abort_if(User::where('email', $data['email'])->exists(), 422, 'This email address is already in use.');
            abort_unless($user->pending_email === $data['email'] && $user->pending_email_token && hash_equals($user->pending_email_token, hash('sha256', $data['token'])) && $user->pending_email_requested_at?->isAfter(now()->subMinutes(30)), 409, 'This email change is no longer pending. Request a new confirmation from account settings.');
            $oldEmail = $user->email;
            Password::deleteToken($user);
            $user->forceFill(['email' => $data['email'], 'email_verified_at' => now(), 'pending_email' => null, 'pending_email_token' => null, 'pending_email_requested_at' => null, 'remember_token' => Str::random(60)])->save();
            Password::deleteToken($user);
            DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
            Settings::audit('user.email_change', (string) $user->id);
            Settings::notify($user->id, 'security-email:'.Str::uuid(), 'Email address changed', 'Your email address was updated. Other sessions have been signed out. Contact support immediately if you did not authorize this.', '/account');
            SendAccountSecurityEmail::dispatch($oldEmail, 'Your account email changed', 'Your '.Settings::storeName().' account email was changed. Contact store support immediately if you did not authorize this action.')->beforeCommit();
            SessionIdentity::keepCurrent($user, $request->session()->getId());
        });

        return ['ok' => true];
    }
}
