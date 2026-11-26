<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\OrderCosts;
use App\Services\Permissions;
use App\Services\SupplierRecovery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierRecoveryController extends Controller
{
    public function history(Request $request, Order $order): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        $request->validate(['page' => 'nullable|integer|min:1']);
        $unresolved = ! in_array($order->fulfillment_status, ['delivered', 'failed'], true);
        $accepted = in_array($order->payment_status, ['captured', 'partially_refunded', 'refunded'], true);

        return ['order' => $order->makeVisible(OrderCosts::FIELDS), 'product_type' => $order->request_payload['product_type'] ?? $order->product->type, 'capabilities' => ['delivery' => $unresolved && $accepted && $order->payment_status !== 'refunded' && in_array('orders.delivery_recover', Permissions::abilities($request->user()), true), 'failure' => $unresolved && $accepted && $order->cost_mmk !== null, 'uncharged' => $order->payment_status === 'reserved' && ! $order->provider_code, 'reimbursement' => $accepted && $order->cost_status === 'confirmed' && $order->valued_native_amount !== null && app(SupplierRecovery::class)->returnedNative($order)->isLessThan($order->valued_native_amount)], 'history' => DB::table('order_supplier_events')->where('order_id', $order->id)->select(['id', 'actor_id', 'kind', 'evidence_reference', 'external_reference', 'reason', 'native_amount', 'currency', 'amount_mmk', 'details', 'created_at'])->latest('id')->paginate(10)];
    }

    public function preview(Request $request, Order $order, SupplierRecovery $recovery): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        $data = $request->validate(['native_amount' => 'required|numeric|gt:0']);

        return $recovery->reimbursementPreview($order, $data['native_amount']);
    }

    public function store(Request $request, Order $order, SupplierRecovery $recovery): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        $data = $request->validate(['kind' => 'required|in:delivery,failure,uncharged,reimbursement', 'client_key' => 'required|uuid', 'provider_code' => 'nullable|string|max:250', 'evidence_reference' => 'required|string|max:250', 'reason' => 'required|string|max:1000', 'activated_at' => 'required_if:kind,delivery|date|before_or_equal:now', 'accounts' => 'sometimes|array|max:100', 'accounts.*' => 'array:user,password,otherInfo', 'accounts.*.user' => 'required|string|max:500', 'accounts.*.password' => 'required|string|max:1000', 'accounts.*.otherInfo' => 'nullable|string|max:5000', 'message' => 'nullable|string|max:5000', 'native_amount' => 'required_if:kind,reimbursement|numeric|gt:0', 'external_reference' => 'required_if:kind,reimbursement|string|max:250', 'expected_cost_revision' => 'required_if:kind,reimbursement|integer|min:0', 'reviewed_amount_mmk' => 'required_if:kind,reimbursement|integer|min:0|max:100000000000', 'confirm_delivery_source' => $request->input('kind') === 'delivery' ? 'required|accepted' : 'nullable|boolean', 'confirm_terminal' => in_array($request->input('kind'), ['failure', 'uncharged'], true) ? 'required|accepted' : 'nullable|boolean', 'confirm_supplier_credit' => $request->input('kind') === 'reimbursement' ? 'required|accepted' : 'nullable|boolean', 'password' => 'required|string']);
        $event = $recovery->record($order, $request->user(), $data, $request->session()->getId());

        return ['event' => collect($event)->except('request_hash')->all(), 'order' => $order->fresh()->makeVisible(OrderCosts::FIELDS)];
    }
}
