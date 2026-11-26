<?php

namespace App\Services;

use App\Jobs\SendShopEmail;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class Settings
{
    public static function get(string $key, mixed $default = null): mixed
    {
        $v = DB::table('settings')->where('key', $key)->value('value');

        return $v === null ? $default : json_decode(Crypt::decryptString($v), true);
    }

    public static function put(string $key, mixed $value): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => Crypt::encryptString(json_encode($value)), 'updated_at' => now(), 'created_at' => now()]);
    }

    public static function demo(): bool
    {
        return config('shop.demo') && app()->environment(['local', 'testing']);
    }

    public static function audit(string $action, string $target, array $details = []): void
    {
        DB::table('audit_logs')->insert(['actor_id' => auth()->id(), 'action' => $action, 'target' => $target, 'details' => json_encode($details), 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function notify(int $user, string $event, string $title, string $body, string $link): void
    {
        DB::transaction(function () use ($user, $event, $title, $body, $link) {
            $inserted = DB::table('shop_notifications')->insertOrIgnore(['user_id' => $user, 'event_key' => $event, 'title' => $title, 'body' => $body, 'link' => $link, 'created_at' => now(), 'updated_at' => now()]);
            if ($inserted) {
                SendShopEmail::dispatch($event)->delay(str_starts_with($event, 'chat:') ? now()->addMinutes(self::supportReplyEmailDelay()) : now())->beforeCommit();
            }
        });
    }

    public static function supportReplyEmailDelay(): int
    {
        return max(1, min(1440, (int) self::get('support_reply_email_delay_minutes', 5)));
    }

    public static function storefront(): array
    {
        return ['financial_maintenance' => FinancialMaintenance::active(), 'name' => self::storeName(), 'logo_url' => StoreBranding::logoUrl(), 'help_content' => self::get('help_content', ''), 'support_contact' => self::get('support_contact', ''), 'support_hours' => self::get('support_hours', 'Monday–Saturday, 9:00 AM–6:00 PM'), 'notice' => self::get('notice', ''), 'terms' => self::get('terms', 'Purchases use prepaid MMK wallet funds. Fulfillment times vary by product. Contact support for refund review.'), 'privacy' => self::get('privacy', 'Payment evidence and account information are private and used to process your requests.')];
    }

    public static function storeName(): string
    {
        $name = self::get('store_name', 'Nexa');

        return is_string($name) && trim($name) !== '' && mb_strlen($name) <= 100 && preg_match('/[\x00-\x1F\x7F]/u', $name) === 0 ? $name : 'Nexa';
    }

    public static function shellBranding(): array
    {
        try {
            return ['name' => self::storeName(), 'logo_url' => StoreBranding::logoUrl(192)];
        } catch (\Throwable) {
            return ['name' => config('app.name', 'Nexa'), 'logo_url' => null];
        }
    }
}
