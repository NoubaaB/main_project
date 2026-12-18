<?php

namespace App\Console\Commands;

use App\Models\AiAttachment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneExpiredAiAttachmentsCommand extends Command
{
    protected $signature = 'ai:prune-attachments';

    protected $description = 'Purge expired draft/incognito and stale soft-deleted AI attachments from storage and database.';

    public function handle(): int
    {
        $deletedCount = 0;

        AiAttachment::withTrashed()
            ->where(function ($query): void {
                $query->where(function ($q): void {
                    $q->whereNotNull('expires_at')->where('expires_at', '<=', now());
                })->orWhere(function ($q): void {
                    $q->whereNotNull('deleted_at')->where('deleted_at', '<=', now()->subDay());
                });
            })
            ->orderBy('id')
            ->chunkById(100, function ($attachments) use (&$deletedCount): void {
                foreach ($attachments as $att) {
                    $disk = $att->storage_disk ?: 'local';
                    if ($att->storage_path && Storage::disk($disk)->exists($att->storage_path)) {
                        Storage::disk($disk)->delete($att->storage_path);
                    }
                    $att->forceDelete();
                    $deletedCount++;
                }
            });

        $this->info("Pruned {$deletedCount} expired/stale AI attachment(s).");

        return self::SUCCESS;
    }
}
