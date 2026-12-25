<?php

namespace App\Services\Ai\Export;

use App\Models\AiExport;
use App\Models\User;
use App\Services\Ai\ErpSchemaInspector;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Server-side streaming tabular export generator for Jupiter AI Assistant.
 *
 * Executes an already-RBAC-validated Laravel Query Builder via cursor streaming,
 * strips redacted columns defensively, neutralizes spreadsheet formula injection,
 * writes UTF-8 BOM CSV and/or styled Excel (.xlsx) to private local storage,
 * and persists a 24h-TTL AiExport record.
 */
class AiTabularExportService
{
    public const DEFAULT_MAX_ROWS = 10000;
    public const MAX_ALLOWED_ROWS = 25000;
    public const DEFAULT_TTL_HOURS = 24;
    public const SAMPLE_ROW_LIMIT = 5;
    public const WIDTH_SAMPLE_LIMIT = 200;
    public const DISK = 'local';

    /**
     * @param array<int, string> $tablesReferenced
     * @param array<int, string> $columnKeys
     * @param array{
     *   title?: ?string,
     *   filename_prefix?: ?string,
     *   formats?: array<int, string>,
     *   max_rows?: int,
     *   conversation_id?: ?int,
     *   ai_message_id?: ?int,
     *   ttl_hours?: int
     * } $options
     * @return array{
     *   export: AiExport,
     *   sample_rows: array<int, array<string, mixed>>,
     *   ui_block: array<string, mixed>,
     *   row_count: int,
     *   truncated: bool,
     *   columns: array<int, string>
     * }
     */
    public function exportFromQueryBuilder(
        User $user,
        Builder $builder,
        array $tablesReferenced,
        array $columnKeys = [],
        array $options = []
    ): array {
        $formats = $this->normalizeFormats($options['formats'] ?? ['xlsx', 'csv']);
        $wantCsv = in_array('csv', $formats, true);
        $wantXlsx = in_array('xlsx', $formats, true);

        $maxRows = max(1, min(self::MAX_ALLOWED_ROWS, (int) ($options['max_rows'] ?? self::DEFAULT_MAX_ROWS)));
        $ttlHours = max(1, min(168, (int) ($options['ttl_hours'] ?? self::DEFAULT_TTL_HOURS)));

        $cleanTables = array_values(array_unique(array_filter(
            array_map(static fn ($t): string => strtolower(trim((string) $t)), $tablesReferenced),
            static fn (string $t): bool => $t !== ''
        )));
        $primaryLabel = $cleanTables[0] ?? 'erp_export';

        $title = trim((string) ($options['title'] ?? ''));
        if ($title === '') {
            $title = ucwords(str_replace('_', ' ', $primaryLabel)) . ' Export';
        }
        $title = mb_substr($title, 0, 255, 'UTF-8');

        $filenameBase = $this->buildSafeFilenameBase(
            isset($options['filename_prefix']) ? (string) $options['filename_prefix'] : null,
            $title,
            $primaryLabel
        );

        $redactedLookup = array_flip(ErpSchemaInspector::REDACTED_COLUMNS);
        $resolvedColumns = [];
        foreach ($columnKeys as $colKey) {
            $k = trim((string) $colKey);
            if ($k !== '' && !isset($redactedLookup[strtolower($k)])) {
                $resolvedColumns[] = $k;
            }
        }

        $uuid = (string) Str::uuid();
        $tempCsvPath = null;
        $tempXlsxPath = null;
        $csvHandle = null;
        $spreadsheet = null;
        $sheet = null;

        $sampleRows = [];
        $rowCount = 0;
        $truncated = false;
        $headersWritten = false;
        $colMaxLengths = [];

        try {
            if ($wantCsv) {
                $tempCsvPath = tempnam(sys_get_temp_dir(), 'ai_exp_csv_');
                if ($tempCsvPath === false) {
                    throw new RuntimeException('Unable to allocate temporary file for CSV export.');
                }
                $csvHandle = fopen($tempCsvPath, 'wb');
                if ($csvHandle === false) {
                    throw new RuntimeException('Unable to open temporary CSV export stream.');
                }
                // UTF-8 BOM for seamless Excel compatibility with French/Spanish/Arabic accents
                fwrite($csvHandle, "\xEF\xBB\xBF");
            }

            if ($wantXlsx) {
                $tempXlsxPath = tempnam(sys_get_temp_dir(), 'ai_exp_xlsx_');
                if ($tempXlsxPath === false) {
                    throw new RuntimeException('Unable to allocate temporary file for Excel export.');
                }
                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                $sheet->setTitle($this->sanitizeSheetTitle($title));
            }

            $writeHeaders = function (array $cols) use (
                $wantCsv,
                $wantXlsx,
                $csvHandle,
                $sheet,
                &$colMaxLengths,
                &$headersWritten
            ): void {
                if ($headersWritten) {
                    return;
                }
                $headersWritten = true;
                if (empty($cols)) {
                    return;
                }

                foreach ($cols as $idx => $colName) {
                    $colMaxLengths[$idx + 1] = mb_strlen($colName, 'UTF-8');
                }

                if ($wantCsv && $csvHandle !== null) {
                    $safeHeaders = array_map(
                        fn (string $h): string => $this->neutralizeFormulaString($h),
                        $cols
                    );
                    fputcsv($csvHandle, $safeHeaders, ',', '"', '');
                }

                if ($wantXlsx && $sheet !== null) {
                    foreach ($cols as $idx => $colName) {
                        $coord = Coordinate::stringFromColumnIndex($idx + 1) . '1';
                        $sheet->setCellValueExplicit(
                            $coord,
                            $this->neutralizeFormulaString($colName),
                            DataType::TYPE_STRING
                        );
                    }
                }
            };

            $streamQuery = clone $builder;
            foreach ($streamQuery->limit($maxRows + 1)->cursor() as $rawRow) {
                if ($rowCount >= $maxRows) {
                    $truncated = true;
                    break;
                }

                $assoc = is_array($rawRow) ? $rawRow : (array) $rawRow;
                foreach (array_keys($assoc) as $k) {
                    if (isset($redactedLookup[strtolower((string) $k)])) {
                        unset($assoc[$k]);
                    }
                }

                if (empty($resolvedColumns)) {
                    $resolvedColumns = array_values(array_map('strval', array_keys($assoc)));
                }

                if (!$headersWritten) {
                    $writeHeaders($resolvedColumns);
                }

                $orderedRow = [];
                foreach ($resolvedColumns as $colKey) {
                    $orderedRow[$colKey] = array_key_exists($colKey, $assoc) ? $assoc[$colKey] : null;
                }

                $rowCount++;
                $shouldSampleWidth = $rowCount <= self::WIDTH_SAMPLE_LIMIT;

                if (count($sampleRows) < self::SAMPLE_ROW_LIMIT) {
                    $sampleRows[] = $orderedRow;
                }

                if ($wantCsv && $csvHandle !== null) {
                    $csvLine = [];
                    foreach ($resolvedColumns as $colKey) {
                        $csvLine[] = $this->formatCsvValue($orderedRow[$colKey]);
                    }
                    fputcsv($csvHandle, $csvLine, ',', '"', '');
                }

                if ($wantXlsx && $sheet !== null) {
                    $excelRowIndex = $rowCount + 1;
                    foreach ($resolvedColumns as $idx => $colKey) {
                        $colIndex = $idx + 1;
                        $val = $orderedRow[$colKey];
                        $coord = Coordinate::stringFromColumnIndex($colIndex) . $excelRowIndex;
                        $displayLen = $this->writeXlsxCell($sheet, $coord, $val);
                        if ($shouldSampleWidth && $displayLen > ($colMaxLengths[$colIndex] ?? 0)) {
                            $colMaxLengths[$colIndex] = $displayLen;
                        }
                    }
                }
            }

            // Ensure headers are still written when the query returned 0 rows
            if (!$headersWritten && !empty($resolvedColumns)) {
                $writeHeaders($resolvedColumns);
            }

            $disk = Storage::disk(self::DISK);
            $csvStoragePath = null;
            $csvSizeBytes = null;
            $xlsxStoragePath = null;
            $xlsxSizeBytes = null;

            if ($wantCsv && $csvHandle !== null && $tempCsvPath !== null) {
                fflush($csvHandle);
                fclose($csvHandle);
                $csvHandle = null;

                $csvSizeBytes = (int) (filesize($tempCsvPath) ?: 0);
                $csvStoragePath = "ai_exports/{$user->id}/{$uuid}.csv";
                $readStream = fopen($tempCsvPath, 'rb');
                if ($readStream === false) {
                    throw new RuntimeException('Unable to read generated CSV export file.');
                }
                try {
                    $disk->writeStream($csvStoragePath, $readStream);
                } finally {
                    fclose($readStream);
                }
            }

            if ($wantXlsx && $spreadsheet !== null && $sheet !== null && $tempXlsxPath !== null) {
                $this->applyWorksheetFormatting($sheet, count($resolvedColumns), $rowCount, $colMaxLengths);

                $writer = new Xlsx($spreadsheet);
                $writer->save($tempXlsxPath);

                $xlsxSizeBytes = (int) (filesize($tempXlsxPath) ?: 0);
                $xlsxStoragePath = "ai_exports/{$user->id}/{$uuid}.xlsx";
                $readStream = fopen($tempXlsxPath, 'rb');
                if ($readStream === false) {
                    throw new RuntimeException('Unable to read generated Excel export file.');
                }
                try {
                    $disk->writeStream($xlsxStoragePath, $readStream);
                } finally {
                    fclose($readStream);
                }
            }

            $export = AiExport::create([
                'uuid' => $uuid,
                'user_id' => (int) $user->id,
                'conversation_id' => isset($options['conversation_id']) && $options['conversation_id'] !== null
                    ? (int) $options['conversation_id']
                    : null,
                'ai_message_id' => isset($options['ai_message_id']) && $options['ai_message_id'] !== null
                    ? (int) $options['ai_message_id']
                    : null,
                'title' => $title,
                'filename_base' => $filenameBase,
                'tables_referenced' => $cleanTables,
                'row_count' => $rowCount,
                'columns' => $resolvedColumns,
                'csv_path' => $csvStoragePath,
                'xlsx_path' => $xlsxStoragePath,
                'csv_size_bytes' => $csvSizeBytes,
                'xlsx_size_bytes' => $xlsxSizeBytes,
                'truncated' => $truncated,
                'expires_at' => now()->addHours($ttlHours),
            ]);

            return [
                'export' => $export,
                'sample_rows' => $sampleRows,
                'ui_block' => $export->toFileExportBlock(),
                'row_count' => $rowCount,
                'truncated' => $truncated,
                'columns' => $resolvedColumns,
            ];
        } finally {
            if (is_resource($csvHandle)) {
                @fclose($csvHandle);
            }
            if ($spreadsheet !== null) {
                $spreadsheet->disconnectWorksheets();
                unset($spreadsheet);
            }
            if (is_string($tempCsvPath) && is_file($tempCsvPath)) {
                @unlink($tempCsvPath);
            }
            if (is_string($tempXlsxPath) && is_file($tempXlsxPath)) {
                @unlink($tempXlsxPath);
            }
        }
    }

    /**
     * Format a cell value for CSV output: keep real numeric values (including negative numbers)
     * untouched, and neutralize formula-injection prefixes on non-numeric strings with a leading `'`.
     */
    public function formatCsvValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value) || is_object($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

            return $this->neutralizeFormulaString($encoded);
        }

        $str = (string) $value;
        if ($this->isSafeNumericString($str)) {
            return trim($str);
        }

        return $this->neutralizeFormulaString($str);
    }

    /**
     * Neutralize spreadsheet formula triggers (`=`, `+`, `-`, `@`, `\t`, `\r`) with a leading `'`.
     */
    public function neutralizeFormulaString(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (preg_match('/^[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Sanitize an Excel worksheet title (max 31 chars, stripping invalid `[]:*?/\` chars).
     */
    public function sanitizeSheetTitle(string $rawTitle): string
    {
        $clean = preg_replace('/[\[\]:\*\?\/\\\\]+/', ' ', $rawTitle) ?? $rawTitle;
        $clean = trim((string) (preg_replace('/\s+/', ' ', $clean) ?? $clean), " \t\n\r\0\x0B'");
        if ($clean === '') {
            $clean = 'Export';
        }

        return mb_substr($clean, 0, 31, 'UTF-8');
    }

    /**
     * Write one cell into the XLSX worksheet with explicit type & formula neutralization,
     * returning an approximate character width for column sizing.
     */
    private function writeXlsxCell(Worksheet $sheet, string $coord, mixed $value): int
    {
        if ($value === null) {
            return 0;
        }

        if (is_int($value) || is_float($value)) {
            $sheet->setCellValueExplicit($coord, $value, DataType::TYPE_NUMERIC);

            return strlen((string) $value);
        }

        if (is_bool($value)) {
            $label = $value ? 'true' : 'false';
            $sheet->setCellValueExplicit($coord, $label, DataType::TYPE_STRING);

            return strlen($label);
        }

        if (is_array($value) || is_object($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            $safe = $this->neutralizeFormulaString($encoded);
            $sheet->setCellValueExplicit($coord, $safe, DataType::TYPE_STRING);

            return mb_strlen($safe, 'UTF-8');
        }

        $str = (string) $value;
        if ($this->isSafeNumericString($str)) {
            $trimmed = trim($str);
            $numVal = str_contains($trimmed, '.') ? (float) $trimmed : (int) $trimmed;
            $sheet->setCellValueExplicit($coord, $numVal, DataType::TYPE_NUMERIC);

            return strlen($trimmed);
        }

        $safe = $this->neutralizeFormulaString($str);
        $sheet->setCellValueExplicit($coord, $safe, DataType::TYPE_STRING);

        return mb_strlen($safe, 'UTF-8');
    }

    /**
     * Apply header styling (#1565C0 fill, white bold text), freeze pane A2, auto-filter,
     * and sampled smart column widths (clamped 10..48).
     *
     * @param array<int, int> $colMaxLengths
     */
    private function applyWorksheetFormatting(
        Worksheet $sheet,
        int $columnCount,
        int $rowCount,
        array $colMaxLengths
    ): void {
        if ($columnCount <= 0) {
            return;
        }

        $lastCol = Coordinate::stringFromColumnIndex($columnCount);
        $headerRange = "A1:{$lastCol}1";

        $sheet->getStyle($headerRange)->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size' => 11,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1565C0'],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);

        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$lastCol}" . max(1, $rowCount + 1));

        for ($colIdx = 1; $colIdx <= $columnCount; $colIdx++) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx);
            $sampledLen = $colMaxLengths[$colIdx] ?? 10;
            $width = max(10, min(48, $sampledLen + 4));
            $sheet->getColumnDimension($colLetter)->setWidth($width);
        }
    }

    /**
     * Strict numeric string check preserving negative/positive decimals (`-123.45`, `0`, `42`)
     * while rejecting formula prefixes (`+123`, `=1`, `-1+2`), leading-zero codes (`00123`),
     * and >15-digit identifiers (ICE/RIB/barcodes) that would lose IEEE-754 precision.
     */
    private function isSafeNumericString(string $raw): bool
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || !preg_match('/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/', $trimmed)) {
            return false;
        }

        $digitsOnly = str_replace(['-', '.'], '', $trimmed);

        return strlen($digitsOnly) <= 15;
    }

    /**
     * @param mixed $formats
     * @return array<int, string>
     */
    private function normalizeFormats(mixed $formats): array
    {
        if (!is_array($formats)) {
            return ['xlsx', 'csv'];
        }

        $normalized = [];
        foreach ($formats as $fmt) {
            $clean = strtolower(trim((string) $fmt));
            if (in_array($clean, ['xlsx', 'csv'], true) && !in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        return !empty($normalized) ? $normalized : ['xlsx', 'csv'];
    }

    private function buildSafeFilenameBase(?string $prefix, string $title, string $fallback): string
    {
        $source = trim((string) ($prefix ?? ''));
        if ($source === '') {
            $source = $title !== '' ? $title : $fallback;
        }

        // Strip common extensions if caller passed e.g. "charges.xlsx"
        $source = (string) preg_replace('/\.(?:xlsx|xls|csv)$/i', '', $source);
        $slug = Str::ascii($source);
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '_', $slug));
        $slug = trim((string) preg_replace('/_+/', '_', $slug), '_-');

        if ($slug === '') {
            $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '_', $fallback)) ?: 'erp_export';
        }

        $dateSuffix = date('Ymd');
        if (!str_contains($slug, $dateSuffix)) {
            $slug = substr($slug, 0, 148) . '_' . $dateSuffix;
        }

        return substr($slug, 0, 160);
    }
}
