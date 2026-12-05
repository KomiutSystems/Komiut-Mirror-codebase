<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Notifications\PushDeliveryReceipts;
use Illuminate\Console\Command;

class PrunePushDeliveryReceipts extends Command
{
    protected $signature = 'notifications:prune-push-receipts';

    protected $description = 'Remove expired push acceptance receipts in bounded batches';

    public function handle(PushDeliveryReceipts $receipts): int
    {
        $this->info('Removed '.$receipts->prune().' expired push delivery receipts.');

        return self::SUCCESS;
    }
}
