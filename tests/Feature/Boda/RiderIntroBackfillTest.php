<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class RiderIntroBackfillTest extends QueueTestCase
{
    use BodaFixtures;

    #[Test]
    public function fixed_historical_cohort_is_reported_then_backfilled_in_bounded_repeatable_batches(): void
    {
        Http::preventStrayRequests();
        $cutoff = now()->subDay();
        $eligible = [];
        foreach (['approved', 'suspended', 'approved', 'suspended', 'approved'] as $index => $status) {
            $eligible[] = $this->makeRider(status: $status, attrs: ['approved_at' => $cutoff->copy()->subSeconds($index)]);
        }
        $explicit = $this->makeRider(attrs: ['approved_at' => $cutoff]);
        $explicit->forceFill(['intro_seen_at' => $cutoff->copy()->addHour()])->save();
        $unknown = $this->makeRider(attrs: ['approved_at' => null]);
        $new = $this->makeRider();
        $otherBrand = $this->makeRider(attrs: ['brand' => 'other', 'approved_at' => $cutoff]);
        $pending = $this->makeRider(status: 'pending');
        $rejected = $this->makeRider(status: 'rejected');
        $timestamps = array_map(fn ($rider) => $rider->updated_at->toIso8601String(), $eligible);
        $options = ['--brand' => 'testing', '--approved-before' => $cutoff->copy()->setTimezone('Africa/Nairobi')->toIso8601String(), '--chunk' => '2'];

        $this->assertSame(0, Artisan::call('boda:backfill-intro', $options));
        $dryOutput = Artisan::output();
        $this->assertStringContainsString('eligible: 5; written: 0', $dryOutput);
        $this->assertStringContainsString('DRY RUN', $dryOutput);
        foreach ($eligible as $rider) {
            $this->assertNull($rider->refresh()->intro_seen_at);
        }

        $this->travel(1)->hours();
        $this->assertSame(0, Artisan::call('boda:backfill-intro', $options + ['--write' => true]));
        $this->assertStringContainsString('eligible: 5; written: 5', Artisan::output());
        foreach ($eligible as $index => $rider) {
            $rider->refresh();
            $this->assertTrue($rider->intro_seen_at->equalTo($rider->approved_at));
            $this->assertSame($timestamps[$index], $rider->updated_at->toIso8601String());
        }
        $this->assertTrue($explicit->refresh()->intro_seen_at->equalTo($cutoff->copy()->addHour()));
        foreach ([$unknown, $new, $otherBrand, $pending, $rejected] as $rider) {
            $this->assertNull($rider->refresh()->intro_seen_at);
        }
        $later = $this->makeRider();
        $this->assertSame(0, Artisan::call('boda:backfill-intro', $options + ['--write' => true]));
        $this->assertStringContainsString('eligible: 0; written: 0', Artisan::output());
        $this->assertNull($later->refresh()->intro_seen_at);
        Http::assertNothingSent();
    }

    #[Test]
    #[DataProvider('invalidOptions')]
    public function invalid_or_unbounded_operator_input_cannot_write(array $options): void
    {
        $rider = $this->makeRider(attrs: ['approved_at' => now()->subWeek()]);
        $defaults = ['--brand' => 'testing', '--approved-before' => now()->subDay()->toIso8601String(), '--write' => true];
        $this->assertSame(1, Artisan::call('boda:backfill-intro', array_replace($defaults, $options)));
        $this->assertNull($rider->refresh()->intro_seen_at);
    }

    public static function invalidOptions(): array
    {
        return [
            'missing brand' => [['--brand' => '']],
            'unknown brand' => [['--brand' => 'not-configured']],
            'missing cutoff' => [['--approved-before' => '']],
            'relative cutoff' => [['--approved-before' => 'yesterday']],
            'no timezone' => [['--approved-before' => '2020-01-01T00:00:00']],
            'impossible date' => [['--approved-before' => '2020-02-30T00:00:00Z']],
            'future cutoff' => [['--approved-before' => '2999-01-01T00:00:00Z']],
            'zero chunk' => [['--chunk' => '0']],
            'negative chunk' => [['--chunk' => '-1']],
            'large chunk' => [['--chunk' => '1001']],
            'fraction chunk' => [['--chunk' => '1.5']],
        ];
    }
}
