<?php

namespace App\Console\Commands;

use DirectoryIterator;
use Illuminate\Console\Command;

class PruneAiVoiceTempCommand extends Command
{
    protected $signature = 'ai:prune-voice-temp {--minutes=15 : Delete orphaned voice temp files older than this many minutes}';

    protected $description = 'Purge orphaned temporary voice transcription files older than 15 minutes.';

    public function handle(): int
    {
        $tempDir = (string) config('ai_voice.temp_dir', storage_path('app/private/ai_voice_tmp'));
        if ($tempDir === '' || !is_dir($tempDir)) {
            $this->info('Pruned 0 orphaned AI voice temporary file(s).');

            return self::SUCCESS;
        }

        $minutes = max(1, (int) $this->option('minutes'));
        $cutoff = time() - ($minutes * 60);
        $deletedCount = 0;

        foreach (new DirectoryIterator($tempDir) as $entry) {
            if ($entry->isDot() || !$entry->isFile()) {
                continue;
            }

            if (str_starts_with($entry->getFilename(), '.')) {
                continue;
            }

            if ($entry->getMTime() <= $cutoff) {
                if (@unlink($entry->getPathname())) {
                    $deletedCount++;
                }
            }
        }

        $this->info("Pruned {$deletedCount} orphaned AI voice temporary file(s).");

        return self::SUCCESS;
    }
}
