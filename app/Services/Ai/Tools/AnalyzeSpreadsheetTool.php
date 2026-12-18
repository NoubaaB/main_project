<?php

namespace App\Services\Ai\Tools;

use App\Models\AiAttachment;
use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\Multimodal\AiFileIngestService;

class AnalyzeSpreadsheetTool implements AiToolInterface
{
    private const VALID_MODES = ['summary', 'filter', 'aggregate', 'anomalies'];

    public function __construct(
        private AiFileIngestService $fileIngest
    ) {}

    public function name(): string
    {
        return 'analyze_spreadsheet';
    }

    public function description(): string
    {
        return 'Read, filter, group/aggregate across ALL rows, and detect anomalies in an uploaded spreadsheet attachment (XLSX, XLS, CSV, ODS) belonging to the current user. Strictly read-only.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'attachment_uuid' => [
                    'type' => 'string',
                    'description' => 'UUID of the user-owned spreadsheet attachment. Optional when a single spreadsheet is attached in the current turn.',
                ],
                'mode' => [
                    'type' => 'string',
                    'enum' => self::VALID_MODES,
                    'description' => 'Analysis mode: summary (default), filter, aggregate, or anomalies.',
                ],
                'sheet' => [
                    'type' => 'string',
                    'description' => 'Optional worksheet name (defaults to the first sheet).',
                ],
                'select' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Optional column keys or labels to project when mode is "filter".',
                ],
                'filters' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'column' => ['type' => 'string'],
                            'operator' => [
                                'type' => 'string',
                                'enum' => ['=', '!=', 'contains', '>', '>=', '<', '<=', 'is_null', 'is_not_null'],
                            ],
                            'value' => ['description' => 'Comparison value for filter predicate.'],
                        ],
                        'required' => ['column', 'operator'],
                    ],
                ],
                'group_by' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Columns to group by when mode is "aggregate".',
                ],
                'aggregates' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'fn' => ['type' => 'string', 'enum' => ['count', 'sum', 'avg', 'min', 'max']],
                            'column' => ['type' => 'string'],
                            'alias' => ['type' => 'string'],
                        ],
                        'required' => ['fn'],
                    ],
                ],
                'sort' => [
                    'type' => 'object',
                    'properties' => [
                        'column' => ['type' => 'string'],
                        'direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                    ],
                ],
                'offset' => ['type' => 'integer', 'minimum' => 0],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ],
            'required' => [],
        ];
    }

    public function requiredPermissions(): array
    {
        return ['ai_prompt.view'];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];

        $uuid = isset($arguments['attachment_uuid']) ? trim((string) $arguments['attachment_uuid']) : '';
        if ($uuid !== '' && !preg_match('/^[0-9a-f\-]{32,36}$/i', $uuid)) {
            $errors[] = 'attachment_uuid must be a valid UUID.';
        }

        $mode = strtolower(trim((string) ($arguments['mode'] ?? 'summary')));
        if (!in_array($mode, self::VALID_MODES, true)) {
            $errors[] = 'Invalid mode. Allowed: ' . implode(', ', self::VALID_MODES) . '.';
        }

        $sheet = isset($arguments['sheet']) ? trim((string) $arguments['sheet']) : null;
        $select = is_array($arguments['select'] ?? null)
            ? array_values(array_filter(array_map('strval', $arguments['select'])))
            : [];
        $filters = is_array($arguments['filters'] ?? null) ? array_slice($arguments['filters'], 0, 15) : [];
        $groupBy = is_array($arguments['group_by'] ?? null)
            ? array_values(array_slice(array_filter(array_map('strval', $arguments['group_by'])), 0, 6))
            : [];
        $aggregates = is_array($arguments['aggregates'] ?? null) ? array_slice($arguments['aggregates'], 0, 10) : [];
        $sort = is_array($arguments['sort'] ?? null) ? $arguments['sort'] : null;
        $offset = max(0, (int) ($arguments['offset'] ?? 0));
        $limit = max(1, min(100, (int) ($arguments['limit'] ?? 50)));

        return [
            'valid' => empty($errors),
            'arguments' => [
                'attachment_uuid' => $uuid !== '' ? $uuid : null,
                'mode' => $mode,
                'sheet' => $sheet !== '' ? $sheet : null,
                'select' => $select,
                'filters' => $filters,
                'group_by' => $groupBy,
                'aggregates' => $aggregates,
                'sort' => $sort,
                'offset' => $offset,
                'limit' => $limit,
            ],
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $uuid = $validatedArguments['attachment_uuid'] ?? null;

        if ($uuid === null) {
            $ctxUuids = is_array($context['attachment_uuids'] ?? null) ? $context['attachment_uuids'] : [];
            $spreadsheets = AiAttachment::forUser($user)
                ->ready()
                ->where('kind', AiAttachment::KIND_SPREADSHEET)
                ->when(!empty($ctxUuids), fn ($q) => $q->byUuids($ctxUuids))
                ->orderByDesc('id')
                ->limit(2)
                ->get();

            if ($spreadsheets->count() === 1) {
                $attachment = $spreadsheets->first();
            } else {
                return [
                    'ok' => false,
                    'error' => $spreadsheets->isEmpty()
                        ? 'No accessible spreadsheet attachment found for your user.'
                        : 'Multiple spreadsheets are attached; please specify attachment_uuid.',
                ];
            }
        } else {
            $attachment = AiAttachment::forUser($user)
                ->ready()
                ->where('uuid', $uuid)
                ->first();

            if (!$attachment) {
                return [
                    'ok' => false,
                    'permission_denied' => true,
                    'error' => 'Spreadsheet attachment not found or not owned by the current user.',
                ];
            }
        }

        return $this->fileIngest->querySpreadsheet($attachment, $validatedArguments);
    }
}
