<?php

namespace App\Services;

use ZipArchive;

/**
 * ExportService  -  the hotel's own data as CSV files (open in Excel). One file per dataset, or all in one ZIP.
 * CSV starts with a UTF-8 BOM so Excel shows Dari/Pashto text correctly.
 */
class ExportService
{
    public function datasets(): array
    {
        return array_keys(TenantData::MODELS);
    }

    public function csv(string $tenantId, string $dataset): string
    {
        $rows = TenantData::rows($tenantId, $dataset);
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        if ($rows) {
            fputcsv($out, array_keys($rows[0]));
            foreach ($rows as $row) {
                // CSV injection guard: a cell that starts with = + - @ would run as a formula in Excel.
                fputcsv($out, array_map(fn ($v) => $this->cell($v), $row));
            }
        }
        rewind($out);

        return stream_get_contents($out);
    }

    /** Path of a temporary ZIP with every dataset (caller deletes it after sending). */
    public function zip(string $tenantId): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hotel-export-');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($this->datasets() as $dataset) {
            $zip->addFromString("$dataset.csv", $this->csv($tenantId, $dataset));
        }
        $zip->close();

        return $path;
    }

    private function cell(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_array($v)) {
            $v = json_encode($v, JSON_UNESCAPED_UNICODE);
        }
        $v = (string) ($v ?? '');

        return $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v) ? "'" . $v : $v;
    }
}
