<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class PurchaseAttempts
{
    public function digest(Order $order): string
    {
        return hash_hmac('sha256', json_encode([$order->provider_key, $order->request_payload]), config('app.key'));
    }

    public function record(Order $order, string $run, string $phase, ?array $response = null, ?int $retry = null, ?string $reason = null, ?int $related = null): int
    {
        $code = $response['order']['orderCode'] ?? null;

        return DB::table('purchase_attempt_events')->insertGetId(['order_id' => $order->id, 'run_id' => $run, 'phase' => $phase, 'sent_attempt' => $order->attempts ?: null, 'request_digest' => $this->digest($order), 'http_status' => $response['_http'] ?? null, 'receipt_code' => is_string($code) ? substr($code, 0, 250) : null, 'reason_code' => $reason, 'response_ciphertext' => $response !== null ? Crypt::encryptString(json_encode($response)) : null, 'related_event_id' => $related, 'retry_at' => $retry !== null ? now()->addSeconds($retry) : null, 'created_at' => now()]);
    }

    public function accepted(Order $order, array $result): bool
    {
        $code = $result['order']['orderCode'] ?? null;
        $amount = $result['payment']['amount'] ?? null;

        return ($result['_http'] ?? null) === 200 && ($result['_valid_json'] ?? null) === true && ! ($result['_response_limit_exceeded'] ?? false) && ($result['success'] ?? null) === true
            && is_string($code) && trim($code) !== '' && strlen($code) <= 250
            && in_array($result['order']['status'] ?? null, ['paid', 'completed'], true)
            && (! array_key_exists('productId', $result['order']) || $result['order']['productId'] === $order->request_payload['body']['product_id'])
            && (! array_key_exists('productType', $result['order']) || $result['order']['productType'] === $order->request_payload['product_type'])
            && (! array_key_exists('quantity', $result['order']) || $result['order']['quantity'] === $order->quantity)
            && (($order->request_payload['product_type'] ?? null) !== 'digital_item' || ($result['order']['activationRequired'] ?? null) === (bool) ($order->request_payload['procurement']['requirements']['activationIdentifier'] ?? false))
            && (is_int($amount) || is_float($amount) || is_string($amount)) && (bool) preg_match('/^\d+(?:\.\d+)?$/D', (string) $amount)
            && in_array($result['payment']['currency'] ?? null, ['VND', 'USD', 'USDT'], true);
    }

    public function savedAcceptance(Order $order): ?array
    {
        $event = DB::table('purchase_attempt_events')->where('order_id', $order->id)->where('phase', 'response_received')->where('http_status', 200)->latest('id')->first();
        if (! $event) {
            return null;
        }
        if (! hash_equals($this->digest($order), $event->request_digest)) {
            throw new \RuntimeException('Stored supplier evidence no longer matches the original request.');
        }
        $response = json_decode(Crypt::decryptString($event->response_ciphertext), true);
        if (is_array($response) && app(Provider::class)->forOrder($order)->supplier()->driver === 'canboso') {
            $normalized = app(CanbosoDriver::class)->normalize(json_encode($response, JSON_THROW_ON_ERROR), 'purchase');
            if ($normalized['valid']) {
                $response = $normalized['body'];
            }
        }

        return $this->accepted($order, $response) ? ['event_id' => $event->id, 'response' => $response] : null;
    }
}
