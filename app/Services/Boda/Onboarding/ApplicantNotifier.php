<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Brands\BrandRegistry;
use App\Enums\NotificationType;
use App\Models\Boda\BodaApplication;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\SmsSender;
use Throwable;

/**
 * "Your application changed": an SMS to the application phone (no personal data)
 * and, once a user is linked, an in-app notification. Never throws. Call after commit.
 */
class ApplicantNotifier
{
    /** event => in-app title. Distinct titles: NotificationService dedupes on (reference, title). */
    private const TITLES = [
        'approved' => 'Rider application approved',
        'rejected' => 'Rider application not approved',
        'needs_fix' => 'Rider application needs changes',
        'documents_verified' => 'Rider documents verified',
    ];

    public function __construct(
        private readonly SmsSender $sms,
        private readonly NotificationService $notifications,
        private readonly BrandRegistry $brands,
    ) {}

    /** @param  list<string>  $documents  for documents_verified: which ones (each set gets its own title) */
    public function updated(BodaApplication $application, string $event, array $documents = []): void
    {
        $message = 'Your '.$this->brandName($application->brand).' rider application has been updated. Open the app to see it.';

        try {
            $this->sms->send((string) $application->phone, $message);
        } catch (Throwable $e) {
            report($e);
        }

        if ($application->user_id === null) {
            return;
        }

        try {
            $user = User::withoutGlobalScopes()->find($application->user_id);
            if ($user !== null) {
                $this->notifications->dispatch(
                    $user,
                    NotificationType::BodaApplicationUpdated,
                    $this->title($event, $documents),
                    'Open the app to see your rider application.',
                    (string) $application->id,
                );
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param  list<string>  $documents */
    private function title(string $event, array $documents): string
    {
        if ($event === 'documents_verified' && $documents !== []) {
            return 'Rider '.implode(' and ', $documents).' verified';
        }

        return self::TITLES[$event] ?? 'Rider application updated';
    }

    private function brandName(?string $brand): string
    {
        $name = $brand !== null && $brand !== '' ? $this->brands->get($brand)?->name : null;

        return $name ?? (string) config('app.name');
    }
}
