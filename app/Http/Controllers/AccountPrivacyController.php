<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountPrivacy;
use App\Services\AccountSecurity;
use App\Services\AdminRecords;
use App\Services\Permissions;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccountPrivacyController extends Controller
{
    private function proof(Request $request): array
    {
        return $request->validate(['password' => 'required|string']);
    }

    public function me(Request $request, AccountPrivacy $privacy): array
    {
        $request->validate(['page' => 'nullable|integer|min:1']);
        $policy = $privacy->policy();

        return ['requests' => DB::table('account_closure_requests')->where('user_id', $request->user()->id)->latest('id')->paginate(10), 'blockers' => $privacy->blockers($request->user()), 'profile_retention' => ['enabled' => $policy['enabled'], 'days' => $policy['retention_days']]];
    }

    public function store(Request $request, AccountPrivacy $privacy): object
    {
        $data = $request->validate(['client_key' => 'required|uuid', 'reason' => 'required|string|max:1000', 'confirm_stop_renewals' => 'accepted']);

        return $privacy->request($request->user(), [...$data, ...$this->proof($request)], $request->session()->getId());
    }

    public function cancel(Request $request, int $id, AccountPrivacy $privacy): object
    {
        return $privacy->cancel($request->user(), $id);
    }

    public function index(Request $request, AdminRecords $records, AccountPrivacy $privacy): array
    {
        ShopController::permit($request, ['super_admin', 'admin']);
        $view = $request->validate(['view' => 'sometimes|in:closures,profiles'])['view'] ?? 'closures';
        $filters = $records->filters($request);
        $query = $view === 'profiles' ? User::where('status', 'closed') : DB::table('account_closure_requests as closure')->join('users as customer', 'customer.id', '=', 'closure.user_id')->select('closure.*', 'customer.name as customer_name', 'customer.email as customer_email');
        if ($view === 'profiles') {
            if (! empty($filters['search'])) {
                $query->where(fn ($group) => $group->where('name', 'like', '%'.$filters['search'].'%')->orWhere('email', 'like', '%'.$filters['search'].'%'));
            }
            if (($filters['status'] ?? '') === 'anonymized') {
                $query->whereNotNull('anonymized_at');
            } elseif (($filters['status'] ?? '') === 'retained') {
                $query->whereNull('anonymized_at');
            } elseif (($filters['status'] ?? '') === 'on_hold') {
                $query->where('privacy_hold', true);
            }
            $page = $records->dates($query, $filters, 'closed_at')->orderByDesc('id')->paginate(25)->through(fn ($user) => [...$user->only(['id', 'name', 'email', 'role', 'status', 'closed_at', 'anonymized_at', 'privacy_hold', 'privacy_hold_reason']), 'eligibility' => $privacy->eligibility($user)]);
        } else {
            if (! empty($filters['search'])) {
                $query->where(fn ($group) => $group->where('closure.reference', 'like', '%'.$filters['search'].'%')->orWhere('customer.name', 'like', '%'.$filters['search'].'%')->orWhere('customer.email', 'like', '%'.$filters['search'].'%'));
            }
            if (! empty($filters['status'])) {
                $query->where('closure.status', $filters['status']);
            }
            $page = $records->dates($query, $filters, 'closure.created_at')->orderByDesc('closure.id')->paginate(25)->through(fn ($row) => [...(array) $row, 'blockers' => $privacy->blockers(User::findOrFail($row->user_id))]);
        }

        return ['view' => $view, 'page' => $page, 'policy' => $privacy->policy()];
    }

    public function review(Request $request, int $id, AccountPrivacy $privacy): object
    {
        ShopController::permit($request, ['super_admin', 'admin']);
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'reason' => 'required|string|max:1000']);

        return $privacy->review($id, $request->user(), $data['decision'], $data['reason']);
    }

    public function policy(Request $request, AccountPrivacy $privacy): array
    {
        ShopController::permit($request, ['super_admin']);
        $data = $request->validate(['enabled' => 'required|boolean', 'retention_days' => 'nullable|integer|min:1|max:36500', 'reference' => 'required|string|max:250', 'expected_revision' => 'required|integer|min:0', 'reason' => 'required|string|max:1000']);
        abort_if($data['enabled'] && empty($data['retention_days']), 422, 'Choose an approved retention period before enabling profile anonymization.');
        $proof = $this->proof($request);

        return DB::transaction(function () use ($request, $privacy, $data, $proof): array {
            $old = $privacy->policy();
            abort_unless($old['revision'] === (int) $data['expected_revision'], 409, 'The privacy policy changed. Reload before updating it.');
            app(AccountSecurity::class)->reauthenticate($request->user(), $proof['password']);
            ShopController::permit($request, ['super_admin']);
            abort_unless(in_array('privacy.anonymize', Permissions::abilities($request->user()), true), 403);
            $policy = ['enabled' => (bool) $data['enabled'], 'retention_days' => isset($data['retention_days']) ? (int) $data['retention_days'] : null, 'reference' => $data['reference'], 'revision' => $old['revision'] + 1, 'approved_by' => $request->user()->id, 'approved_at' => now()->toIso8601String()];
            Settings::put('profile_privacy_policy', $policy);
            Settings::audit('privacy.policy_updated', 'customer_profiles', ['revision' => $policy['revision'], 'reference' => $policy['reference'], 'reason' => $data['reason']]);

            return $policy;
        });
    }

    public function hold(Request $request, User $user): array
    {
        ShopController::permit($request, ['super_admin']);
        $data = $request->validate(['hold' => 'required|boolean', 'expected_hold' => 'required|boolean', 'reason' => 'required|string|max:1000']);
        DB::transaction(function () use ($request, $user, $data): void {
            $user->refresh();
            $request->user()->refresh();
            ShopController::permit($request, ['super_admin']);
            abort_if($user->anonymized_at, 409, 'The profile was already anonymized. A hold cannot restore erased profile fields.');
            abort_unless(in_array('privacy.anonymize', Permissions::abilities($request->user()->fresh()), true), 403);
            abort_unless((bool) $user->privacy_hold === (bool) $data['expected_hold'], 409, 'The hold changed. Reload this profile before editing.');
            $user->forceFill(['privacy_hold' => (bool) $data['hold'], 'privacy_hold_reason' => $data['reason']])->save();
            Settings::audit('privacy.hold_updated', (string) $user->id, $data);
        });

        return ['ok' => true];
    }

    public function anonymize(Request $request, User $user, AccountPrivacy $privacy): User
    {
        ShopController::permit($request, ['super_admin']);
        $data = $request->validate(['client_key' => 'required|uuid', 'expected_policy_revision' => 'required|integer|min:1', 'reason' => 'required|string|max:1000', 'confirm_profile_only' => 'accepted']);

        return $privacy->anonymize($user, $request->user(), [...$data, ...$this->proof($request)], $request->session()->getId());
    }
}
