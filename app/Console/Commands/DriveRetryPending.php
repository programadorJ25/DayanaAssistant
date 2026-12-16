<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\DriveStorageService;
use Illuminate\Console\Command;

class DriveRetryPending extends Command
{
    protected $signature = 'drive:retry-pending';

    protected $description = 'Reintenta subidas a Drive que quedaron pendientes o fallidas (conservan su temporal).';

    public function handle(DriveStorageService $storage): int
    {
        $total = 0;

        $userIds = \App\Models\DriveFile::whereIn('status', ['pending', 'failed', 'uploading'])
            ->whereNotNull('temp_path')
            ->distinct()
            ->pluck('user_id');

        foreach (User::whereIn('id', $userIds)->get() as $user) {
            $total += $storage->retryPending($user);
        }

        $this->info("Subidas completadas: {$total}");

        return self::SUCCESS;
    }
}
