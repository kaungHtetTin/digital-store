<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseAttemptController extends Controller
{
    public function index(Request $request, Order $order): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        $request->validate(['page' => 'nullable|integer|min:1']);

        return ['sent_attempts' => $order->attempts, 'history' => DB::table('purchase_attempt_events')->where('order_id', $order->id)->select(['id', 'run_id', 'phase', 'sent_attempt', 'http_status', 'receipt_code', 'reason_code', 'related_event_id', 'retry_at', 'created_at'])->latest('id')->paginate(15)];
    }
}
