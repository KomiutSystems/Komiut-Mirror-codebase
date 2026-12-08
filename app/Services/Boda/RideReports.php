<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideReport;
use App\Models\User;
use App\Services\Platform\PlatformEvent;
use App\Services\Platform\PlatformNotifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** A passenger reporting a problem on an ended ride: one unresolved report per reason, a repeat returns it. */
final class RideReports
{
    public const WINDOW_DAYS = 7;

    public function report(BodaRide $ride, User $user, string $reason, ?string $note): DispatchResult
    {
        if ($ride->status->isOpen()) {
            return DispatchResult::refused(409, 'You can report a ride once it has ended.', 'ride_not_ended', ['status' => $ride->status->value]);
        }
        if ($ride->status === RideStatus::NoRider) {
            return DispatchResult::refused(409, 'This ride never had a rider.', 'not_reportable', ['status' => $ride->status->value]);
        }
        $ended = $ride->completed_at ?? $ride->cancelled_at ?? $ride->updated_at;
        if ($ended !== null && $ended->lt(now()->subDays(self::WINDOW_DAYS))) {
            return DispatchResult::refused(409, 'Reports can be made up to 7 days after a ride.', 'report_window_closed');
        }

        if (($open = $this->open($ride, $reason)) !== null) {
            return DispatchResult::ok(['report' => $open->view()]);
        }

        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 200) : null;
        try {
            $report = DB::transaction(fn (): BodaRideReport => BodaRideReport::create([
                'brand' => $ride->brand,
                'ride_id' => $ride->id,
                'reporter_id' => $user->id,
                'side' => BodaRideReport::PASSENGER,
                'reason' => $reason,
                'note' => $note,
                'status' => BodaRideReport::OPEN,
            ]));
        } catch (UniqueConstraintViolationException) {
            // A concurrent first report won. Never reported: the message carries the bindings.
            $open = $this->open($ride, $reason);
            if ($open === null) {
                throw new \RuntimeException('boda report unique race without an open report');
            }

            return DispatchResult::ok(['report' => $open->view()]);
        }

        if ($reason === 'unsafe') {
            $this->alertOperations($report, $ride);
        }

        return DispatchResult::ok(['report' => $report->view()], 201);
    }

    private function open(BodaRide $ride, string $reason): ?BodaRideReport
    {
        return BodaRideReport::where('ride_id', $ride->id)->where('side', BodaRideReport::PASSENGER)
            ->where('reason', $reason)->where('status', '<>', BodaRideReport::RESOLVED)->orderBy('id')->first();
    }

    /** After commit. No note in it: free text can hold PII. */
    private function alertOperations(BodaRideReport $report, BodaRide $ride): void
    {
        try {
            app(PlatformNotifier::class)->dispatch(new PlatformEvent(
                event: 'boda.report.unsafe',
                severity: 'high',
                class: 'review',
                title: 'Boda ride reported unsafe',
                summary: "Ride #{$ride->id}: a passenger reported the ride as unsafe.",
                brand: $ride->brand,
                subject: ['type' => 'boda_ride', 'id' => (string) $ride->id],
                data: ['ride_id' => (int) $ride->id, 'report_id' => (int) $report->id, 'rider_id' => $ride->rider_id],
                dedupeKey: 'boda.report:'.$report->id,
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
