<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class StaffAuthLinkController extends Controller
{
    public function send(Request $request, string $userId): JsonResponse
    {
        ShopController::permit($request, ['super_admin', 'admin']);
        abort_unless($request->user()->hasVerifiedEmail(), 403, 'Verify your email before requesting account links.');
        $data = $request->validate(['kind' => 'required|in:verification,password_reset', 'reason' => 'required|string|max:1000', 'client_key' => 'required|uuid', 'email' => 'prohibited', 'to' => 'prohibited', 'recipient' => 'prohibited', 'subject' => 'prohibited', 'body' => 'prohibited', 'password' => 'prohibited', 'new_password' => 'prohibited', 'role' => 'prohibited', 'status' => 'prohibited', 'balance' => 'prohibited', 'email_verified_at' => 'prohibited']);
        try {
            $result = DB::transaction(function () use ($request, $userId, $data): array {
                $actor = $request->user()->refresh();
                ShopController::permit($request, ['super_admin', 'admin']);
                abort_unless($actor->hasVerifiedEmail(), 403, 'Verify your email before requesting account links.');
                $user = User::findOrFail($userId);
                abort_unless($actor->role === 'super_admin' || $user->role === 'customer', 403, 'Only a super administrator may request links for staff accounts.');
                $action = $data['kind'] === 'verification' ? 'user.verification_link' : 'user.password_reset_link';
                $old = DB::table('audit_logs')->whereIn('action', ['user.verification_link', 'user.password_reset_link'])->where('details->client_key', $data['client_key'])->first();
                if ($old) {
                    $details = json_decode($old->details, true);
                    abort_unless($old->actor_id === $actor->id && $old->target === (string) $user->id && $old->action === $action && ($details['reason'] ?? null) === $data['reason'], 409, 'This link request key belongs to a different operation.');

                    return $this->receipt($user, $data['kind'], $details['outcome'], true);
                }
                abort_unless($user->status === 'active' && ! $user->anonymized_at, 422, 'Account links require an active retained account.');
                $outcome = 'already_verified';
                if ($data['kind'] !== 'verification' || ! $user->hasVerifiedEmail()) {
                    $window = DB::table('audit_logs')->where('target', (string) $user->id)->whereIn('action', ['user.verification_link', 'user.password_reset_link'])->where('details->outcome', 'queued')->where('created_at', '>', now()->subMinutes(10));
                    if ((clone $window)->count() >= 2) {
                        $oldest = (clone $window)->min('created_at');
                        $this->throttle('Two account links were already queued for this user. Retry later.', max(1, CarbonImmutable::parse($oldest, 'UTC')->addMinutes(10)->timestamp - now()->timestamp));
                    }
                    if ($data['kind'] === 'verification') {
                        $user->sendEmailVerificationNotification();
                    } else {
                        $status = Password::sendResetLink(['email' => $user->email]);
                        if ($status === Password::RESET_THROTTLED) {
                            $this->throttle('A password reset link was recently requested. Retry later.', max(1, (int) config('auth.passwords.'.config('auth.defaults.passwords').'.throttle', 60)));
                        }
                        if ($status !== Password::RESET_LINK_SENT) {
                            throw new \RuntimeException('Account reset notification was not queued.');
                        }
                    }
                    $outcome = 'queued';
                }
                Settings::audit($action, (string) $user->id, ['reason' => $data['reason'], 'client_key' => $data['client_key'], 'outcome' => $outcome]);

                return $this->receipt($user, $data['kind'], $outcome, false);
            });

            return response()->json($result);
        } catch (HttpExceptionInterface|HttpResponseException|ModelNotFoundException|ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            return response()->json(['message' => 'The account link could not be queued. Retry the same request.'], 503);
        }
    }

    private function receipt(User $user, string $kind, string $outcome, bool $replayed): array
    {
        return ['ok' => true, 'user_id' => $user->id, 'kind' => $kind, 'result' => $outcome, 'replayed' => $replayed];
    }

    private function throttle(string $message, int $seconds): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], 429, ['Retry-After' => (string) $seconds]));
    }
}
