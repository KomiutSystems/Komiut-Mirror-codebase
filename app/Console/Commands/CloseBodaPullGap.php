<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\PaybillPull;
use Illuminate\Console\Command;

/** Support: a pull_gap window was checked against the statement and its missing payments booked. Stops its daily alert. */
class CloseBodaPullGap extends Command
{
    protected $signature = 'boda:close-pull-gap {brand} {short_code}';

    protected $description = 'Close a boda Pull gap once its window was checked on the statement (boda:book-paybill for what was missing)';

    public function handle(PaybillPull $pull): int
    {
        if (! $pull->closeGap((string) $this->argument('brand'), (string) $this->argument('short_code'))) {
            $this->error('No open gap for that brand and shortcode.');

            return self::FAILURE;
        }
        $this->info('closed');

        return self::SUCCESS;
    }
}
