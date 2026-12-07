<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\PaybillPull;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Support: a pull_gap window was checked against the statement and its missing
 * payments booked. Clears only the window checked: a gap that widened since
 * stays open from --checked-to, still alerted daily.
 */
class CloseBodaPullGap extends Command
{
    protected $signature = 'boda:close-pull-gap {brand} {short_code}
        {--checked-to= : end of the window checked on the statement (the alert\'s, ISO 8601)}
        {--checked-from= : start of the window checked (the alert\'s); default the gap\'s start}';

    protected $description = 'Close (or narrow) a boda Pull gap once its window was checked on the statement (BR: boda:book-paybill, KP: boda:settle-payment)';

    public function handle(PaybillPull $pull): int
    {
        $to = $this->time('checked-to');
        $from = $this->option('checked-from') !== null ? $this->time('checked-from') : null;
        if ($to === null || ($this->option('checked-from') !== null && $from === null) || $to->gt(now())) {
            $this->error('--checked-to (and --checked-from, if given): the window you checked, copied from the alert (ISO 8601 with its offset, e.g. 2026-12-06T07:15:00+00:00), never in the future.');

            return self::INVALID;
        }
        [$outcome, $openFrom, $openTo] = $pull->closeGap((string) $this->argument('brand'), (string) $this->argument('short_code'), $to, $from);
        if ($outcome === 'closed') {
            $this->info('closed');

            return self::SUCCESS;
        }
        if ($outcome === 'none') {
            $this->error('No open gap for that brand and shortcode.');

            return self::FAILURE;
        }
        $window = $openFrom?->toIso8601String().' to '.$openTo?->toIso8601String();
        $this->error($outcome === 'narrowed'
            ? "narrowed: the gap grew after that check. Still open, {$window}: check that window too, then close it."
            : "not closed: the gap is {$window}, which that check does not cover. Check it all, then close it with that window.");

        return self::FAILURE;
    }

    private function time(string $option): ?Carbon
    {
        // The alert's form only, offset included: a bare time could be read in the wrong zone, and "now" parses too.
        $raw = trim((string) $this->option($option));
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:?\d{2})$/', $raw) !== 1) {
            return null;
        }
        try {
            return Carbon::parse($raw, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }
}
