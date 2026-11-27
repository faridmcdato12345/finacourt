<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

class GenerateVapidKeys extends Command
{
    protected $signature = 'notifications:generate-vapid';

    protected $description = 'Generate VAPID keys for a FinACourt environment without writing secrets to disk';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();
        $this->warn('Save these separately in the target environment. Do not commit them or rotate existing production keys without re-subscribing devices.');
        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);

        return self::SUCCESS;
    }
}
