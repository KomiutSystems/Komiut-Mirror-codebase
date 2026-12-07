<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\CommissionPayments;
use Illuminate\Console\Command;

/** Support: stop re-alerting a kept payment that is not a rider fee (statement checked). It stays kept and matchable. */
class DismissBodaPaybill extends Command
{
    protected $signature = 'boda:dismiss-paybill {trans_id : the M-Pesa code}';

    protected $description = 'Mark a kept boda Paybill payment as not a fee payment, so it is no longer re-alerted';

    public function handle(CommissionPayments $payments): int
    {
        if (! $payments->dismissPaybill((string) $this->argument('trans_id'))) {
            $this->error('Not a kept, unmatched payment.');

            return self::FAILURE;
        }
        $this->info('dismissed');

        return self::SUCCESS;
    }
}
