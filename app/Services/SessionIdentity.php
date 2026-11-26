<?php

namespace App\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

class SessionIdentity
{
    public const KEY = 'nexa_session_identity';

    public const NONCE = 'nexa_session_nonce';

    public static function fingerprint(Authenticatable $user): string
    {
        return hash_hmac('sha256', json_encode([(string) $user->getAuthIdentifier(), $user->getAuthPassword(), $user->getRememberToken()], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public static function bind(Session $session, Authenticatable $user): void
    {
        $nonce = bin2hex(random_bytes(32));
        DB::transaction(function () use ($session, $user, $nonce): void {
            self::revoke($session);
            DB::table('session_authorizations')->insert([
                'nonce_hash' => hash('sha256', $nonce),
                'user_id' => $user->getAuthIdentifier(),
                'expires_at' => now()->timestamp + self::lifetime(),
                'created_at' => now(),
            ]);
        });
        $session->put(self::KEY, self::fingerprint($user));
        $session->put(self::NONCE, $nonce);
    }

    public static function authorized(Session $session, Authenticatable $user): bool
    {
        $hash = self::nonceHash($session);
        if ($hash === null) {
            return false;
        }
        $now = now()->timestamp;
        $record = DB::table('session_authorizations')->where('nonce_hash', $hash)->where('user_id', $user->getAuthIdentifier())->first();
        if (! $record || (int) $record->expires_at <= $now) {
            return false;
        }
        $lifetime = self::lifetime();
        $refreshAfter = min(60, max(1, intdiv($lifetime, 2)));
        if ((int) $record->expires_at <= $now + $lifetime - $refreshAfter) {
            DB::table('session_authorizations')->where('nonce_hash', $hash)->update(['expires_at' => $now + $lifetime]);
        }

        return true;
    }

    public static function revoke(Session $session): void
    {
        $hash = self::nonceHash($session);
        if ($hash !== null) {
            DB::table('session_authorizations')->where('nonce_hash', $hash)->delete();
        }
    }

    private static function lifetime(): int
    {
        return max(1, (int) config('session.lifetime')) * 60;
    }

    private static function nonceHash(Session $session): ?string
    {
        $nonce = $session->get(self::NONCE);

        return is_string($nonce) && preg_match('/\A[a-f0-9]{64}\z/D', $nonce) === 1 ? hash('sha256', $nonce) : null;
    }

    public static function keepCurrent(Authenticatable $user, string $sessionId): void
    {
        $session = app('session.store');
        $fingerprint = self::fingerprint($user);
        DB::afterCommit(function () use ($session, $sessionId, $fingerprint): void {
            if ($session->getId() === $sessionId) {
                $session->put(self::KEY, $fingerprint);
            }
        });
    }
}
