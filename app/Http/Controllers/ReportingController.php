<?php

namespace App\Http\Controllers;

use App\Services\AdminRecords;
use App\Services\FinancialCsv;
use App\Services\FinancialReports;
use App\Services\Settings;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportingController extends Controller
{
    public function show(Request $request, AdminRecords $records, FinancialReports $reports): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);

        return $reports->report($records->filters($request));
    }

    public function reconcile(Request $request, FinancialReports $reports): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);

        return $reports->reconciliation();
    }

    public function export(Request $request, AdminRecords $records, FinancialReports $reports): StreamedResponse
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        $filters = $records->filters($request);
        unset($filters['page'], $filters['per_page']);
        $report = $reports->report($filters);
        Settings::audit('report.export', 'daily_financials', ['filters' => $report['filters'], 'generated_at' => $report['generated_at'], 'journal_id_cutoff' => $report['journal_id_cutoff']]);

        return response()->streamDownload(function () use ($report): void {
            $file = fopen('php://output', 'w');
            FinancialCsv::preamble($file, 'Daily financials', $report['filters'], $report['generated_at'], $report['journal_id_cutoff']);
            fputcsv($file, ['Business date (Asia/Rangoon)', 'Net sales MMK', 'Supplier cost MMK', 'Gross profit MMK', 'Fulfillment losses MMK', 'After fulfillment losses MMK'], ',', '"', '');
            foreach ($report['daily'] as $day) {
                fputcsv($file, array_values($day), ',', '"', '');
            }
            fclose($file);
        }, 'nexa-daily-financials.csv', ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-store']);
    }
}
