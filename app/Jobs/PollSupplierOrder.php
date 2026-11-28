<?php

namespace App\Jobs;

use App\Exceptions\ProviderRequestNotSent;
use App\Models\Order;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class PollSupplierOrder implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 45;

    public function __construct(public int $orderId, public int $poll = 0)
    {
        $this->onConnection('database');
    }

    public function handle(Provider $provider, Commerce $commerce): void
    {
        $lock = Cache::lock('supplier-order-poll:'.$this->orderId, 55);
        if (! $lock->get()) {
            return;
        }
        try {
            $order = Order::find($this->orderId);
            if (! $order || ! $this->pending($order)) {
                return;
            }
            if ($this->poll >= 30) {
                $this->review($order, 'Supplier delivery is still pending after repeated order lookups. Review the original supplier order.');

                return;
            }
            $retry = min(300, 10 * (2 ** min(5, $this->poll)));
            try {
                if ($commerce->recoverStoredAccountDelivery($order)) {
                    return;
                }
                $lookup = ['orderCode' => $order->provider_code];
                if ($provider->forOrder($order)->supplier()->driver === 'bearai') {
                    $lookup += array_intersect_key($order->request_payload['body'], array_flip(['max_unit_price', 'purchase_terms', 'activation_url']));
                }
                $response = $provider->forOrder($order)->request('orders', $lookup, expectedFingerprint: $order->request_payload['fingerprint']);
                if (($response['_http'] ?? null) === 200 && ($response['_valid_json'] ?? false) === true
                    && ($response['_orders_list'] ?? false) === true && ($response['success'] ?? false) === true
                    && is_array($response['orders'] ?? null) && count($response['orders']) === 1 && is_array($response['orders'][0])) {
                    $commerce->reconcile($order, $response['orders'][0]);
                }
            } catch (ProviderRequestNotSent $exception) {
                if (! $exception->retryAfterSeconds) {
                    $this->review($order, 'Supplier order lookup could not be sent. Verify the original provider configuration before reconciliation.');

                    return;
                }
                $retry = max($retry, $exception->retryAfterSeconds);
            } catch (\Throwable) {
                $retry = max(30, $retry);
            }
            $order->refresh();
            if ($this->pending($order)) {
                self::dispatch($order->id, $this->poll + 1)->delay(now()->addSeconds($retry));
            }
        } finally {
            $lock->release();
        }
    }

    private function pending(Order $order): bool
    {
        return in_array($order->payment_status, ['captured', 'partially_refunded'], true)
            && $order->status === 'processing' && $order->fulfillment_status === 'awaiting_supplier'
            && is_string($order->provider_code) && $order->provider_code !== '';
    }

    private function review(Order $order, string $message): void
    {
        $updated = Order::whereKey($order->id)->whereIn('payment_status', ['captured', 'partially_refunded'])
            ->where('status', 'processing')->where('fulfillment_status', 'awaiting_supplier')
            ->update(['status' => 'review_required', 'fulfillment_status' => 'exception', 'error' => $message]);
        if ($updated) {
            Settings::audit('order.poll_review', $order->reference, ['polls' => $this->poll]);
        }
    }
}
