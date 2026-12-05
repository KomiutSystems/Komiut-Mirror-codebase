<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ProposesBodaTariff;
use App\Services\Boda\Tariffs;
use Illuminate\Console\Command;

/** Read-only: the 9% / KES 150-a-day commission, for owner review before cutover. */
class ProposeBodaCommissionCap extends Command
{
    use ProposesBodaTariff;

    protected $signature = 'boda:propose-commission-cap {--brand= : Required configured brand} {--class=boda : Vehicle class}';

    protected $description = 'Print an owner-review proposal for 9% commission capped at KES 150 a Nairobi day; write nothing';

    public function handle(Tariffs $tariffs): int
    {
        return $this->propose($tariffs, ['commission_percent' => 9.0, 'commission_daily_cap' => 150.0], 'Run boda:reconcile-days --backfill until it reports no problems, apply this through the tariff editor with audit attribution, then set BODA_COMMISSION_CAP_ENABLED=true. Rides requested before the switch keep the uncapped legacy charge.');
    }
}
