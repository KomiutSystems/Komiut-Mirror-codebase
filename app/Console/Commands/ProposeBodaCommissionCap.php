<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ProposesBodaTariff;
use App\Services\Boda\Tariffs;
use Illuminate\Console\Command;

/** Read-only: the 9% / KES 200-a-day commission, for owner review before cutover. */
class ProposeBodaCommissionCap extends Command
{
    use ProposesBodaTariff;

    protected $signature = 'boda:propose-commission-cap {--brand= : Required configured brand} {--class=boda : Vehicle class}';

    protected $description = 'Print an owner-review proposal for 9% commission capped at KES 200 a Nairobi day, whole shillings; write nothing';

    public function handle(Tariffs $tariffs): int
    {
        return $this->propose($tariffs, ['commission_percent' => 9.0, 'commission_daily_cap' => 200.0], 'Run boda:reconcile-days --backfill until it reports no problems, apply this through the tariff editor with audit attribution, then set BODA_COMMISSION_CAP_ENABLED=true once commission payments are live: the app shows its fee and pay screens from that switch. Rides requested before the switch keep the uncapped legacy charge.');
    }
}
