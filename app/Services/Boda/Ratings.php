<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRating;
use App\Models\Boda\BodaRide;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** One rating per side per completed ride; a passenger's stars feed the rider's average. */
final class Ratings
{
    /** @param  string  $rater  BodaRating::PASSENGER | BodaRating::RIDER */
    public function rate(BodaRide $ride, string $rater, int $stars, ?string $comment = null): DispatchResult
    {
        if (! in_array($rater, [BodaRating::PASSENGER, BodaRating::RIDER], true)) {
            return DispatchResult::refused(422, 'Unknown rater.', 'invalid_rater');
        }
        if ($stars < 1 || $stars > 5) {
            return DispatchResult::refused(422, 'Stars must be between 1 and 5.', 'invalid_stars');
        }
        if ($ride->status !== RideStatus::Completed) {
            return DispatchResult::refused(409, 'You can rate a ride once it is completed.', 'ride_not_completed');
        }

        try {
            // Own transaction (a savepoint when nested): a duplicate aborts only this.
            $rating = DB::transaction(function () use ($ride, $rater, $stars, $comment): BodaRating {
                $rating = BodaRating::create([
                    'brand' => $ride->brand,
                    'ride_id' => $ride->id,
                    'rater' => $rater,
                    'stars' => $stars,
                    'comment' => $comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 500) : null,
                ]);

                if ($rater === BodaRating::PASSENGER && $ride->rider_id !== null) {
                    DB::table('boda_riders')->where('id', $ride->rider_id)->update([
                        'rating_sum' => DB::raw('rating_sum + '.$stars),
                        'rating_count' => DB::raw('rating_count + 1'),
                        'updated_at' => now(),
                    ]);
                }

                return $rating;
            });
        } catch (UniqueConstraintViolationException) {
            return DispatchResult::refused(409, 'You have already rated this ride.', 'already_rated');
        }

        return DispatchResult::ok(['rating' => [
            'ride_id' => (int) $ride->id,
            'rater' => $rating->rater,
            'stars' => (int) $rating->stars,
            'comment' => $rating->comment,
            'created_at' => $rating->created_at?->toIso8601String(),
        ]], 201, $ride);
    }
}
