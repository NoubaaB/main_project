<?php

namespace App\Services\Ai\DataEntry;

use App\Models\Corporal;
use App\Models\Section;
use App\Models\Workforce;
use App\Models\WorkforceFortnightPayment;
use App\Services\Ai\Multimodal\AiFileIngestService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Csv as CsvReader;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Ods as OdsReader;
use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Safe CSV / Excel / ODS parser & synthetic test-data generator for the AI Data Entry Engine.
 *
 * Security invariants:
 * - Rejects macro-enabled (.xlsm, .xltm, .xlam, .xlsb, .docm, etc.) and executable formats.
 * - Enforces ZIP bomb, XXE DOCTYPE/ENTITY, embedded VBA/ActiveX, and external-link checks.
 * - Uses PhpSpreadsheet setReadDataOnly(true) + IReadFilter streaming windows (never evaluates formulas).
 * - Neutralizes CSV/Excel formula injection (=, +, -, @, \t, \r).
 * - Blocks synthetic test data generation in production environments.
 */
class AiDataEntryImportParser
{
    public const ALLOWED_EXTENSIONS = ['csv', 'xlsx', 'xls', 'ods'];

    public const BLOCKED_EXTENSIONS = [
        'xlsm', 'xltm', 'xlam', 'xlsb', 'docm', 'dotm', 'pptm', 'potm', 'ppam',
        'php', 'phtml', 'phar', 'js', 'mjs', 'html', 'htm', 'svg',
        'exe', 'dll', 'so', 'msi', 'bat', 'cmd', 'ps1', 'sh', 'vbs', 'jar', 'py', 'rb',
    ];

    public const STREAM_WINDOW_ROWS = 500;
    public const MAX_COLS = AiFileIngestService::MAX_SPREADSHEET_COLS;
    public const MAX_CELL_CHARS = AiFileIngestService::MAX_CELL_STRING_CHARS;

    /**
     * Parse an uploaded spreadsheet/CSV file into normalized row dictionaries.
     *
     * @param array<string, mixed> $options
     * @return array{
     *   headers: array<int, string>,
     *   rows: array<int, array<string, mixed>>,
     *   total_rows: int,
     *   formula_cells_neutralized: int,
     *   warnings: array<int, string>
     * }
     */
    public function parseUploadedFile(UploadedFile $file, array $options = []): array
    {
        if (!$file->isValid()) {
            throw new InvalidArgumentException('Uploaded file transfer failed or is incomplete.');
        }

        $realPath = $file->getRealPath();
        if (!$realPath || !is_file($realPath)) {
            throw new InvalidArgumentException('Uploaded file could not be read on server.');
        }

        $originalName = (string) $file->getClientOriginalName();
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        return $this->parseFromPath($realPath, $ext, $options);
    }

    /**
     * Parse raw CSV text content (e.g. pasted in chat) safely.
     *
     * @param array<string, mixed> $options
     * @return array{
     *   headers: array<int, string>,
     *   rows: array<int, array<string, mixed>>,
     *   total_rows: int,
     *   formula_cells_neutralized: int,
     *   warnings: array<int, string>
     * }
     */
    public function parseCsvString(string $csvContent, array $options = []): array
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'ai_de_csv_');
        if ($tmpPath === false) {
            throw new RuntimeException('Unable to allocate temporary file for CSV parsing.');
        }

        try {
            file_put_contents($tmpPath, $csvContent);
            return $this->parseFromPath($tmpPath, 'csv', $options);
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * Parse a spreadsheet/CSV file on disk into normalized associative rows.
     *
     * @param array<string, mixed> $options
     * @return array{
     *   headers: array<int, string>,
     *   rows: array<int, array<string, mixed>>,
     *   total_rows: int,
     *   formula_cells_neutralized: int,
     *   warnings: array<int, string>
     * }
     */
    public function parseFromPath(string $path, string $extension, array $options = []): array
    {
        $rows = [];
        $meta = $this->streamRowsFromPath($path, $extension, function (array $row) use (&$rows): void {
            $rows[] = $row;
        }, $options);

        return [
            'headers' => $meta['headers'],
            'rows' => $rows,
            'total_rows' => $meta['total_rows'],
            'formula_cells_neutralized' => $meta['formula_cells_neutralized'],
            'warnings' => $meta['warnings'],
        ];
    }

    /**
     * Stream rows from CSV/XLSX/XLS/ODS with bounded memory windows and IReadFilter.
     *
     * @param callable(array<string, mixed>, int): void $onRow
     * @param array<string, mixed> $options
     * @return array{
     *   headers: array<int, string>,
     *   total_rows: int,
     *   formula_cells_neutralized: int,
     *   warnings: array<int, string>
     * }
     */
    public function streamRowsFromPath(string $path, string $extension, callable $onRow, array $options = []): array
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException('Import file does not exist on disk.');
        }

        $ext = $this->validateExtension($extension);
        $sizeBytes = (int) filesize($path);
        if ($sizeBytes <= 0) {
            throw new InvalidArgumentException('Import file is empty.');
        }
        if ($sizeBytes > AiFileIngestService::MAX_SPREADSHEET_BYTES) {
            throw new InvalidArgumentException('Import file exceeds maximum allowed size (20 MB).');
        }

        $columnMapping = is_array($options['column_mapping'] ?? null) ? $options['column_mapping'] : [];
        $maxRows = isset($options['max_rows']) && (int) $options['max_rows'] > 0
            ? (int) $options['max_rows']
            : null;

        if ($ext === 'csv') {
            return $this->streamCsv($path, $onRow, $columnMapping, $maxRows);
        }

        if ($ext === 'xlsx' || $ext === 'ods') {
            $this->assertSafeZipArchive($path);
        } elseif ($ext === 'xls') {
            $magic = @file_get_contents($path, false, null, 0, 8);
            if (!is_string($magic) || $magic !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
                throw new InvalidArgumentException('Uploaded .xls file does not have a valid legacy Excel signature.');
            }
        }

        return $this->streamSpreadsheetWithReadFilter($path, $ext, $onRow, $columnMapping, $maxRows, $options['sheet'] ?? null);
    }

    /**
     * Neutralize a string value against CSV / Excel formula injection.
     *
     * Prefixes leading `=`, `@`, `\t`, `\r` (and `+`/`-` when not a pure signed number) with `'`.
     */
    public function neutralizeImportCell(mixed $value, int &$neutralizedCount = 0): mixed
    {
        if ($value instanceof RichText) {
            $value = $value->getPlainText();
        }

        if (!is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $capped = mb_strlen($trimmed, 'UTF-8') > self::MAX_CELL_CHARS
            ? mb_substr($trimmed, 0, self::MAX_CELL_CHARS, 'UTF-8')
            : $trimmed;

        $firstChar = $capped[0] ?? '';
        $isDangerous = false;

        if (in_array($firstChar, ['=', '@', "\t", "\r"], true)) {
            $isDangerous = true;
        } elseif (in_array($firstChar, ['+', '-'], true)) {
            // Allow plain signed numbers like "-12.50" or "+5", reject formula payloads like "+cmd|..." or "-1+1"
            if (!preg_match('/^[+-]\d+(?:\.\d+)?$/', $capped)) {
                $isDangerous = true;
            }
        }

        if ($isDangerous) {
            $neutralizedCount++;
            return "'" . $capped;
        }

        return $capped;
    }

    /**
     * Neutralize any cell string for safe CSV export (OWASP CSV Injection defense).
     */
    public static function neutralizeForCsvExport(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $str = (string) $value;
        if ($str === '') {
            return '';
        }

        $first = $str[0];
        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $str;
        }

        return $str;
    }

    /**
     * Generate explicitly-labeled synthetic test records for non-production environments ONLY.
     *
     * @param array<string, mixed> $options
     * @return array{
     *   rows: array<int, array<string, mixed>>,
     *   is_synthetic: bool,
     *   synthetic_label: string,
     *   warnings: array<int, string>
     * }
     */
    public function generateSyntheticRows(DataEntryAdapterInterface $adapter, int $count, array $options = []): array
    {
        if (app()->environment('production') && !config('ai_mutations.data_entry.allow_synthetic_in_production', false)) {
            throw new RuntimeException('Synthetic test data generation is strictly disabled in production environments.');
        }

        if (!$adapter->supportsSynthetic()) {
            throw new InvalidArgumentException("Table '{$adapter->tableName()}' does not support synthetic test data generation.");
        }

        $count = max(1, $count);
        $label = trim((string) ($options['synthetic_label'] ?? 'SYNTHETIC_TEST_DATA'));
        if ($label === '') {
            $label = 'SYNTHETIC_TEST_DATA';
        }

        $table = $adapter->tableName();
        $rows = match ($table) {
            'fortnight_activities' => $this->generateSyntheticFortnightRows($count, $options),
            'spare_parts' => $this->generateSyntheticSparePartRows($count, $label),
            default => $this->generateSyntheticReferenceRows($adapter, $count, $label),
        };

        return [
            'rows' => $rows,
            'is_synthetic' => true,
            'synthetic_label' => $label,
            'warnings' => [
                "Generated {$count} explicitly labeled synthetic record(s) [{$label}] for non-production testing.",
            ],
        ];
    }

    private function validateExtension(string $extension): string
    {
        $ext = strtolower(ltrim(trim($extension), '.'));
        if ($ext === '' || in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
            throw new InvalidArgumentException("File extension '.{$ext}' is blocked for security reasons.");
        }
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new InvalidArgumentException("Unsupported import format '.{$ext}'. Allowed: " . implode(', ', self::ALLOWED_EXTENSIONS) . '.');
        }

        return $ext;
    }

    /**
     * @param callable(array<string, mixed>, int): void $onRow
     * @param array<string, string> $columnMapping
     */
    private function streamCsv(string $path, callable $onRow, array $columnMapping, ?int $maxRows): array
    {
        $delimiter = $this->detectCsvDelimiter($path);
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            throw new InvalidArgumentException('Unable to open CSV file for reading.');
        }

        $headers = [];
        $totalRows = 0;
        $neutralizedCount = 0;
        $warnings = [];
        $excelRowNumber = 0;

        try {
            while (($rawRow = fgetcsv($fh, 0, $delimiter)) !== false) {
                $excelRowNumber++;
                if ($excelRowNumber === 1 && isset($rawRow[0])) {
                    $rawRow[0] = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $rawRow[0]);
                }

                if ($this->isRowCompletelyEmpty($rawRow)) {
                    continue;
                }

                if (empty($headers)) {
                    $headers = $this->normalizeHeaders(array_slice($rawRow, 0, self::MAX_COLS), $columnMapping);
                    continue;
                }

                $assoc = [];
                foreach ($headers as $idx => $key) {
                    $cellVal = $rawRow[$idx] ?? null;
                    $assoc[$key] = $this->neutralizeImportCell($cellVal, $neutralizedCount);
                }

                $totalRows++;
                $onRow($assoc, $totalRows);

                if ($maxRows !== null && $totalRows >= $maxRows) {
                    break;
                }
            }
        } finally {
            fclose($fh);
        }

        if ($neutralizedCount > 0) {
            $warnings[] = "Neutralized {$neutralizedCount} cell(s) containing potential spreadsheet formula prefixes.";
        }

        return [
            'headers' => $headers,
            'total_rows' => $totalRows,
            'formula_cells_neutralized' => $neutralizedCount,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param callable(array<string, mixed>, int): void $onRow
     * @param array<string, string> $columnMapping
     */
    private function streamSpreadsheetWithReadFilter(
        string $path,
        string $ext,
        callable $onRow,
        array $columnMapping,
        ?int $maxRows,
        mixed $targetSheet
    ): array {
        $windowSize = self::STREAM_WINDOW_ROWS;
        $headers = [];
        $totalRows = 0;
        $neutralizedCount = 0;
        $warnings = [];
        $startRow = 1;
        $sheetName = is_string($targetSheet) && trim($targetSheet) !== '' ? trim($targetSheet) : null;

        while (true) {
            $endRow = $startRow + $windowSize - 1;
            $filter = new class($startRow, $endRow, self::MAX_COLS) implements IReadFilter {
                public function __construct(
                    private int $startRow,
                    private int $endRow,
                    private int $maxCol
                ) {}

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    if ($row < $this->startRow || $row > $this->endRow) {
                        return false;
                    }
                    return Coordinate::columnIndexFromString($columnAddress) <= $this->maxCol;
                }
            };

            $reader = match ($ext) {
                'xlsx' => new XlsxReader(),
                'ods' => new OdsReader(),
                'xls' => new XlsReader(),
                default => throw new InvalidArgumentException("Unsupported spreadsheet extension '.{$ext}'."),
            };
            $reader->setReadDataOnly(true);
            $reader->setReadFilter($filter);

            $spreadsheet = $reader->load($path);
            try {
                $ws = $sheetName !== null
                    ? ($spreadsheet->getSheetByName($sheetName) ?? throw new InvalidArgumentException("Sheet '{$sheetName}' not found in workbook."))
                    : $spreadsheet->getSheet(0);

                $highestRowInSheet = (int) $ws->getHighestDataRow();
                if ($highestRowInSheet < $startRow) {
                    break;
                }

                $windowLimitRow = min($endRow, $highestRowInSheet);
                $highestColIndex = min(self::MAX_COLS, Coordinate::columnIndexFromString($ws->getHighestDataColumn() ?: 'A'));

                for ($r = $startRow; $r <= $windowLimitRow; $r++) {
                    $rawRow = [];
                    $hasData = false;
                    for ($c = 1; $c <= $highestColIndex; $c++) {
                        $cell = $ws->getCell(Coordinate::stringFromColumnIndex($c) . $r);
                        $val = $cell->getValue();
                        if ($val instanceof RichText) {
                            $val = $val->getPlainText();
                        }
                        if ($val !== null && (is_int($val) || is_float($val)) && ExcelDate::isDateTime($cell)) {
                            try {
                                $val = ExcelDate::excelToDateTimeObject($val)->format('Y-m-d');
                            } catch (Throwable) {
                                // Keep scalar value
                            }
                        }
                        if ($val !== null && $val !== '') {
                            $hasData = true;
                        }
                        $rawRow[] = $val;
                    }

                    if (!$hasData) {
                        continue;
                    }

                    if (empty($headers)) {
                        $headers = $this->normalizeHeaders($rawRow, $columnMapping);
                        continue;
                    }

                    $assoc = [];
                    foreach ($headers as $idx => $key) {
                        $assoc[$key] = $this->neutralizeImportCell($rawRow[$idx] ?? null, $neutralizedCount);
                    }

                    $totalRows++;
                    $onRow($assoc, $totalRows);

                    if ($maxRows !== null && $totalRows >= $maxRows) {
                        return [
                            'headers' => $headers,
                            'total_rows' => $totalRows,
                            'formula_cells_neutralized' => $neutralizedCount,
                            'warnings' => $this->finalizeWarnings($warnings, $neutralizedCount),
                        ];
                    }
                }

                if ($windowLimitRow >= $highestRowInSheet) {
                    break;
                }
            } finally {
                $spreadsheet->disconnectWorksheets();
                unset($spreadsheet);
            }

            $startRow += $windowSize;
        }

        return [
            'headers' => $headers,
            'total_rows' => $totalRows,
            'formula_cells_neutralized' => $neutralizedCount,
            'warnings' => $this->finalizeWarnings($warnings, $neutralizedCount),
        ];
    }

    /**
     * @param array<int, string> $warnings
     * @return array<int, string>
     */
    private function finalizeWarnings(array $warnings, int $neutralizedCount): array
    {
        if ($neutralizedCount > 0) {
            $warnings[] = "Neutralized {$neutralizedCount} cell(s) containing potential spreadsheet formula prefixes.";
        }

        return $warnings;
    }

    /**
     * Validate XLSX/ODS ZIP container against ZIP bombs, XXE, external links, and VBA macros.
     */
    private function assertSafeZipArchive(string $path): void
    {
        if (!class_exists(ZipArchive::class)) {
            return;
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('Spreadsheet archive could not be opened or is corrupted.');
        }

        try {
            $numFiles = $zip->numFiles;
            if ($numFiles <= 0 || $numFiles > AiFileIngestService::MAX_ZIP_ENTRIES) {
                throw new InvalidArgumentException('Spreadsheet archive entry count exceeds safe processing limits.');
            }

            $totalUncompressed = 0;
            for ($i = 0; $i < $numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    continue;
                }
                $name = (string) ($stat['name'] ?? '');
                $lower = strtolower($name);

                if (
                    str_contains($lower, 'vbaproject')
                    || str_contains($lower, 'activex')
                    || str_contains($lower, '/macros/')
                    || preg_match('/(?:embeddings\/.*\.bin|\.(?:exe|dll|so|bat|cmd|ps1|sh|vbs|js))$/i', $lower)
                ) {
                    throw new InvalidArgumentException('Macro-enabled or binary embedded objects in spreadsheets are blocked.');
                }

                if (str_contains($lower, 'externallinks/') || str_contains($lower, 'external_links')) {
                    throw new InvalidArgumentException('External workbook references in spreadsheets are blocked.');
                }

                $uncompSize = max(0, (int) ($stat['size'] ?? 0));
                $compSize = max(0, (int) ($stat['comp_size'] ?? 0));
                $totalUncompressed += $uncompSize;

                if ($totalUncompressed > AiFileIngestService::MAX_ZIP_UNCOMPRESSED_BYTES) {
                    throw new InvalidArgumentException('Spreadsheet uncompressed payload exceeds safe processing limits.');
                }
                if ($compSize > 0 && ($uncompSize / $compSize) > AiFileIngestService::MAX_ZIP_COMPRESSION_RATIO && $uncompSize > 1048576) {
                    throw new InvalidArgumentException('Spreadsheet archive rejected: potential decompression bomb detected.');
                }

                if (preg_match('/\.(xml|rels)$/i', $lower) && $uncompSize <= 524288) {
                    $entryBytes = $zip->getFromIndex($i, 524288);
                    if (is_string($entryBytes)) {
                        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $entryBytes)) {
                            throw new InvalidArgumentException('Spreadsheet XML contains forbidden DOCTYPE/ENTITY declarations.');
                        }
                        if (str_ends_with($lower, '_rels/workbook.xml.rels') && preg_match('/TargetMode\s*=\s*["\']External["\']/i', $entryBytes)) {
                            throw new InvalidArgumentException('Spreadsheet contains external workbook relationships.');
                        }
                    }
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param array<int, mixed> $rawHeaders
     * @param array<string, string> $columnMapping
     * @return array<int, string>
     */
    private function normalizeHeaders(array $rawHeaders, array $columnMapping): array
    {
        $used = [];
        $headers = [];

        foreach ($rawHeaders as $idx => $raw) {
            $label = trim((string) ($raw ?? ''));
            if ($label !== '' && isset($columnMapping[$label])) {
                $key = trim((string) $columnMapping[$label]);
            } else {
                $ascii = Str::ascii($label);
                $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($ascii)), '_');
                if ($key !== '' && isset($columnMapping[$key])) {
                    $key = trim((string) $columnMapping[$key]);
                }
            }

            if ($key === '') {
                $key = 'col_' . ($idx + 1);
            }

            if (isset($used[$key])) {
                $suffix = 2;
                while (isset($used["{$key}_{$suffix}"])) {
                    $suffix++;
                }
                $key = "{$key}_{$suffix}";
            }

            $used[$key] = true;
            $headers[] = $key;
        }

        return $headers;
    }

    private function detectCsvDelimiter(string $path): string
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return ',';
        }
        $sample = (string) fread($fh, 4096);
        fclose($fh);

        $counts = [
            ',' => substr_count($sample, ','),
            ';' => substr_count($sample, ';'),
            "\t" => substr_count($sample, "\t"),
        ];
        arsort($counts);
        $best = array_key_first($counts);

        return ($counts[$best] ?? 0) > 0 ? (string) $best : ',';
    }

    /**
     * @param array<int, mixed> $row
     */
    private function isRowCompletelyEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if ($cell !== null && trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function generateSyntheticFortnightRows(int $count, array $options): array
    {
        $workforceIds = !empty($options['workforce_ids']) && is_array($options['workforce_ids'])
            ? array_values(array_map('intval', $options['workforce_ids']))
            : Workforce::whereNull('deleted_at')->orderBy('id')->limit(50)->pluck('id')->map(fn ($v) => (int) $v)->all();

        if (empty($workforceIds)) {
            throw new RuntimeException('Cannot generate synthetic fortnight_activities: no active workforces found in database.');
        }

        $section = !empty($options['section_id'])
            ? Section::whereNull('deleted_at')->find((int) $options['section_id'])
            : Section::whereNull('deleted_at')->orderBy('id')->first();
        $corporal = ($section === null)
            ? (!empty($options['corporal_id'])
                ? Corporal::whereNull('deleted_at')->find((int) $options['corporal_id'])
                : Corporal::whereNull('deleted_at')->orderBy('id')->first())
            : null;

        if ($section === null && $corporal === null) {
            throw new RuntimeException('Cannot generate synthetic fortnight_activities: no active section or corporal found in database.');
        }

        $startDate = !empty($options['start_date'])
            ? Carbon::parse((string) $options['start_date'])->startOfDay()
            : now()->startOfMonth();

        // Advance day-by-day across workforces so unique (workforce_id, date, fortnight_period) keys don't collide
        $paidKeys = WorkforceFortnightPayment::whereIn('workforce_id', $workforceIds)
            ->where('is_paid', true)
            ->get()
            ->mapWithKeys(fn ($p) => ["{$p->workforce_id}|{$p->year}-{$p->month}|{$p->fortnight_period}" => true])
            ->all();

        $rows = [];
        $wfCount = count($workforceIds);
        $dayOffset = 0;
        $attempts = 0;
        $maxAttempts = max(500, $count * 5);

        while (count($rows) < $count && $attempts < $maxAttempts) {
            $attempts++;
            $wfIdx = ($attempts - 1) % $wfCount;
            if ($attempts > 1 && $wfIdx === 0) {
                $dayOffset++;
            }
            $wfId = $workforceIds[$wfIdx];
            $date = $startDate->copy()->addDays($dayOffset);
            $period = ((int) $date->day <= 15) ? 'Q1' : 'Q2';
            $paidKey = "{$wfId}|{$date->year}-{$date->month}|{$period}";
            if (isset($paidKeys[$paidKey])) {
                continue;
            }

            $rows[] = [
                'workforce_id' => $wfId,
                'date' => $date->toDateString(),
                'fortnight_period' => $period,
                'section_id' => $section?->id,
                'corporal_id' => $section === null ? $corporal?->id : null,
                'price' => (float) ($section?->daily_price ?? $corporal?->daily_price ?? 120.00),
                'is_fixed_price' => false,
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function generateSyntheticSparePartRows(int $count, string $label): array
    {
        $rows = [];
        $prefix = 'SYNTH-' . strtoupper(Str::random(4));
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'reference' => "{$prefix}-" . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'name' => "[{$label}] Synthetic Spare Part #{$i}",
                'unit' => 'pcs',
                'current_stock' => 0,
                'min_stock' => 5,
                'unit_price' => 100.00,
                'condition' => 'new',
                'is_active' => true,
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function generateSyntheticReferenceRows(DataEntryAdapterInterface $adapter, int $count, string $label): array
    {
        $fields = $adapter->writableFieldsMetadata();
        $rows = [];
        $tag = strtoupper(Str::random(4));

        for ($i = 1; $i <= $count; $i++) {
            $row = [];
            $baseLabel = "[{$label}] {$adapter->tableName()} {$tag}-{$i}";

            if (isset($fields['name'])) {
                $row['name'] = $baseLabel;
            }
            if (isset($fields['name_fr'])) {
                $row['name_fr'] = $baseLabel;
            }
            if (isset($fields['name_en'])) {
                $row['name_en'] = $baseLabel;
            }
            if (isset($fields['full_name'])) {
                $row['full_name'] = $baseLabel;
            }
            if (isset($fields['registration_plate'])) {
                $row['registration_plate'] = "SYN-{$tag}-{$i}";
            }
            if (isset($fields['daily_price'])) {
                $row['daily_price'] = 100.00;
            }
            if (isset($fields['code'])) {
                $row['code'] = "SYN{$tag}{$i}";
            }

            $rows[] = $row;
        }

        return $rows;
    }
}
