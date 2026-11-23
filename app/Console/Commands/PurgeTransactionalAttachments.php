<?php

namespace App\Console\Commands;

use App\Models\EmailTransactionalMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PurgeTransactionalAttachments extends Command
{
    protected $signature = 'email:purge-transactional-attachments';

    protected $description = 'Delete leftover attachment files of API emails that are no longer waiting to be sent';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $removed = 0;
        foreach ($disk->directories('transactional') as $directory) {
            $id = basename($directory);
            $waiting = EmailTransactionalMessage::where('public_id', $id)->where('status', EmailTransactionalMessage::STATUS_QUEUED)->exists();
            $old = now()->subDay()->getTimestamp() > $disk->lastModified($directory);
            if (! $waiting && $old) {
                $disk->deleteDirectory($directory);
                $removed++;
            }
        }
        if ($removed) {
            $this->info("Removed {$removed} leftover attachment folder(s).");
        }

        return self::SUCCESS;
    }
}
