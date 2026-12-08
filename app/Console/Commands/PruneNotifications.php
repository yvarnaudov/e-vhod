<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

class PruneNotifications extends Command
{
    protected $signature = 'notifications:prune {--read-days=60 : Delete read entries older than this} {--days=180 : Delete any entry older than this}';

    protected $description = 'Remove old in-app notifications (read ones first)';

    public function handle(): int
    {
        $read = DatabaseNotification::whereNotNull('read_at')->where('created_at', '<', now()->subDays((int) $this->option('read-days')))->delete();
        $old = DatabaseNotification::where('created_at', '<', now()->subDays((int) $this->option('days')))->delete();

        $this->info('Notifications removed: '.($read + $old).'.');

        return self::SUCCESS;
    }
}
