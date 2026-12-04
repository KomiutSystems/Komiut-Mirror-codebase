<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Grandfather a fixed approval cohort; reruns never acknowledge newer riders. */
final class BackfillRiderIntro extends Command
{
    protected $signature = 'boda:backfill-intro
        {--brand= : Required configured brand}
        {--approved-before= : Required fixed ISO8601 cutoff with timezone; reuse it on retries}
        {--chunk=500 : Rows per batch (1-1000)}
        {--write : Apply the backfill (default: report only)}';

    protected $description = 'Backfill intro acknowledgement from historical approved_at without replacing explicit acknowledgements';

    public function handle(): int
    {
        $brand = (string) $this->option('brand');
        if ($brand === '' || ! array_key_exists($brand, (array) config('brands', []))) {
            $this->error('Supply a configured --brand.');

            return self::FAILURE;
        }
        $raw = (string) $this->option('approved-before');
        $normalized = str_ends_with($raw, 'Z') ? substr($raw, 0, -1).'+00:00' : $raw;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $normalized);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d\TH:i:sP') !== $normalized) {
            $this->error('Supply --approved-before as a fixed ISO8601 timestamp with timezone.');

            return self::FAILURE;
        }
        $cutoff = CarbonImmutable::instance($date)->utc();
        if ($cutoff->isFuture()) {
            $this->error('The approval cutoff cannot be in the future.');

            return self::FAILURE;
        }
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($chunk === false) {
            $this->error('--chunk must be between 1 and 1000.');

            return self::FAILURE;
        }

        $eligible = 0;
        $written = 0;
        $query = fn (): Builder => DB::table('boda_riders')->where('brand', $brand)
            ->whereNull('intro_seen_at')->whereNotNull('approved_at')->where('approved_at', '<=', $cutoff);
        $query()->select('id')->chunkById($chunk, function ($rows) use ($query, &$eligible, &$written): void {
            $eligible += $rows->count();
            if ($this->option('write')) {
                // Recheck the cohort and null guard after reading each batch: an acknowledgement may race it.
                $written += $query()->whereIn('id', $rows->pluck('id'))->update(['intro_seen_at' => DB::raw('approved_at')]);
            }
        });
        $this->line(sprintf('Brand: %s; approval cutoff: %s; eligible: %d; written: %d.', $brand, $cutoff->toIso8601String(), $eligible, $written));
        $this->info($this->option('write') ? 'Backfill complete. Reuse the same cutoff on retries.' : 'DRY RUN: nothing written. Use --write with this same cutoff to apply.');

        return self::SUCCESS;
    }
}
