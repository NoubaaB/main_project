<?php

namespace App\Console\Commands;

use App\Models\AiExport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneExpiredAiExportsCommand extends Command
{
    protected $signature = 'ai:prune-expired-exports';

    protected $description = 'Purge expired AI tabular export files on local disk and delete their database records.';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $deletedRecords = 0;
        $deletedFiles = 0;

        AiExport::query()
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(200, function ($exports) use ($disk, &$deletedRecords, &$deletedFiles): void {
                foreach ($exports as $export) {
                    foreach ([$export->csv_path, $export->xlsx_path] as $path) {
                        if (!is_string($path) || trim($path) === '') {
                            continue;
                        }
                        $normalized = ltrim(str_replace('\\', '/', trim($path)), '/');
                        if (!str_starts_with($normalized, 'ai_exports/') || str_contains($normalized, '..')) {
                            continue;
                        }
                        if ($disk->exists($normalized) && $disk->delete($normalized)) {
                            $deletedFiles++;
                        }
                    }

                    $export->delete();
                    $deletedRecords++;
                }
            });

        $this->info("Pruned {$deletedRecords} expired AI export record(s) and {$deletedFiles} file(s).");

        return self::SUCCESS;
    }
}
