<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\OrderCosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CostValuationController extends Controller
{
    public function preview(Request $request, Order $order, OrderCosts $costs): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        $data = $request->validate(['native_amount' => 'required|numeric|gte:0', 'fx_rate' => 'required|numeric|gt:0']);

        return ['amount_mmk' => $costs->convert($costs->decimal($data['native_amount'], 'native_amount'), $costs->decimal($data['fx_rate'], 'fx_rate', true))];
    }

    public function history(Request $request, Order $order): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        $request->validate(['page' => 'nullable|integer|min:1']);

        return ['order' => $order->makeVisible(OrderCosts::FIELDS), 'history' => DB::table('order_cost_valuations')->where('order_id', $order->id)->orderByDesc('id')->paginate(15)];
    }

    public function store(Request $request, Order $order, OrderCosts $costs): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        $data = $request->validate(['client_key' => 'required|uuid', 'expected_revision' => 'required|integer|min:0', 'reviewed_amount_mmk' => 'required|integer|min:0|max:100000000000', 'native_amount' => 'required|numeric|gte:0', 'currency' => 'required|in:VND,USD,USDT', 'fx_rate' => 'required|numeric|gt:0', 'status' => 'required|in:estimated,confirmed', 'evidence_reference' => 'required|string|max:250', 'reason' => 'required|string|max:1000']);
        $record = $costs->record($order, $request->user(), $data);

        return ['valuation' => $record, 'order' => $order->fresh()->makeVisible(OrderCosts::FIELDS)];
    }
}
