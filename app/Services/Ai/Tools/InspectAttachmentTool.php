<?php

namespace App\Services\Ai\Tools;

use App\Models\AiAttachment;
use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\Multimodal\AiFileIngestService;

class InspectAttachmentTool implements AiToolInterface
{
    private const VALID_MODES = ['list', 'summary', 'excerpt', 'search'];

    public function __construct(
        private AiFileIngestService $fileIngest
    ) {}

    public function name(): string
    {
        return 'inspect_attachment';
    }

    public function description(): string
    {
        return 'List current user attachments or inspect/search text excerpts inside uploaded PDF, TXT, MD, JSON, or XML documents (plus image/spreadsheet metadata). Strictly owner-scoped and read-only.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'mode' => [
                    'type' => 'string',
                    'enum' => self::VALID_MODES,
                    'description' => 'Inspection mode: list, summary (default), excerpt, or search.',
                ],
                'attachment_uuid' => [
                    'type' => 'string',
                    'description' => 'UUID of the user-owned attachment (required unless mode is "list" or a single attachment is present in the turn).',
                ],
                'query' => [
                    'type' => 'string',
                    'description' => 'Keyword string when mode is "search".',
                ],
                'offset' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'description' => 'Character offset for "excerpt" mode.',
                ],
                'length' => [
                    'type' => 'integer',
                    'minimum' => 100,
                    'maximum' => 8000,
                    'description' => 'Max characters for "excerpt" mode (default 4000).',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 30,
                    'description' => 'Max items/matches for "list" or "search" mode.',
                ],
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
        return 15;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];

        $mode = strtolower(trim((string) ($arguments['mode'] ?? 'summary')));
        if (!in_array($mode, self::VALID_MODES, true)) {
            $errors[] = 'Invalid mode. Allowed: ' . implode(', ', self::VALID_MODES) . '.';
        }

        $uuid = isset($arguments['attachment_uuid']) ? trim((string) $arguments['attachment_uuid']) : '';
        if ($uuid !== '' && !preg_match('/^[0-9a-f\-]{32,36}$/i', $uuid)) {
            $errors[] = 'attachment_uuid must be a valid UUID.';
        }

        $query = isset($arguments['query']) ? trim((string) $arguments['query']) : '';
        if ($mode === 'search' && $query === '') {
            $errors[] = 'query is required when mode is "search".';
        }

        $offset = max(0, (int) ($arguments['offset'] ?? 0));
        $length = max(100, min(8000, (int) ($arguments['length'] ?? 4000)));
        $limit = max(1, min(30, (int) ($arguments['limit'] ?? 15)));

        return [
            'valid' => empty($errors),
            'arguments' => [
                'mode' => $mode,
                'attachment_uuid' => $uuid !== '' ? $uuid : null,
                'query' => $query,
                'offset' => $offset,
                'length' => $length,
                'limit' => $limit,
            ],
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $mode = $validatedArguments['mode'] ?? 'summary';
        $ctxUuids = is_array($context['attachment_uuids'] ?? null) ? $context['attachment_uuids'] : [];

        if ($mode === 'list') {
            $limit = (int) ($validatedArguments['limit'] ?? 15);
            $query = AiAttachment::forUser($user)->ready();
            if (!empty($ctxUuids)) {
                $query->byUuids($ctxUuids);
            } elseif (!empty($context['conversation_id'])) {
                $query->where('conversation_id', (int) $context['conversation_id']);
            }
            $rows = $query->orderByDesc('id')->limit($limit)->get();

            return [
                'ok' => true,
                'tool_kind' => 'inspect_attachment',
                'mode' => 'list',
                'attachments' => $rows->map(fn (AiAttachment $a) => $a->toClientPayload())->all(),
                'row_count' => $rows->count(),
                'truncated' => false,
            ];
        }

        $uuid = $validatedArguments['attachment_uuid'] ?? null;
        if ($uuid === null) {
            $candidates = AiAttachment::forUser($user)
                ->ready()
                ->when(!empty($ctxUuids), fn ($q) => $q->byUuids($ctxUuids))
                ->orderByDesc('id')
                ->limit(2)
                ->get();

            if ($candidates->count() === 1) {
                $attachment = $candidates->first();
            } else {
                return [
                    'ok' => false,
                    'error' => $candidates->isEmpty()
                        ? 'No accessible attachments found.'
                        : 'Multiple attachments found; please specify attachment_uuid.',
                ];
            }
        } else {
            $attachment = AiAttachment::forUser($user)->ready()->where('uuid', $uuid)->first();
            if (!$attachment) {
                return [
                    'ok' => false,
                    'permission_denied' => true,
                    'error' => 'Attachment not found or not owned by the current user.',
                ];
            }
        }

        return $this->fileIngest->inspectDocument($attachment, $validatedArguments);
    }
}
