<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneExpiredAiMutationExportsCommand extends Command
{
    protected $signature = 'ai:prune-mutation-exports';

    protected $description = 'Purge expired AI mutation failed-row export files past configured retention hours.';

    public function handle(): int
    {
        $config = (array) config('ai_mutations.failed_row_export', []);
        $diskName = (string) ($config['disk'] ?? 'local');
        $directory = trim((string) ($config['directory'] ?? 'private/ai_mutation_exports'), '/');
        $retentionHours = max(0, (int) ($config['retention_hours'] ?? 24));

        $disk = Storage::disk($diskName);

        if ($directory === '' || (!$disk->directoryExists($directory) && !$disk->exists($directory))) {
            $this->info('Pruned 0 expired AI mutation export(s).');

            return self::SUCCESS;
        }

        $cutoffTimestamp = now()->subHours($retentionHours)->getTimestamp();
        $deletedCount = 0;

        foreach ($disk->allFiles($directory) as $filePath) {
            if (basename($filePath) === '.gitignore') {
                continue;
            }

            if ($disk->lastModified($filePath) <= $cutoffTimestamp && $disk->delete($filePath)) {
                $deletedCount++;
            }
        }

        $this->info("Pruned {$deletedCount} expired AI mutation export(s).");

        return self::SUCCESS;
    }
}
