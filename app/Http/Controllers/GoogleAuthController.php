<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SessionIdentity;
use App\Services\Settings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;

class GoogleAuthController extends Controller
{
    public function redirect(Request $request): RedirectResponse
    {
        $staff = $request->query('workspace') === 'staff';
        if ($staff || ($request->user() && $request->user()->role !== 'customer')) {
            return $this->failure(true, 'customers_only');
        }
        if (! config('services.google.client_id') || ! config('services.google.client_secret')) {
            return $this->failure($staff, 'unavailable');
        }
        $link = $request->boolean('link');
        if ($link && (! $request->user() || $request->user()->status !== 'active')) {
            return $this->failure($staff, 'sign_in_first');
        }
        $request->session()->put('google_auth', [
            'staff' => $staff,
            'link' => $link,
            'identity' => $request->user()?->id,
            'at' => now()->timestamp,
            'destination' => $this->destination($request->query('redirect'), $staff),
            'locale' => in_array($request->query('locale'), ['en', 'my'], true) ? $request->query('locale') : 'en',
        ]);

        return Socialite::driver('google')->with(['prompt' => 'select_account'])->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        $context = $request->session()->pull('google_auth');
        $staff = (bool) ($context['staff'] ?? false);
        if ($staff || ($request->user() && $request->user()->role !== 'customer')) {
            return $this->failure(true, 'customers_only');
        }
        if (! is_array($context) || ($context['at'] ?? 0) < now()->subMinutes(10)->timestamp || ($context['identity'] ?? null) !== $request->user()?->id) {
            return $this->failure($staff, 'expired');
        }
        if ($request->has('error')) {
            $request->session()->forget('state');

            return $this->failure($staff, 'cancelled');
        }
        try {
            $google = Socialite::driver('google')->user();
        } catch (InvalidStateException) {
            return $this->failure($staff, 'expired');
        } catch (\Exception) {
            return $this->failure($staff, 'failed');
        }
        $email = strtolower(trim((string) $google->getEmail()));
        $googleId = (string) $google->getId();
        if (($google->user['email_verified'] ?? false) !== true || ! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || $googleId === '' || strlen($googleId) > 255) {
            return $this->failure($staff, 'unverified');
        }
        try {
            $user = DB::transaction(function () use ($request, $context, $google, $email, $googleId): User {
                $user = User::where('google_id', $googleId)->lockForUpdate()->first();
                if ($context['link']) {
                    $current = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                    if ($current->role !== 'customer' || $current->status !== 'active' || strtolower($current->email) !== $email || ($user && $user->id !== $current->id) || ($current->google_id && $current->google_id !== $googleId)) {
                        throw ValidationException::withMessages(['google' => 'link_mismatch']);
                    }
                    $current->forceFill(['google_id' => $googleId, 'google_avatar_url' => User::validatedGoogleAvatarUrl($google->getAvatar()), 'email_verified_at' => $current->email_verified_at ?? now()])->save();
                    Settings::audit('security.google.connected', (string) $current->id);

                    return $current;
                }
                if (! $user) {
                    if (User::where('email', $email)->exists()) {
                        throw ValidationException::withMessages(['google' => 'account_exists']);
                    }
                    $user = new User;
                    $user->forceFill([
                        'name' => Str::limit(trim((string) $google->getName()) ?: Str::before($email, '@'), 100, ''),
                        'email' => $email,
                        'email_verified_at' => now(),
                        'password' => Str::random(64),
                        'google_id' => $googleId,
                        'locale' => $context['locale'],
                        'role' => 'customer',
                        'status' => 'active',
                    ])->save();
                }
                if ($user->status !== 'active') {
                    throw ValidationException::withMessages(['google' => 'inactive']);
                }
                if ($user->role !== 'customer') {
                    throw ValidationException::withMessages(['google' => 'wrong_workspace']);
                }
                $user->forceFill(['google_avatar_url' => User::validatedGoogleAvatarUrl($google->getAvatar())])->save();

                return $user;
            });
        } catch (ValidationException $exception) {
            return $this->failure($staff, $exception->errors()['google'][0]);
        } catch (UniqueConstraintViolationException) {
            return $this->failure($staff, 'account_exists');
        }
        Auth::login($user);
        $request->session()->regenerate();
        SessionIdentity::bind($request->session(), $user);

        return redirect($context['link'] ? '/account?google_connected=1' : $this->destination($context['destination'], $staff));
    }

    private function failure(bool $staff, string $reason): RedirectResponse
    {
        return redirect()->route($staff ? 'admin.login' : 'login', ['google_error' => $reason]);
    }

    private function destination(mixed $requested, bool $staff): string
    {
        $fallback = $staff ? '/admin' : '/';
        if (! is_string($requested) || preg_match('/[\\\\\x00-\x1f\x7f]/', $requested)) {
            return $fallback;
        }
        $path = preg_split('/[?#]/', $requested)[0];
        $allowed = $staff
            ? preg_match('#^/admin(?:/[a-z-]+)?$#D', $path) && ! in_array($path, ['/admin/login', '/admin/forgot-password'], true)
            : preg_match('#^/(?:wallet|orders(?:/\d+)?|subscriptions|account|notifications|chat|products/[a-z0-9-]+)?$#D', $path);

        return $allowed ? $requested : $fallback;
    }
}
