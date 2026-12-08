<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaSafetyContact;
use App\Models\FirebaseToken;
use App\Models\User;
use App\Services\Sms\BlessedTexts;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/** Share/SOS scaffolding: contacts, a BlessedTexts fake that records every text, and the two API bases. */
trait SafetyFixtures
{
    protected const PASSENGER_API = '/api/v1/auth/boda';

    protected const RIDER_API = '/api/v1/auth/boda/rider';

    /** @var list<array{phone: string, message: string, level: int}> */
    protected array $texts = [];

    /** @var list<string> phones whose next text fails */
    protected array $failPhones = [];

    /** @var (\Closure(HttpRequest): void)|null */
    protected ?\Closure $onText = null;

    protected function fakeSms(): void
    {
        config(['services.blessedtexts.key' => 'k', 'services.blessedtexts.sender_id' => 'KOMIUT', 'boda.presence_driver' => 'database']);
        BlessedTexts::resetWarning();
        $this->texts = [];
        Http::preventStrayRequests();
        Http::fake([(string) config('services.blessedtexts.url') => function (HttpRequest $r) {
            if ($this->onText !== null) {
                ($this->onText)($r);
            }
            $phone = (string) $r->data()['phone'];
            if (in_array($phone, $this->failPhones, true)) {
                $this->failPhones = array_values(array_diff($this->failPhones, [$phone]));

                return Http::response([['status_code' => '1001']], 200);
            }
            $this->texts[] = ['phone' => $phone, 'message' => (string) $r->data()['message'], 'level' => \Illuminate\Support\Facades\DB::transactionLevel()];

            return Http::response([['status_code' => '1000']], 200);
        }]);
    }

    protected function contact(User $user, string $name, string $msisdn): BodaSafetyContact
    {
        return BodaSafetyContact::create(['user_id' => $user->id, 'name' => $name, 'phone' => '+'.$msisdn]);
    }

    /** @return list<BodaSafetyContact> three contacts, 254711000001.. */
    protected function threeContacts(User $user): array
    {
        return [
            $this->contact($user, 'Mama', '254711000001'),
            $this->contact($user, 'Baba', '254711000002'),
            $this->contact($user, 'Dada', '254711000003'),
        ];
    }

    /** @return list<string> */
    protected function textedPhones(): array
    {
        return array_column($this->texts, 'phone');
    }

    protected function actAsUser(User $user): void
    {
        Sanctum::actingAs($user);
    }

    /** A passenger, a rider and their ride in $status. @return array{0: User, 1: BodaRider, 2: BodaRide} */
    protected function world(string $status = 'accepted'): array
    {
        $passenger = $this->makePassenger();
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider, $passenger, $status);

        return [$passenger, $rider, $ride];
    }

    protected function device(int $userId, ?string $role, string $locale): void
    {
        $d = FirebaseToken::create(['user_id' => $userId, 'firebase_token' => 'tok-'.$userId.'-'.uniqid(), 'locale' => $locale, 'brand' => 'testing']);
        $d->forceFill(['role' => $role])->save();
    }

    protected function shareUrlPattern(): string
    {
        return '#^'.preg_quote(rtrim((string) config('app.url'), '/'), '#').'/t/([A-Za-z0-9_-]{43})$#';
    }

    protected function tokenOf(string $url): string
    {
        $this->assertMatchesRegularExpression($this->shareUrlPattern(), $url);

        return substr($url, -43);
    }
}
