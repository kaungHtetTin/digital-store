<?php

namespace App\Services;

use App\Jobs\SendAccountSecurityEmail;
use App\Models\Subscription;
use App\Models\User;
use App\Rules\AccountPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AccountPrivacy
{
    public function policy(): array
    {
        return Settings::get('profile_privacy_policy', ['enabled' => false, 'retention_days' => null, 'reference' => '', 'revision' => 0]);
    }

    public function blockers(User $user): array
    {
        $reasons = [];
        if ($user->balance !== 0 || $user->reserved !== 0) {
            $reasons[] = 'Wallet funds and reservations must be resolved before closure.';
        }
        if (DB::table('withdrawals')->where('user_id', $user->id)->whereIn('status', ['pending', 'processing'])->exists()) {
            $reasons[] = 'A withdrawal request is still awaiting completion.';
        }
        if (DB::table('topups')->where('user_id', $user->id)->where('status', 'pending')->exists()) {
            $reasons[] = 'A top-up request is still awaiting review.';
        }
        if (DB::table('orders')->where('user_id', $user->id)->where(fn ($query) => $query->where('payment_status', 'reserved')->orWhereIn('status', ['queued', 'purchasing', 'processing', 'review_required'])->orWhereIn('fulfillment_status', ['awaiting_supplier', 'exception']))->exists()) {
            $reasons[] = 'A purchase or supplier outcome remains unresolved.';
        }
        if (DB::table('subscriptions')->where('user_id', $user->id)->where('period_end', '>', now())->exists()) {
            $reasons[] = 'A paid subscription period has not expired.';
        }
        if (DB::table('conversations')->where('user_id', $user->id)->whereIn('status', ['open', 'waiting_for_customer'])->exists()) {
            $reasons[] = 'A support conversation still needs resolution.';
        }
        if ($user->role === 'super_admin' && User::where('role', 'super_admin')->where('status', 'active')->where('id', '!=', $user->id)->doesntExist()) {
            $reasons[] = 'The last active super administrator must be preserved.';
        }

        return $reasons;
    }

    public function request(User $user, #[\SensitiveParameter] array $data, string $session): object
    {
        return DB::transaction(function () use ($user, $data): object {
            $user->refresh();
            abort_unless($user->role === 'customer' && $user->status !== 'closed', 422, 'Staff account closure requires an administrator.');
            abort_unless(AccountPassword::matches($data['password'], $user->password), 422, 'Enter your current password to request closure.');
            if ($old = DB::table('account_closure_requests')->where('user_id', $user->id)->where('client_key', $data['client_key'])->first()) {
                abort_unless($old->reason === $data['reason'], 409, 'This key already belongs to a different closure request.');

                return $old;
            }
            abort_if(DB::table('account_closure_requests')->where('user_id', $user->id)->where('status', 'pending')->exists(), 409, 'A closure request is already pending.');
            app(AccountSecurity::class)->reauthenticate($user, $data['password']);
            $id = DB::table('account_closure_requests')->insertGetId(['user_id' => $user->id, 'reference' => 'CL-'.Str::upper(Str::random(10)), 'client_key' => $data['client_key'], 'reason' => $data['reason'], 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            $this->stopRenewals($user);
            Settings::audit('account.closure_requested', (string) $user->id, ['request_id' => $id]);
            Settings::notify($user->id, 'closure-request:'.$id, 'Account closure requested', 'Future automatic renewals have stopped. Staff will review wallet funds, outstanding purchases and support before closing your account.', '/account');

            return DB::table('account_closure_requests')->find($id);
        });
    }

    public function cancel(User $user, int $id): object
    {
        return DB::transaction(function () use ($user, $id): object {
            $row = DB::table('account_closure_requests')->where('user_id', $user->id)->where('id', $id)->first();
            abort_unless($row, 404);
            if ($row->status === 'canceled') {
                return $row;
            }
            abort_unless($row->status === 'pending', 409, 'This request has already been reviewed.');
            DB::table('account_closure_requests')->where('id', $id)->update(['status' => 'canceled', 'updated_at' => now()]);
            Settings::audit('account.closure_canceled', (string) $user->id, ['request_id' => $id]);

            return DB::table('account_closure_requests')->find($id);
        });
    }

    public function review(int $id, User $actor, string $decision, string $reason): object
    {
        return DB::transaction(function () use ($id, $actor, $decision, $reason): object {
            $this->authorize($actor, 'privacy.review');
            $row = DB::table('account_closure_requests')->find($id);
            abort_unless($row, 404);
            $status = $decision === 'approve' ? 'closed' : 'rejected';
            if ($row->status !== 'pending') {
                abort_unless($row->status === $status && $row->reviewed_by === $actor->id && $row->review_reason === $reason, 409, 'This closure request has already changed.');

                return $row;
            }
            $user = User::findOrFail($row->user_id);
            if ($decision === 'approve') {
                $this->close($user, $reason);
            } else {
                Settings::notify($user->id, 'closure-rejected:'.$id, 'Account closure needs review', $reason.' Automatic renewal remains off; you can review and enable it explicitly.', '/account');
            }
            DB::table('account_closure_requests')->where('id', $id)->update(['status' => $status, 'reviewed_by' => $actor->id, 'review_reason' => $reason, 'reviewed_at' => now(), 'updated_at' => now()]);
            Settings::audit('account.closure_reviewed', (string) $user->id, ['request_id' => $id, 'decision' => $decision, 'reason' => $reason]);

            return DB::table('account_closure_requests')->find($id);
        });
    }

    public function close(User $user, string $reason): void
    {
        DB::transaction(function () use ($user, $reason): void {
            $user->refresh();
            $blockers = $this->blockers($user);
            abort_if($blockers !== [], 422, implode(' ', $blockers));
            if ($user->status === 'closed') {
                return;
            }
            $this->stopRenewals($user);
            $user->forceFill(['status' => 'closed', 'closed_at' => now(), 'remember_token' => Str::random(60), 'pending_email' => null, 'pending_email_token' => null, 'pending_email_requested_at' => null])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table('account_closure_requests')->where('user_id', $user->id)->where('status', 'pending')->update(['status' => 'closed', 'reviewed_by' => auth()->id(), 'review_reason' => $reason, 'reviewed_at' => now(), 'updated_at' => now()]);
            SendAccountSecurityEmail::dispatch($user->email, 'Account closed', 'Your '.Settings::storeName().' account was closed after review. Financial and support records are retained according to store policy. Contact store support about retained records or reopening.')->beforeCommit();
            Settings::audit('account.closed', (string) $user->id, ['reason' => $reason]);
        });
    }

    private function stopRenewals(User $user): void
    {
        foreach (Subscription::where('user_id', $user->id)->where('auto_renew', true)->get() as $subscription) {
            app(SubscriptionBilling::class)->consent($subscription, false);
        }
    }

    public function eligibility(User $user): array
    {
        $policy = $this->policy();
        $reasons = $this->blockers($user);
        if ($user->anonymized_at) {
            $reasons[] = 'The profile is already anonymized.';
        }
        if ($user->role !== 'customer') {
            $reasons[] = 'Staff profiles require a separate retention process.';
        }
        if ($user->status !== 'closed' || ! $user->closed_at) {
            $reasons[] = 'The account must be closed with a recorded closure date.';
        }
        if (! $policy['enabled'] || empty($policy['reference']) || empty($policy['retention_days'])) {
            $reasons[] = 'Profile anonymization is disabled until a retention policy is configured.';
        } elseif (! $user->closed_at || $user->closed_at->gt(now()->subDays($policy['retention_days']))) {
            $reasons[] = 'The configured profile retention period has not elapsed.';
        }
        if ($user->privacy_hold) {
            $reasons[] = 'An investigation or retention hold prevents anonymization.';
        }

        return ['eligible' => $reasons === [], 'reasons' => $reasons];
    }

    public function anonymize(User $user, User $actor, #[\SensitiveParameter] array $data, string $session): User
    {
        return DB::transaction(function () use ($user, $actor, $data): User {
            $user->refresh();
            $this->authorize($actor, 'privacy.anonymize');
            abort_unless(AccountPassword::matches($data['password'], $actor->password), 422, 'Enter your current password to authorize this action.');
            $operation = hash('sha256', json_encode([$user->id, $actor->id, (int) $data['expected_policy_revision'], $data['reason']]));
            if ($user->anonymized_at) {
                $receipt = DB::table('audit_logs')->where('action', 'account.profile_anonymized')->where('target', (string) $user->id)->latest('id')->first();
                abort_unless($user->profile_anonymization_key === $data['client_key'] && $receipt && (json_decode($receipt->details, true)['operation_hash'] ?? null) === $operation, 409, 'The profile was already anonymized by another operation.');

                return $user;
            }
            abort_if(User::where('profile_anonymization_key', $data['client_key'])->where('id', '!=', $user->id)->exists(), 409, 'This operation key belongs to another profile.');
            abort_unless($this->policy()['revision'] === (int) $data['expected_policy_revision'], 409, 'The privacy policy changed. Review the current policy before anonymizing.');
            $eligibility = $this->eligibility($user);
            abort_unless($eligibility['eligible'], 422, implode(' ', $eligibility['reasons']));
            app(AccountSecurity::class)->reauthenticate($actor, $data['password']);
            $email = $user->email;
            $user->forceFill(['name' => 'Closed account #'.$user->id, 'email' => 'closed-'.$user->id.'-'.Str::lower(Str::random(12)).'@accounts.invalid', 'phone' => null, 'google_id' => null, 'google_avatar_url' => null, 'profile_image_path' => null, 'password' => Str::random(64), 'email_verified_at' => null, 'remember_token' => Str::random(60), 'pending_email' => null, 'pending_email_token' => null, 'pending_email_requested_at' => null, 'two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null, 'two_factor_last_step' => null, 'two_factor_setup_expires_at' => null, 'notification_preferences' => ['orders' => false, 'wallet' => false, 'subscriptions' => false, 'chat' => false], 'anonymized_at' => now(), 'profile_anonymization_key' => $data['client_key']])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            Settings::audit('account.profile_anonymized', (string) $user->id, ['policy' => $this->policy()['reference'], 'policy_revision' => $this->policy()['revision'], 'reason' => $data['reason'], 'operation_hash' => $operation]);

            return $user;
        });
    }

    private function authorize(User $actor, string $ability): void
    {
        $actor->refresh();
        abort_unless(in_array($ability, Permissions::abilities($actor), true), 403);
    }
}
