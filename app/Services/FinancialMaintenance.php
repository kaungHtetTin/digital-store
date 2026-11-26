<?php

namespace App\Services;

class FinancialMaintenance
{
    public static function active(): bool
    {
        return (bool) Settings::get('financial_maintenance', false);
    }

    public static function assertOpen(): void
    {
        abort_if(self::active(), 503, 'Financial maintenance is active. New financial activity is temporarily unavailable; existing requests are still being processed.');
    }
}
