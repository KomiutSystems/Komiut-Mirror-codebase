<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ProposesBodaTariff;
use App\Services\Boda\Tariffs;
use Illuminate\Console\Command;

/** Read-only: an owner must review the scoped row before applying any tariff. */
class ProposeBodaOfferWindow extends Command
{
    use ProposesBodaTariff;

    protected $signature = 'boda:propose-offer-window {--brand= : Required configured brand} {--class=boda : Vehicle class}';

    protected $description = 'Print an owner-review proposal for a 30-second offer window; write nothing';

    public function handle(Tariffs $tariffs): int
    {
        return $this->propose($tariffs, ['offer_seconds' => 30], 'Review this brand/class snapshot, re-read it immediately before applying through the tariff editor/service with audit attribution. Existing overrides take precedence over config. Existing offers keep their stored expires_at.');
    }
}
