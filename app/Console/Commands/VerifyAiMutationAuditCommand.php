<?php

namespace App\Console\Commands;

use App\Services\Ai\Mutations\AiMutationAuditService;
use Illuminate\Console\Command;

class VerifyAiMutationAuditCommand extends Command
{
    protected $signature = 'ai:verify-mutation-audit
        {--limit= : Verify only the last N rows instead of full table}
        {--chunk=500 : Chunk size for full-table streaming}
        {--export-anchor= : Write signed JSON chain-head checkpoint file to PATH}
        {--verify-anchor= : Verify live chain against saved checkpoint JSON file}
        {--json : Output machine-readable JSON}';

    protected $description = 'Verify the tamper-evident AI mutation audit log hash chain and optional signed anchor checkpoint (read-only).';

    public function handle(AiMutationAuditService $auditService): int
    {
        $asJson = (bool) $this->option('json');
        $limitOpt = $this->option('limit');
        $chunkOpt = (int) ($this->option('chunk') ?? 500);
        $verifyAnchorOpt = $this->option('verify-anchor');
        $exportAnchorOpt = $this->option('export-anchor');

        $verifyAnchorPath = is_string($verifyAnchorOpt) && trim($verifyAnchorOpt) !== ''
            ? trim($verifyAnchorOpt)
            : null;
        $exportAnchorPath = is_string($exportAnchorOpt) && trim($exportAnchorOpt) !== ''
            ? trim($exportAnchorOpt)
            : null;

        $anchorData = null;
        if ($verifyAnchorPath !== null) {
            if (!is_file($verifyAnchorPath) || !is_readable($verifyAnchorPath)) {
                return $this->failWithMessage(
                    "Anchor checkpoint file not found or unreadable: {$verifyAnchorPath}",
                    $asJson
                );
            }

            $raw = file_get_contents($verifyAnchorPath);
            if ($raw === false) {
                return $this->failWithMessage(
                    "Unable to read anchor checkpoint file: {$verifyAnchorPath}",
                    $asJson
                );
            }

            $decoded = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                return $this->failWithMessage(
                    "Invalid JSON in anchor checkpoint file: {$verifyAnchorPath}",
                    $asJson
                );
            }

            $anchorData = $decoded;
        }

        $hasLimit = $limitOpt !== null && trim((string) $limitOpt) !== '';

        if ($hasLimit && $anchorData === null) {
            $result = $auditService->verifyHashChain((int) $limitOpt);
        } else {
            $result = $auditService->verifyFullHashChain($chunkOpt, $anchorData);
        }

        $ok = ($result['ok'] ?? false) === true;

        if ($ok && $exportAnchorPath !== null) {
            $dir = dirname($exportAnchorPath);
            if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
                if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                    return $this->failWithMessage(
                        "Unable to create directory for anchor checkpoint: {$dir}",
                        $asJson
                    );
                }
            }

            $checkpoint = $auditService->createChainHeadCheckpoint();
            $encoded = json_encode($checkpoint, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false || file_put_contents($exportAnchorPath, $encoded . PHP_EOL) === false) {
                return $this->failWithMessage(
                    "Unable to write anchor checkpoint file: {$exportAnchorPath}",
                    $asJson
                );
            }

            $result['anchor_exported'] = $exportAnchorPath;
        }

        if ($asJson) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->renderHumanSummary($result);
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function failWithMessage(string $message, bool $asJson): int
    {
        if ($asJson) {
            $this->line(json_encode([
                'ok' => false,
                'error' => $message,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function renderHumanSummary(array $result): void
    {
        $ok = ($result['ok'] ?? false) === true;
        $mode = (string) ($result['mode'] ?? 'tail');
        $checked = (int) ($result['checked'] ?? 0);
        $headHash = $result['head_hash'] ?? 'null';

        if ($ok) {
            $this->info("Audit hash chain OK ({$mode} mode, checked {$checked} row(s), head_hash={$headHash}).");
        } else {
            $this->error("Audit hash chain FAILED ({$mode} mode, checked {$checked} row(s)).");
        }

        if (array_key_exists('anchor_verified', $result) && $result['anchor_verified'] !== null) {
            $anchorStatus = $result['anchor_verified'] ? 'VERIFIED' : 'FAILED';
            $this->line("Anchor verification: {$anchorStatus}");
        }

        if (isset($result['anchor_exported'])) {
            $this->info("Anchor checkpoint exported to: {$result['anchor_exported']}");
        }

        $errors = (array) ($result['errors'] ?? []);
        if ($errors !== []) {
            $this->table(
                ['ID', 'Audit Ref', 'Issue'],
                array_map(static fn (array $err): array => [
                    (string) ($err['id'] ?? '-'),
                    (string) ($err['audit_ref'] ?? '-'),
                    (string) ($err['issue'] ?? 'unknown'),
                ], $errors)
            );
        }
    }
}
