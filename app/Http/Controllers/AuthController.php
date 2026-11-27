<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Rules\AccountPassword;
use App\Services\AccountSecurity;
use App\Services\PrivateImages;
use App\Services\SessionIdentity;
use App\Services\Settings;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    private function normalizeEmail(Request $request): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => strtolower(trim($request->input('email')))]);
        }
    }

    public function register(Request $r)
    {
        $this->normalizeEmail($r);
        $data = $r->validate(['locale' => 'sometimes|in:en,my', 'name' => 'required|string|max:100', 'email' => 'required|email|max:254|unique:users', 'password' => AccountPassword::creation()]);
        $data['email'] = strtolower($data['email']);
        $user = DB::transaction(function () use ($data): User {
            $user = User::create($data);
            event(new Registered($user));

            return $user;
        });
        Auth::login($user);
        $r->session()->regenerate();
        SessionIdentity::bind($r->session(), $user);

        return response()->json($user, 201);
    }

    public function login(Request $r): User|JsonResponse
    {
        return $this->authenticate($r, false);
    }

    public function adminLogin(Request $r): User|JsonResponse
    {
        return $this->authenticate($r, true);
    }

    private function authenticate(Request $r, bool $staff): User|JsonResponse
    {
        $this->normalizeEmail($r);
        $data = $r->validate(['email' => 'required|email', 'password' => ['bail', 'required', 'string', new AccountPassword]]);
        $user = User::where('email', strtolower($data['email']))->first();
        if (! $user || ! AccountPassword::matches($data['password'], $user->password) || ($staff ? ! in_array($user->role, ['super_admin', 'admin', 'finance', 'catalog', 'support'], true) : $user->role !== 'customer')) {
            return response()->json(['message' => 'Email or password is incorrect.'], 422);
        }
        $user = app(AccountSecurity::class)->reauthenticate($user, $data['password']);
        Auth::login($user);
        $r->session()->regenerate();
        SessionIdentity::bind($r->session(), $user);

        return $user;
    }

    public function logout(Request $r)
    {
        SessionIdentity::revoke($r->session());
        Auth::guard('web')->logoutCurrentDevice();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return ['ok' => true];
    }

    public function profile(Request $r): User
    {
        $data = $r->validate(['name' => 'required|string|max:100', 'phone' => 'nullable|string|max:30', 'locale' => 'required|in:en,my', 'image' => 'sometimes|image|mimes:jpeg,png,webp|max:5120|prohibits:remove_image', 'remove_image' => 'sometimes|boolean']);
        $removeImage = $r->boolean('remove_image');
        $changesImage = $r->hasFile('image') || $removeImage;
        abort_if($changesImage && $r->user()->status !== 'active', 403, 'This account cannot change its profile picture.');
        unset($data['image'], $data['remove_image']);
        $path = $r->hasFile('image') ? PrivateImages::store($r->file('image'), 'profile-images', 512) : null;
        try {
            return DB::transaction(function () use ($r, $data, $path, $removeImage, $changesImage): User {
                $user = User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();
                abort_if($changesImage && $user->status !== 'active', 403, 'This account cannot change its profile picture.');
                $user->fill($data);
                if ($changesImage) {
                    $user->forceFill(['profile_image_path' => $removeImage ? null : $path]);
                }
                $user->save();
                if ($changesImage) {
                    Settings::audit($removeImage ? 'profile.image.removed' : 'profile.image.updated', (string) $user->id);
                }

                return $user->append(['avatar_url', 'profile_image_url']);
            });
        } catch (\Throwable $exception) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
    }

    public function preferences(Request $request): array
    {
        $data = $request->validate(['orders' => 'required|boolean', 'wallet' => 'required|boolean', 'subscriptions' => 'required|boolean', 'chat' => 'required|boolean']);
        $request->user()->forceFill(['notification_preferences' => array_map(fn ($value): bool => (bool) $value, $data)])->save();

        return ['preferences' => $request->user()->notification_preferences];
    }

    public function password(Request $r)
    {
        $d = $r->validate(['current_password' => ['bail', 'required', 'string', new AccountPassword, 'current_password'], 'password' => AccountPassword::creation()]);
        DB::transaction(function () use ($r, $d): void {
            $user = User::findOrFail($r->user()->id);
            abort_unless(AccountPassword::matches($d['current_password'], $user->password), 422, 'Your password changed. Enter your current password again.');
            $user->forceFill(['password' => $d['password'], 'pending_email' => null, 'pending_email_token' => null, 'pending_email_requested_at' => null, 'remember_token' => Str::random(60)])->save();
            Password::deleteToken($user);
            DB::table('sessions')->where('user_id', $r->user()->id)->where('id', '!=', $r->session()->getId())->delete();
            Settings::notify($r->user()->id, 'security-password:'.Str::uuid(), 'Password changed', 'Your password changed. Other sessions and pending email changes were revoked. Contact support if you did not authorize this.', '/account');
            SessionIdentity::keepCurrent($user, $r->session()->getId());
        });

        return ['ok' => true];
    }

    public function forgot(Request $r)
    {
        $this->normalizeEmail($r);
        $r->validate(['email' => 'required|email']);
        DB::transaction(fn (): string => Password::sendResetLink($r->only('email')));

        return ['message' => 'If this account exists, a reset link has been sent.'];
    }

    public function reset(Request $r)
    {
        $this->normalizeEmail($r);
        $r->validate(['token' => 'required|string|max:256', 'email' => 'required|email', 'password' => AccountPassword::creation()]);
        $status = DB::transaction(function () use ($r): string {
            return Password::reset($r->only('email', 'password', 'password_confirmation', 'token'), function (User $user, string $password): void {
                User::findOrFail($user->id)->forceFill(['password' => $password, 'pending_email' => null, 'pending_email_token' => null, 'pending_email_requested_at' => null, 'remember_token' => Str::random(60)])->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                Settings::notify($user->id, 'security-reset:'.Str::uuid(), 'Password reset completed', 'Your password was reset. Existing sessions and pending email changes were revoked. Contact support if you did not authorize this.', '/account');
            });
        });
        abort_unless($status === Password::PasswordReset, 422, __($status));

        return ['ok' => true];
    }
}
