<?php

namespace App\Jobs;

use App\Exceptions\ProviderRequestNotSent;
use App\Models\Order;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\PurchaseAttempts;
use App\Services\SubscriptionBilling;
use App\Services\SupplierExposure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PurchaseOrder implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 45;

    public ?int $expectedAttempts = null;

    public function __construct(public int $orderId, ?int $expectedAttempts = null)
    {
        $this->expectedAttempts = $expectedAttempts;
        $this->onConnection('database');
    }

    public function handle(Provider $provider, Commerce $commerce): void
    {
        $lock = Cache::lock('purchase:'.$this->orderId, 55);
        if (! $lock->get()) {
            $this->release(60);

            return;
        }
        try {
            $order = Order::findOrFail($this->orderId);
            $provider = $provider->forOrder($order);
            if ($order->payment_status !== 'reserved') {
                return;
            }
            if ($this->expectedAttempts !== null && $order->attempts !== $this->expectedAttempts) {
                return;
            }
            $attempts = app(PurchaseAttempts::class);
            $run = (string) Str::uuid();
            $attempts->record($order, $run, 'prepared');
            if ($order->attempts === 0 && $order->user->status !== 'active') {
                DB::transaction(function () use ($order, $commerce, $attempts, $run): void {
                    $commerce->fail($order, 'Account was suspended before purchase dispatch.');
                    $attempts->record($order, $run, 'not_sent', reason: 'account_inactive');
                });

                return;
            }
            $apply = function (array $result, ?int $related = null) use ($commerce, $order, $attempts, $run): void {
                try {
                    DB::transaction(function () use ($commerce, $order, $attempts, $run, $result, $related): void {
                        $commerce->accept($order, $result);
                        $attempts->record($order, $run, $related ? 'accepted_from_saved_response' : 'accepted', related: $related);
                    });
                } catch (\Throwable $exception) {
                    $attempts->record($order, $run, 'local_commit_failed', reason: 'local_transaction_failed', related: $related);
                    throw $exception;
                }
            };
            try {
                $saved = $attempts->savedAcceptance($order);
            } catch (\Throwable) {
                $this->review($order, 'Stored purchase evidence needs staff review. Funds remain reserved.');
                $attempts->record($order, $run, 'evidence_review_required', reason: 'stored_evidence_invalid');

                return;
            }
            if ($saved) {
                $apply($saved['response'], $saved['event_id']);

                return;
            }
            if ($order->request_payload['fingerprint'] !== $provider->fingerprint()) {
                $this->review($order, 'Provider key changed; manual reconciliation required.');
                $attempts->record($order, $run, 'not_sent', reason: 'credential_changed');

                return;
            }
            $priorAttempt = $order->attempts > 0;
            try {
                $result = $provider->request('purchase', $order->request_payload['body'], $order->provider_key, $order->request_payload['fingerprint'], function () use ($order, $attempts, $run, $commerce): void {
                    $allowed = DB::transaction(function () use ($order, $attempts, $run, $commerce): bool {
                        $order->refresh();
                        if ($order->payment_status !== 'reserved' || app(SubscriptionBilling::class)->cancelUnsentRenewal($order)) {
                            return false;
                        }
                        if ($order->attempts === 0 && $order->user->refresh()->status !== 'active') {
                            $commerce->fail($order, 'Account was suspended before purchase dispatch.');
                            $attempts->record($order, $run, 'not_sent', reason: 'account_inactive');

                            return false;
                        }
                        if ($order->attempts === 0) {
                            try {
                                app(SupplierExposure::class)->assertAllowed($order->estimated_cost_mmk, $order->id, $order->total);
                            } catch (ValidationException) {
                                $commerce->fail($order, 'Supplier exposure or margin policy changed before dispatch. No supplier request was sent.');
                                $attempts->record($order, $run, 'not_sent', reason: 'exposure_limit');

                                return false;
                            }
                        }
                        $order->update(['status' => 'purchasing', 'attempts' => $order->attempts + 1, 'last_attempt_at' => now()]);
                        $attempts->record($order, $run, 'sending');

                        return true;
                    });
                    if (! $allowed) {
                        throw new ProviderRequestNotSent('Purchase was stopped before dispatch.');
                    }
                }, replay: $priorAttempt);
            } catch (ProviderRequestNotSent $exception) {
                DB::transaction(function () use ($order, $attempts, $run, $exception): void {
                    $order->refresh();
                    if ($order->payment_status !== 'reserved') {
                        return;
                    }
                    $retry = $exception->retryAfterSeconds;
                    $order->update(['status' => $retry ? 'queued' : 'review_required', 'error' => $exception->getMessage()]);
                    $attempts->record($order, $run, $retry ? 'deferred' : 'not_sent', retry: $retry, reason: 'preflight_stopped');
                    if ($retry) {
                        self::dispatch($order->id, $order->attempts)->onConnection('database')->delay(now()->addSeconds($retry));
                    }
                });

                return;
            } catch (\Throwable) {
                if ($provider->supplier()->driver === 'bearai' && $order->fresh()->attempts > 0) {
                    $this->scheduleBearAiLookup($order, $attempts, $run);

                    return;
                }
                if ($this->review($order, 'Provider outcome is uncertain. Funds remain reserved pending reconciliation.')) {
                    $attempts->record($order, $run, 'uncertain', reason: 'connection_or_dispatch_error');
                }

                return;
            }
            $attempts->record($order, $run, 'response_received', $result);
            if (($result['_response_limit_exceeded'] ?? false) === true) {
                $this->review($order, 'Supplier response exceeded the supported size. Funds remain reserved; staff must reconcile the original purchase.');
                $attempts->record($order, $run, 'uncertain', reason: 'response_size_limit');

                return;
            }
            if ($attempts->accepted($order, $result)) {
                $apply($result);
            } elseif (! $priorAttempt && in_array($provider->supplier()->driver, ['csxstore', 'aitoolify'], true)
                && ($result['_valid_json'] ?? false) === true && ($result['_confirmed_no_charge'] ?? false) === true
                && in_array($result['_http'] ?? null, [400, 401, 402, 403, 404, 409, 422], true)) {
                DB::transaction(function () use ($order, $commerce, $attempts, $run): void {
                    $commerce->fail($order, 'Supplier rejected this purchase before charging.');
                    $attempts->record($order, $run, 'rejected', reason: 'confirmed_no_charge');
                });
            } elseif ($provider->supplier()->driver === 'bearai' && ($result['_valid_json'] ?? false) === true && ($result['_confirmed_no_charge'] ?? false) === true && in_array($result['_http'] ?? null, [200, 400, 401, 402, 403, 404, 409, 422], true)) {
                DB::transaction(function () use ($order, $commerce, $attempts, $run): void {
                    $commerce->fail($order, 'BearAI rejected this purchase before charging.');
                    $attempts->record($order, $run, 'rejected', reason: 'bearai_precharge_rejection');
                });
            } elseif ($provider->supplier()->driver === 'bearai') {
                if (($result['_bearai_terminal_failed'] ?? false) === true) {
                    $this->review($order, 'BearAI recorded a failed order. Verify the supplier charge before releasing or refunding funds.');
                    $attempts->record($order, $run, 'uncertain', reason: 'bearai_terminal_failure');
                } else {
                    $this->scheduleBearAiLookup($order, $attempts, $run);
                }
            } elseif ($provider->supplier()->driver === 'batman' && ($result['_http'] ?? null) === 200 && ($result['_valid_json'] ?? false) === true && ($result['_confirmed_no_charge'] ?? false) === true) {
                DB::transaction(function () use ($order, $commerce, $attempts, $run): void {
                    $commerce->fail($order, 'Supplier confirmed that the original purchase was not charged.');
                    $attempts->record($order, $run, 'rejected', reason: 'confirmed_no_charge');
                });
            } elseif (! $priorAttempt && ($result['_valid_json'] ?? false) && ($result['success'] ?? null) === false && empty($result['order']['orderCode']) && ! isset($result['payment']['amount']) && in_array($result['_http'] ?? 0, [400, 401, 404])) {
                DB::transaction(function () use ($order, $commerce, $attempts, $run): void {
                    $commerce->fail($order, 'Supplier rejected this purchase before acceptance.');
                    $attempts->record($order, $run, 'rejected', reason: 'first_negative_acknowledgement');
                });
            } else {
                $this->review($order, 'Supplier response needs reconciliation. Funds remain reserved; do not create a replacement purchase.');
                $attempts->record($order, $run, 'uncertain', reason: 'protocol_review');
            }
        } finally {
            $lock->release();
        }
    }

    private function review(Order $order, string $message): bool
    {
        $changed = Order::whereKey($order->id)->where('payment_status', 'reserved')->update(['status' => 'review_required', 'error' => $message]);
        $order->refresh();

        return $changed > 0;
    }

    private function scheduleBearAiLookup(Order $order, PurchaseAttempts $attempts, string $run): void
    {
        DB::transaction(function () use ($order, $attempts, $run): void {
            $order->refresh();
            if ($order->payment_status !== 'reserved') {
                return;
            }
            if ($order->attempts >= 30) {
                $this->review($order, 'BearAI lookup is still unresolved. Funds remain reserved; reconcile the original external order ID.');
                $attempts->record($order, $run, 'uncertain', reason: 'bearai_lookup_limit');

                return;
            }
            $delay = min(300, 10 * (2 ** min(5, max(0, $order->attempts - 1))));
            $order->update(['status' => 'processing', 'error' => null]);
            $attempts->record($order, $run, 'deferred', retry: $delay, reason: 'bearai_original_order_lookup');
            self::dispatch($order->id, $order->attempts)->onConnection('database')->delay(now()->addSeconds($delay));
        });
    }
}
