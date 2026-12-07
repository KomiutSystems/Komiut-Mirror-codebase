<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Boda\BodaRider;
use App\Services\Boda\CommissionPayments;
use Illuminate\Console\Command;

/** Support: credit an unmatched Paybill payment (wrong account typed) to the rider who made it. */
class MatchBodaPaybill extends Command
{
    protected $signature = 'boda:match-paybill {trans_id : the M-Pesa code} {rider : boda rider id}';

    protected $description = 'Attach an unmatched boda fee Paybill payment to a rider and settle it';

    public function handle(CommissionPayments $payments): int
    {
        $rider = BodaRider::find((int) $this->argument('rider'));
        if ($rider === null) {
            $this->error('No such rider.');

            return self::FAILURE;
        }
        $result = $payments->matchPaybill((string) $this->argument('trans_id'), $rider);
        if (is_string($result)) {
            $this->error($result);

            return self::FAILURE;
        }
        $this->info("payment {$result->id}: {$result->status}");

        return self::SUCCESS;
    }
}
