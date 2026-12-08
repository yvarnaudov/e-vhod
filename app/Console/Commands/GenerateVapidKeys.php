<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

class GenerateVapidKeys extends Command
{
    protected $signature = 'webpush:vapid';

    protected $description = 'Generate a VAPID key pair for push notifications (put it in .env once and keep it)';

    public function handle(): int
    {
        if (config('webpush.vapid.public_key')) {
            $this->warn('VAPID keys are already configured. Replacing them disconnects every subscribed device.');
        }

        if (! extension_loaded('gmp') && ! extension_loaded('bcmath')) {
            $this->warn('Neither the gmp nor the bcmath PHP extension is loaded: sending push messages will not work until one of them is (Sail has bcmath).');
        }

        $keys = VAPID::createVapidKeys();

        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);

        return self::SUCCESS;
    }
}
