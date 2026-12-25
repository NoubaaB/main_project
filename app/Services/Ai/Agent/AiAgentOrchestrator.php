<?php

namespace App\Services\Ai\Agent;

use App\Models\AiToolCall;
use App\Models\User;
use App\Services\Ai\AiContentSanitizer;
use App\Services\Ai\AiUiBlueprintService;
use App\Services\Ai\UnslothClient;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Native multi-round OpenAI tool-calling agent orchestrator with strict Phase 2 RBAC,
 * lifecycle audit logging, duplicate-call blocking, and cooperative cancellation.
 */
class AiAgentOrchestrator
{
    public const MAX_ROUNDS = 6;
    public const MAX_TOOL_RESULT_CHARS = 24000;

    public function __construct(
        private UnslothClient $lm,
        private AiToolRegistry $registry,
        private AiPermissionGuard $guard,
        private AiToolExecutionLogger $logger,
        private AiUiBlueprintService $uiBlueprintService,
        private ?AiProposalToolRegistry $proposalRegistry = null
    ) {}

    /**
     * Run a bounded native tool-calling loop against the configured LLM backend.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array<string, mixed> $options
     * @param array<string, callable> $callbacks
     * @return array{
     *   ok: bool,
     *   agent_run_id: string,
     *   content: string,
     *   reasoning: ?string,
     *   thinking_ms: ?int,
     *   model: string,
     *   usage: array<string, mixed>,
     *   rounds: int,
     *   tool_calls: array<int, array<string, mixed>>,
     *   sql_queries: array<int, array<string, mixed>>,
     *   ui_components: array<int, array<string, mixed>>,
     *   mutation_proposals: array<int, array<string, mixed>>,
     *   export_uuids: array<int, string>,
     *   aborted: bool,
     *   finish_reason: ?string
     * }
     */
    public function run(
        User $user,
        array $messages,
        string $model,
        array $options = [],
        array $callbacks = []
    ): array {
        $agentRunId = (string) Str::uuid();
        $resolvedModel = trim($model) !== '' ? trim($model) : $this->lm->getDefaultModel();

        if (!$this->guard->canAccessAssistant($user)) {
            return [
                'ok' => false,
                'agent_run_id' => $agentRunId,
                'content' => 'You do not have permission to access the AI assistant.',
                'reasoning' => null,
                'thinking_ms' => null,
                'model' => $resolvedModel,
                'usage' => [],
                'rounds' => 0,
                'tool_calls' => [],
                'sql_queries' => [],
                'ui_components' => [],
                'mutation_proposals' => [],
                'export_uuids' => [],
                'aborted' => false,
                'finish_reason' => 'denied',
            ];
        }

        $stream = (bool) ($options['stream'] ?? false);
        $thinkingMode = $this->lm->resolveThinkingModeForModel(
            $resolvedModel,
            (string) ($options['thinking_mode'] ?? 'medium')
        );
        $incognito = (bool) ($options['incognito'] ?? false);
        $conversationId = (!$incognito && isset($options['conversation_id'])) ? (int) $options['conversation_id'] : null;
        $aiMessageId = (!$incognito && isset($options['ai_message_id'])) ? (int) $options['ai_message_id'] : null;
        $canViewSql = array_key_exists('can_view_sql', $options)
            ? (bool) $options['can_view_sql']
            : $this->guard->canViewSql($user);
        $canViewThinking = array_key_exists('can_view_thinking', $options)
            ? (bool) $options['can_view_thinking']
            : $this->guard->canViewThinking($user);
        $attachmentUuids = is_array($options['attachment_uuids'] ?? null)
            ? array_values(array_filter(array_map('strval', $options['attachment_uuids'])))
            : [];

        $shouldAbortCb = $callbacks['shouldAbort'] ?? null;
        $isAborted = static function () use ($shouldAbortCb): bool {
            if (function_exists('connection_aborted') && @connection_aborted() === 1) {
                return true;
            }

            return is_callable($shouldAbortCb) && (bool) $shouldAbortCb();
        };

        $workingMessages = $this->guard->sanitizeConversationHistory($user, $messages);
        $openAiTools = array_merge(
            $this->registry->getOpenAiToolDefinitions($user),
            $this->proposalRegistry ? $this->proposalRegistry->getOpenAiToolDefinitions($user) : []
        );

        $roundsExecuted = 0;
        $toolCallRecords = [];
        $sqlQueries = [];
        $uiComponents = [];
        $mutationProposals = [];
        $exportUuids = [];
        $inMemorySignatures = [];
        $lastContent = '';
        $reasoningParts = [];
        $totalThinkingMs = 0;
        $totalUsage = [
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => 0,
        ];
        $actualModel = $resolvedModel;
        $finishReason = null;
        $aborted = false;
        $exhaustedWithToolCalls = false;
        $hasStreamedAnswer = false;

        $wrapStreamCallbacks = function (array $baseCallbacks) use ($stream, &$hasStreamedAnswer): array {
            if (!$stream || !is_callable($baseCallbacks['onAnswerDelta'] ?? null)) {
                return $baseCallbacks;
            }

            $origOnAnswerDelta = $baseCallbacks['onAnswerDelta'];
            $wrapped = $baseCallbacks;
            $wrapped['onAnswerDelta'] = static function (string $delta) use (
                $origOnAnswerDelta,
                &$hasStreamedAnswer
            ): void {
                if ($delta === '') {
                    return;
                }
                $hasStreamedAnswer = true;
                $origOnAnswerDelta($delta);
            };

            return $wrapped;
        };

        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            if ($isAborted()) {
                $aborted = true;
                $finishReason = 'aborted';
                break;
            }

            $roundsExecuted = $round;
            $this->emitCallback($callbacks, 'onStage', [[
                'stage' => $round === 1 ? 'thinking' : 'synthesizing',
                'round' => $round,
                'agent_run_id' => $agentRunId,
            ]]);

            $roundCallbacks = $wrapStreamCallbacks($callbacks);
            $callOptions = $this->buildLmOptions($options, $thinkingMode, $openAiTools);
            $response = $this->invokeModel(
                $workingMessages,
                $resolvedModel,
                $callOptions,
                $stream,
                $roundCallbacks,
                $canViewThinking,
                $isAborted
            );

            $actualModel = (string) ($response['model'] ?? $actualModel);
            $finishReason = $response['finish_reason'] ?? $finishReason;
            $this->accumulateUsage($totalUsage, is_array($response['usage'] ?? null) ? $response['usage'] : []);

            if (!empty($response['reasoning'])) {
                $reasoningParts[] = (string) $response['reasoning'];
            }
            if (!empty($response['thinking_ms'])) {
                $totalThinkingMs += (int) $response['thinking_ms'];
            }

            if (!empty($response['aborted']) || $isAborted()) {
                $aborted = true;
                $finishReason = 'aborted';
                $lastContent = (string) ($response['content'] ?? $lastContent);
                break;
            }

            $rawToolCalls = is_array($response['tool_calls'] ?? null) ? $response['tool_calls'] : [];
            if (empty($rawToolCalls)) {
                $lastContent = (string) ($response['content'] ?? '');
                break;
            }

            // Discard any intermediate pre-tool narration streamed during a tool-calling round
            // so the final user-visible answer ONLY contains the final non-tool synthesis round.
            if ($hasStreamedAnswer) {
                $hasStreamedAnswer = false;
                $this->emitCallback($callbacks, 'onAnswerReset', [[
                    'reason' => 'tool_round',
                    'round' => $round,
                    'agent_run_id' => $agentRunId,
                ]]);
            }

            // Ensure every tool call has normalized structure even if UnslothClient was mocked.
            $normalizedToolCalls = $this->ensureNormalizedToolCalls($rawToolCalls);

            $this->emitCallback($callbacks, 'onStage', [[
                'stage' => 'running_tools',
                'round' => $round,
                'tool_count' => count($normalizedToolCalls),
                'agent_run_id' => $agentRunId,
            ]]);

            $toolResultsByCallId = [];

            foreach ($normalizedToolCalls as $tc) {
                if ($isAborted()) {
                    $aborted = true;
                    $finishReason = 'aborted';
                    break 2;
                }

                $toolCallId = (string) ($tc['id'] ?? '');
                $fn = is_array($tc['function'] ?? null) ? $tc['function'] : [];
                $toolName = trim((string) ($fn['name'] ?? ''));
                $rawArgsString = (string) ($fn['arguments'] ?? '{}');
                $decodedArgs = is_array($tc['arguments_decoded'] ?? null) ? $tc['arguments_decoded'] : null;
                $argsJsonValid = (bool) ($tc['arguments_valid'] ?? false);
                $argsJsonError = $tc['arguments_error'] ?? null;

                $rawArgsForLog = is_array($decodedArgs)
                    ? $decodedArgs
                    : ['raw_arguments' => $rawArgsString];
                $rawSignature = $this->logger->computeCallSignature($toolName, $rawArgsForLog);

                $tool = $this->registry->get($toolName);
                $isProposalTool = false;
                if ($tool === null && $this->proposalRegistry !== null) {
                    $tool = $this->proposalRegistry->get($toolName);
                    $isProposalTool = $tool !== null;
                }
                $requiredPerms = $tool ? $tool->requiredPermissions() : [];

                $record = $this->logger->recordPending(
                    user: $user,
                    agentRunId: $agentRunId,
                    toolCallId: $toolCallId,
                    toolName: $toolName,
                    roundNumber: $round,
                    arguments: $rawArgsForLog,
                    requiredPermissions: $requiredPerms,
                    conversationId: $conversationId,
                    aiMessageId: $aiMessageId,
                    modelId: $actualModel,
                    incognito: $incognito,
                    callSignature: $rawSignature
                );

                $this->emitCallback($callbacks, 'onToolStart', [[
                    'id' => $record->id,
                    'agent_run_id' => $agentRunId,
                    'tool_call_id' => $record->tool_call_id ?? $toolCallId,
                    'tool_name' => $toolName,
                    'round_number' => $round,
                    'status' => AiToolCall::STATUS_RUNNING,
                    'arguments_preview' => $this->buildArgumentsPreview($rawArgsForLog, $canViewSql),
                ]]);

                $startedAt = microtime(true);
                $toolResultPayload = $this->executeSingleToolCall(
                    user: $user,
                    tool: $tool,
                    toolName: $toolName,
                    toolCallId: $toolCallId,
                    agentRunId: $agentRunId,
                    round: $round,
                    record: $record,
                    decodedArgs: $decodedArgs,
                    argsJsonValid: $argsJsonValid,
                    argsJsonError: is_string($argsJsonError) ? $argsJsonError : null,
                    rawSignature: $rawSignature,
                    inMemorySignatures: $inMemorySignatures,
                    conversationId: $conversationId,
                    aiMessageId: $aiMessageId,
                    canViewSql: $canViewSql,
                    startedAt: $startedAt,
                    sqlQueries: $sqlQueries,
                    uiComponents: $uiComponents,
                    mutationProposals: $mutationProposals,
                    exportUuids: $exportUuids,
                    callbacks: $callbacks,
                    attachmentUuids: $attachmentUuids,
                    isProposalTool: $isProposalTool
                );

                $record->refresh();
                $clientSummary = $record->toClientSummary($canViewSql);
                $toolCallRecords[] = $clientSummary;
                $this->emitCallback($callbacks, 'onToolResult', [$clientSummary]);

                $toolResultsByCallId[$toolCallId] = $this->formatToolResultForLlm($toolResultPayload, $canViewSql);
            }

            $sanitizedRoundContent = AiContentSanitizer::stripLeakedToolCallXml((string) ($response['content'] ?? ''));
            $workingMessages = UnslothClient::appendToolRoundMessages(
                $workingMessages,
                $normalizedToolCalls,
                $toolResultsByCallId,
                $sanitizedRoundContent !== '' ? $sanitizedRoundContent : null
            );

            if ($round === self::MAX_ROUNDS) {
                $exhaustedWithToolCalls = true;
            }
        }

        if (!$aborted && $exhaustedWithToolCalls) {
            $this->emitCallback($callbacks, 'onStage', [[
                'stage' => 'synthesizing',
                'round' => self::MAX_ROUNDS + 1,
                'agent_run_id' => $agentRunId,
            ]]);

            $workingMessages[] = [
                'role' => 'user',
                'content' => '[System Notice: Maximum tool-calling rounds reached and tools are now disabled for this final response. Synthesize a clear, concise final answer for the user using ONLY the tool results already retrieved above. NEVER emit <tool_call>, <function=...>, <parameter=...>, or raw tool invocation markup.]',
            ];

            $synthesisCallbacks = $wrapStreamCallbacks($callbacks);
            $synthesisOptions = $this->buildLmOptions($options, $thinkingMode, []);
            $synthesisResponse = $this->invokeModel(
                $workingMessages,
                $resolvedModel,
                $synthesisOptions,
                $stream,
                $synthesisCallbacks,
                $canViewThinking,
                $isAborted
            );

            $actualModel = (string) ($synthesisResponse['model'] ?? $actualModel);
            $finishReason = $synthesisResponse['finish_reason'] ?? $finishReason;
            $this->accumulateUsage($totalUsage, is_array($synthesisResponse['usage'] ?? null) ? $synthesisResponse['usage'] : []);

            if (!empty($synthesisResponse['reasoning'])) {
                $reasoningParts[] = (string) $synthesisResponse['reasoning'];
            }
            if (!empty($synthesisResponse['thinking_ms'])) {
                $totalThinkingMs += (int) $synthesisResponse['thinking_ms'];
            }

            if (!empty($synthesisResponse['aborted']) || $isAborted()) {
                $aborted = true;
                $finishReason = 'aborted';
            }

            $lastContent = (string) ($synthesisResponse['content'] ?? $lastContent);
        }

        $extracted = $this->uiBlueprintService->extractAllFences($lastContent, $user);
        $cleanContent = AiContentSanitizer::stripLeakedToolCallXml(trim((string) ($extracted['clean_text'] ?? $lastContent)));
        if (!empty($extracted['ui_components'])) {
            $this->appendValidatedUiComponents($extracted['ui_components'], $user, $uiComponents, $callbacks);
        }

        // Collect any export UUIDs present in validated file_export UI blocks
        foreach ($uiComponents as $comp) {
            if (is_array($comp) && ($comp['type'] ?? null) === 'file_export' && !empty($comp['export_uuid']) && is_string($comp['export_uuid'])) {
                $exportUuids[] = $comp['export_uuid'];
            }
        }
        $exportUuids = array_values(array_unique($exportUuids));

        // If stripping leaked XML left prose empty while a file_export card is ready, produce a concise summary sentence
        if ($cleanContent === '' && !$aborted) {
            $exportSummary = $this->buildFileExportFallbackSummary($uiComponents);
            if ($exportSummary !== null) {
                $cleanContent = $exportSummary;
            }
        }

        $combinedReasoning = trim(implode("\n\n", array_filter($reasoningParts, static fn (string $r): bool => trim($r) !== '')));

        return [
            'ok' => !$aborted,
            'agent_run_id' => $agentRunId,
            'content' => $cleanContent,
            'reasoning' => ($canViewThinking && $combinedReasoning !== '') ? $combinedReasoning : null,
            'thinking_ms' => ($canViewThinking && $totalThinkingMs > 0) ? $totalThinkingMs : null,
            'model' => $actualModel,
            'usage' => $totalUsage,
            'rounds' => $roundsExecuted,
            'tool_calls' => $toolCallRecords,
            'sql_queries' => $canViewSql ? $sqlQueries : [],
            'ui_components' => $uiComponents,
            'mutation_proposals' => $mutationProposals,
            'export_uuids' => $exportUuids,
            'aborted' => $aborted,
            'finish_reason' => $finishReason,
        ];
    }

    /**
     * Execute one tool call with strict permission, argument, duplicate, and timeout guards.
     *
     * @param array<string, mixed>|null $decodedArgs
     * @param array<string, bool> $inMemorySignatures
     * @param array<int, array<string, mixed>> $sqlQueries
     * @param array<int, array<string, mixed>> $uiComponents
     * @param array<int, array<string, mixed>> $mutationProposals
     * @param array<string, callable> $callbacks
     * @return array<string, mixed>
     */
    private function executeSingleToolCall(
        User $user,
        ?AiToolInterface $tool,
        string $toolName,
        string $toolCallId,
        string $agentRunId,
        int $round,
        AiToolCall $record,
        ?array $decodedArgs,
        bool $argsJsonValid,
        ?string $argsJsonError,
        string $rawSignature,
        array &$inMemorySignatures,
        ?int $conversationId,
        ?int $aiMessageId,
        bool $canViewSql,
        float $startedAt,
        array &$sqlQueries,
        array &$uiComponents,
        array &$mutationProposals,
        array &$exportUuids,
        array $callbacks,
        array $attachmentUuids = [],
        bool $isProposalTool = false
    ): array {
        if ($tool === null) {
            $err = "Unknown or unregistered tool '{$toolName}'.";
            $this->logger->markValidationError($record, $err, $this->elapsedMs($startedAt));

            return ['ok' => false, 'error' => $err];
        }

        $permCheck = $isProposalTool && $this->proposalRegistry !== null
            ? $this->proposalRegistry->canExecuteProposalTool($user, $tool)
            : $this->guard->canExecuteTool($user, $tool);
        if (empty($permCheck['allowed'])) {
            $reason = (string) ($permCheck['reason'] ?? 'Permission denied.');
            $this->logger->markDenied(
                $record,
                $reason,
                $permCheck['required_permissions'] ?? [],
                $this->elapsedMs($startedAt)
            );

            return ['ok' => false, 'permission_denied' => true, 'error' => $reason];
        }

        if (!$argsJsonValid || !is_array($decodedArgs)) {
            $err = 'Invalid JSON tool arguments: ' . ($argsJsonError ?: 'Expected JSON object.');
            $this->logger->markValidationError($record, $err, $this->elapsedMs($startedAt));

            return ['ok' => false, 'error' => $err];
        }

        $validation = $tool->validateArguments($decodedArgs);
        if (empty($validation['valid'])) {
            $errors = is_array($validation['errors'] ?? null) && !empty($validation['errors'])
                ? array_values(array_map('strval', $validation['errors']))
                : ['Invalid tool arguments.'];
            $err = implode('; ', $errors);
            $this->logger->markValidationError($record, $err, $this->elapsedMs($startedAt));

            return ['ok' => false, 'errors' => $errors, 'error' => $err];
        }

        $validatedArgs = is_array($validation['arguments'] ?? null) ? $validation['arguments'] : $decodedArgs;
        $normalizedSignature = $this->logger->computeCallSignature($toolName, $validatedArgs);

        $isDuplicate = isset($inMemorySignatures[$rawSignature])
            || isset($inMemorySignatures[$normalizedSignature])
            || $this->logger->hasExecutedSignature($agentRunId, $normalizedSignature)
            || ($normalizedSignature !== $rawSignature && $this->logger->hasExecutedSignature($agentRunId, $rawSignature));

        if ($isDuplicate) {
            $reason = "Duplicate tool call blocked in current agent run for '{$toolName}' with identical arguments.";
            $this->logger->markDuplicateBlocked($record, $reason, $this->elapsedMs($startedAt), $normalizedSignature);

            return ['ok' => false, 'duplicate_blocked' => true, 'error' => $reason];
        }

        $inMemorySignatures[$rawSignature] = true;
        $inMemorySignatures[$normalizedSignature] = true;
        $this->logger->markRunning($record, $validatedArgs, $normalizedSignature);

        $execStartedAt = microtime(true);
        $timeoutSeconds = max(1, $tool->timeoutSeconds());

        try {
            $rawResult = $tool->execute($user, $validatedArgs, [
                'agent_run_id' => $agentRunId,
                'round_number' => $round,
                'tool_call_id' => $toolCallId,
                'conversation_id' => $conversationId,
                'ai_message_id' => $aiMessageId,
                'can_view_sql' => $canViewSql,
                'timeout_seconds' => $timeoutSeconds,
                'attachment_uuids' => $attachmentUuids,
            ]);

            $elapsedSec = microtime(true) - $execStartedAt;
            $durationMs = $this->elapsedMs($execStartedAt);

            if (!is_array($rawResult)) {
                throw new RuntimeException('Tool execution returned an invalid non-array result.');
            }

            if ($elapsedSec > $timeoutSeconds) {
                $timeoutErr = "Tool '{$toolName}' exceeded timeout of {$timeoutSeconds}s ({$durationMs}ms).";
                $this->logger->markTimeout($record, $timeoutErr, $durationMs);

                return ['ok' => false, 'timeout' => true, 'error' => $timeoutErr];
            }

            if (($rawResult['ok'] ?? true) === false) {
                $toolErr = (string) ($rawResult['error'] ?? 'Tool execution failed.');
                if (!empty($rawResult['permission_denied'])) {
                    $deniedPerms = is_array($rawResult['denied_tables'] ?? null) ? $rawResult['denied_tables'] : [];
                    $this->logger->markDenied($record, $toolErr, $deniedPerms, $durationMs);
                } elseif (!empty($rawResult['timeout']) || !empty($rawResult['timed_out']) || $this->isTimeoutMessage($toolErr)) {
                    $this->logger->markTimeout($record, $toolErr, $durationMs);
                } else {
                    $this->logger->markError($record, $toolErr, $durationMs);
                }

                return $rawResult;
            }

            $this->logger->markSuccess($record, $rawResult, $durationMs);

            $this->collectSqlMetadata($rawResult, $toolName, $durationMs, $sqlQueries, $canViewSql, $callbacks);
            if (!empty($rawResult['export_uuid']) && is_string($rawResult['export_uuid'])) {
                $exportUuids[] = $rawResult['export_uuid'];
            }
            if (!empty($rawResult['ui_components']) && is_array($rawResult['ui_components'])) {
                $this->appendValidatedUiComponents($rawResult['ui_components'], $user, $uiComponents, $callbacks);
            }
            if ($isProposalTool && !empty($rawResult['proposal']) && is_array($rawResult['proposal'])) {
                $mutationProposals[] = $rawResult['proposal'];
                $this->emitCallback($callbacks, 'onMutationProposal', [$rawResult['proposal']]);
            }

            return $rawResult;
        } catch (Throwable $e) {
            $elapsedSec = microtime(true) - $execStartedAt;
            $durationMs = $this->elapsedMs($execStartedAt);

            if ($this->isTimeoutException($e) || $elapsedSec > $timeoutSeconds) {
                $timeoutErr = "Tool '{$toolName}' timed out: " . $e->getMessage();
                $this->logger->markTimeout($record, $timeoutErr, $durationMs);

                return [
                    'ok' => false,
                    'timeout' => true,
                    'timed_out' => true,
                    'error' => $canViewSql
                        ? $this->logger->sanitizeError($timeoutErr)
                        : "Tool '{$toolName}' timed out before completion.",
                ];
            }

            $this->logger->markError($record, $e->getMessage(), $durationMs);

            $clientErr = $this->logger->sanitizeError($e->getMessage());
            if (!$canViewSql) {
                $clientErr = preg_replace('/\s*\((?:Connection:\s*[^,)]+,\s*)?SQL:[\s\S]*$/i', '', $clientErr) ?? $clientErr;
                $clientErr = trim((string) preg_replace('/\b(?:SELECT|WITH)\s+[\s\S]*?\b(?:FROM|JOIN|WHERE)\b[\s\S]*$/i', '', $clientErr));
                if ($clientErr === '') {
                    $clientErr = 'Tool execution failed.';
                }
            }

            return [
                'ok' => false,
                'error' => $clientErr,
            ];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @param array<string, mixed> $callOptions
     * @param array<string, callable> $callbacks
     * @return array<string, mixed>
     */
    private function invokeModel(
        array $messages,
        string $model,
        array $callOptions,
        bool $stream,
        array $callbacks,
        bool $canViewThinking,
        callable $isAborted
    ): array {
        if (!$stream) {
            return $this->lm->chat($messages, $model, $callOptions);
        }

        $streamCallbacks = [
            'shouldAbort' => $isAborted,
        ];

        if ($canViewThinking && is_callable($callbacks['onThinkingDelta'] ?? null)) {
            $streamCallbacks['onThinkingDelta'] = $callbacks['onThinkingDelta'];
        }
        if ($canViewThinking && is_callable($callbacks['onThinkingDone'] ?? null)) {
            $streamCallbacks['onThinkingDone'] = $callbacks['onThinkingDone'];
        }
        if (is_callable($callbacks['onAnswerDelta'] ?? null)) {
            $streamCallbacks['onAnswerDelta'] = $callbacks['onAnswerDelta'];
        }

        return $this->lm->streamChat($messages, $model, $callOptions, $streamCallbacks);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<int, array<string, mixed>> $openAiTools
     * @return array<string, mixed>
     */
    private function buildLmOptions(array $options, string $thinkingMode, array $openAiTools): array
    {
        $lmOptions = [
            'thinking_mode' => $thinkingMode,
        ];

        foreach (['temperature', 'max_tokens', 'top_p', 'stop'] as $key) {
            if (array_key_exists($key, $options) && $options[$key] !== null) {
                $lmOptions[$key] = $options[$key];
            }
        }

        if (!empty($openAiTools)) {
            $lmOptions['tools'] = $openAiTools;
            if (array_key_exists('tool_choice', $options) && $options['tool_choice'] !== null) {
                $lmOptions['tool_choice'] = $options['tool_choice'];
            }
            if (array_key_exists('parallel_tool_calls', $options) && $options['parallel_tool_calls'] !== null) {
                $lmOptions['parallel_tool_calls'] = (bool) $options['parallel_tool_calls'];
            }
        }

        return $lmOptions;
    }

    /**
     * @param array<int, mixed> $rawToolCalls
     * @return array<int, array<string, mixed>>
     */
    private function ensureNormalizedToolCalls(array $rawToolCalls): array
    {
        $needsNormalization = false;
        foreach ($rawToolCalls as $tc) {
            if (!is_array($tc) || !array_key_exists('arguments_valid', $tc) || empty($tc['id'])) {
                $needsNormalization = true;
                break;
            }
        }

        return $needsNormalization ? $this->lm->normalizeToolCalls($rawToolCalls) : $rawToolCalls;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function buildArgumentsPreview(array $args, bool $canViewSql): array
    {
        $sanitized = $this->logger->sanitizeArguments($args);
        if (!$canViewSql) {
            foreach (['sql', 'executed_sql', 'sql_summary', 'query'] as $sqlKey) {
                unset($sanitized[$sqlKey]);
            }
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $rawResult
     * @param array<int, array<string, mixed>> $sqlQueries
     * @param array<string, callable> $callbacks
     */
    private function collectSqlMetadata(
        array $rawResult,
        string $toolName,
        int $durationMs,
        array &$sqlQueries,
        bool $canViewSql,
        array $callbacks
    ): void {
        if (!$canViewSql) {
            return;
        }

        $sqlText = trim((string) ($rawResult['sql'] ?? $rawResult['executed_sql'] ?? $rawResult['sql_summary'] ?? ''));
        if ($sqlText === '') {
            return;
        }

        $sqlEntry = [
            'sql' => $sqlText,
            'row_count' => (int) ($rawResult['row_count'] ?? (is_array($rawResult['rows'] ?? null) ? count($rawResult['rows']) : 0)),
            'duration_ms' => (int) ($rawResult['duration_ms'] ?? $durationMs),
            'tables' => is_array($rawResult['tables_referenced'] ?? null) ? array_values($rawResult['tables_referenced']) : [],
            'tool_name' => $toolName,
        ];

        $sqlQueries[] = $sqlEntry;
        $this->emitCallback($callbacks, 'onSql', [array_merge(['query' => $sqlEntry], $sqlEntry)]);
    }

    /**
     * @param array<int|string, mixed> $rawComponents
     * @param array<int, array<string, mixed>> $uiComponents
     * @param array<string, callable> $callbacks
     */
    private function appendValidatedUiComponents(
        array $rawComponents,
        User $user,
        array &$uiComponents,
        array $callbacks
    ): void {
        $validated = $this->uiBlueprintService->parseAndValidate($rawComponents, $user);
        if (empty($validated)) {
            return;
        }

        array_push($uiComponents, ...$validated);
        $this->emitCallback($callbacks, 'onUi', [$validated]);
    }

    /**
     * Build a concise fallback summary sentence when final prose is empty after stripping leaked markup
     * and one or more validated `file_export` blocks are ready for download.
     *
     * @param array<int, array<string, mixed>> $uiComponents
     */
    private function buildFileExportFallbackSummary(array $uiComponents): ?string
    {
        $exportBlock = null;
        foreach ($uiComponents as $comp) {
            if (is_array($comp) && ($comp['type'] ?? null) === 'file_export') {
                $exportBlock = $comp;
                break;
            }
        }

        if ($exportBlock === null) {
            return null;
        }

        $title = trim((string) ($exportBlock['title'] ?? 'Data Export'));
        $rowCount = (int) ($exportBlock['row_count'] ?? 0);
        $formats = is_array($exportBlock['formats'] ?? null) ? $exportBlock['formats'] : [];

        $formatLabels = [];
        if (in_array('xlsx', $formats, true)) {
            $formatLabels[] = 'Excel (.xlsx)';
        }
        if (in_array('csv', $formats, true)) {
            $formatLabels[] = 'CSV (.csv)';
        }
        $formatText = !empty($formatLabels) ? implode(' and ', $formatLabels) : 'Excel/CSV';

        return sprintf(
            'Your export **%s** (%s row%s) is ready to download below in %s format.',
            $title,
            number_format($rowCount),
            $rowCount === 1 ? '' : 's',
            $formatText
        );
    }

    /**
     * Compact and truncate tool result payloads to MAX_TOOL_RESULT_CHARS before feeding back to the LLM.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|string
     */
    private function formatToolResultForLlm(array $payload, bool $canViewSql): array|string
    {
        if (!$canViewSql) {
            unset($payload['sql'], $payload['executed_sql'], $payload['sql_summary']);
        }

        $encoded = $this->encodeJsonSafe($payload);
        if (strlen($encoded) <= self::MAX_TOOL_RESULT_CHARS) {
            return $payload;
        }

        $compacted = $payload;
        $listKeys = ['rows', 'series', 'client_article_summary', 'client_totals', 'movements', 'items', 'tables', 'routes'];
        foreach ($listKeys as $key) {
            if (!isset($compacted[$key]) || !is_array($compacted[$key])) {
                continue;
            }
            while (count($compacted[$key]) > 1 && strlen($this->encodeJsonSafe($compacted)) > self::MAX_TOOL_RESULT_CHARS) {
                $newCount = max(1, (int) floor(count($compacted[$key]) / 2));
                $compacted[$key] = array_slice($compacted[$key], 0, $newCount);
                $compacted['truncated'] = true;
                $compacted['truncated_for_context'] = true;
            }
        }

        $reEncoded = $this->encodeJsonSafe($compacted);
        if (strlen($reEncoded) <= self::MAX_TOOL_RESULT_CHARS) {
            return $compacted;
        }

        return mb_substr($reEncoded, 0, self::MAX_TOOL_RESULT_CHARS - 32, 'UTF-8') . '... [truncated]';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encodeJsonSafe(array $data): string
    {
        return json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        ) ?: '{}';
    }

    /**
     * @param array<string, int> $totalUsage
     * @param array<string, mixed> $usage
     */
    private function accumulateUsage(array &$totalUsage, array $usage): void
    {
        foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $key) {
            if (isset($usage[$key]) && is_numeric($usage[$key])) {
                $totalUsage[$key] += (int) $usage[$key];
            }
        }
    }

    private function isTimeoutException(Throwable $e): bool
    {
        if ($e instanceof RuntimeException && $this->isTimeoutMessage($e->getMessage())) {
            return true;
        }

        return $this->isTimeoutMessage($e->getMessage());
    }

    private function isTimeoutMessage(string $message): bool
    {
        return (bool) preg_match(
            '/(max_statement_time|max_execution_time|statement timeout|query execution was interrupted|timed?\s*out|timeout|SQLSTATE\[70100\]|\b1969\b|\b3024\b)/i',
            $message
        );
    }

    private function elapsedMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }

    /**
     * @param array<string, callable> $callbacks
     * @param array<int, mixed> $args
     */
    private function emitCallback(array $callbacks, string $key, array $args): void
    {
        if (isset($callbacks[$key]) && is_callable($callbacks[$key])) {
            $callbacks[$key](...$args);
        }
    }
}
