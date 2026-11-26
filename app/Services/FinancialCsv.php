<?php

namespace App\Services;

class FinancialCsv
{
    /** @param resource $file */
    public static function preamble(mixed $file, string $name, array $filters, string $generatedAt, int $cutoff): void
    {
        fwrite($file, "\xEF\xBB\xBF");
        foreach ([
            ['Nexa export', $name, 'format_version', '1'],
            ['Generated at (UTC)', $generatedAt],
            ['Business timezone', 'Asia/Rangoon'],
            ['Currency', 'MMK'],
            ['Applied filters (JSON)', json_encode((object) $filters, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['Journal ID cutoff', (string) $cutoff],
            [],
        ] as $row) {
            fputcsv($file, array_map(self::safe(...), $row), ',', '"', '');
        }
    }

    public static function safe(string $value): string
    {
        return preg_match('/^[\s\x00-\x1F]*[=+@-]/u', $value) ? "'".$value : $value;
    }
}
