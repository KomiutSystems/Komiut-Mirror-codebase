<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaApplicationItem;
use App\Services\Boda\Onboarding\ApplicantTokens;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Boda\Onboarding\ApplicationView;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

final class DeclarationsTest extends QueueTestCase
{
    use BodaFixtures;

    private const BASE = '/api/v1/auth/boda/application';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('boda_kyc');
        Http::preventStrayRequests();
        config(['boda.onboarding.declarations.brands' => []]);
    }

    #[Test]
    public function historical_unknown_and_unconfigured_legacy_submission_remain_compatible(): void
    {
        [$application, $token] = $this->applicant(complete: true);
        $this->as($token)->getJson(self::BASE)->assertOk()
            ->assertJsonPath('application.terms_accepted', false)->assertJsonPath('application.safety_gear', false)
            ->assertJsonPath('application.terms_version', null)->assertJsonPath('application.terms_url', null)
            ->assertJsonPath('application.accepted_terms_version', null);

        $this->submit($token)->assertOk()->assertJsonPath('application.status', 'under_review');
        $this->assertUnknown($application);
    }

    #[Test]
    public function required_declarations_are_saved_separately_and_omitted_values_keep_an_earlier_yes(): void
    {
        $this->policy(required: true);
        [$application, $token] = $this->applicant(complete: true);
        $this->submit($token)->assertStatus(422)->assertJsonPath('reason', 'declarations_required')
            ->assertJsonPath('missing', ['terms_accepted', 'safety_gear']);
        $this->submit($token, ['terms_accepted' => true])->assertStatus(422)
            ->assertJsonPath('missing', ['safety_gear']);
        $first = $application->fresh()->terms_accepted_at->toIso8601String();
        $this->assertSame(now()->toIso8601String(), $first);
        $this->assertSame('v1', $application->fresh()->terms_version);

        $this->travel(60)->seconds();
        $this->submit($token, ['safety_gear' => true])->assertOk()
            ->assertJsonPath('application.terms_accepted', true)->assertJsonPath('application.safety_gear', true)
            ->assertJsonPath('application.accepted_terms_version', 'v1');
        $this->assertSame($first, $application->fresh()->terms_accepted_at->toIso8601String());
        $this->assertSame(now()->toIso8601String(), $application->fresh()->safety_gear_declared_at->toIso8601String());
    }

    #[Test]
    public function declarations_persist_when_photos_are_incomplete_without_requiring_enforcement(): void
    {
        $this->policy(required: false);
        [$application, $token] = $this->applicant();
        $this->submit($token, ['terms_accepted' => true, 'safety_gear' => true])->assertStatus(422)
            ->assertJsonPath('reason', 'incomplete');

        $this->assertSame(now()->toIso8601String(), $application->fresh()->terms_accepted_at->toIso8601String());
        $this->assertSame(now()->toIso8601String(), $application->fresh()->safety_gear_declared_at->toIso8601String());
        $this->assertSame('v1', $application->fresh()->terms_version);
        $this->assertSame(ApplicationStatus::Draft, $application->fresh()->status);
    }

    #[Test]
    public function false_retries_reopening_and_a_new_policy_never_rewrite_first_consent(): void
    {
        $this->policy(required: true);
        [$application, $token] = $this->applicant();
        $this->submit($token, ['terms_accepted' => true, 'safety_gear' => true])->assertStatus(422)->assertJsonPath('reason', 'incomplete');
        $before = $this->recorded($application);
        $this->travel(60)->seconds();
        $this->policy(required: true, version: 'v2', url: 'https://terms.example.test/rider/v2');

        $this->submit($token, ['terms_accepted' => false, 'safety_gear' => false])->assertStatus(422)->assertJsonPath('reason', 'incomplete');
        $this->submit($token, ['terms_accepted' => true, 'safety_gear' => true])->assertStatus(422)->assertJsonPath('reason', 'incomplete');
        $application->refresh()->forceFill(['status' => ApplicationStatus::Rejected])->save();
        $this->as($token)->postJson(self::BASE.'/reopen')->assertOk()
            ->assertJsonPath('application.terms_accepted', true)->assertJsonPath('application.safety_gear', true)
            ->assertJsonPath('application.terms_version', 'v2')->assertJsonPath('application.terms_url', 'https://terms.example.test/rider/v2')
            ->assertJsonPath('application.accepted_terms_version', 'v1');
        $this->assertSame($before, $this->recorded($application));
    }

    #[Test]
    public function request_versions_and_timestamps_cannot_forge_consent_evidence(): void
    {
        $this->policy(required: true);
        [$application, $token] = $this->applicant(complete: true);
        $forged = ['terms_version' => 'attacker-v99', 'terms_accepted_at' => '2000-01-01', 'safety_gear_declared_at' => '2000-01-01'];
        $this->submit($token, $forged)->assertStatus(422)->assertJsonPath('reason', 'declarations_required');
        $this->assertUnknown($application);
        $this->submit($token, $forged + ['terms_accepted' => true, 'safety_gear' => true])->assertOk();
        $fresh = $application->fresh();
        $this->assertSame('v1', $fresh->terms_version);
        $this->assertSame(now()->toIso8601String(), $fresh->terms_accepted_at->toIso8601String());
        $this->assertSame(now()->toIso8601String(), $fresh->safety_gear_declared_at->toIso8601String());
        foreach (array_keys($forged) as $field) {
            $this->assertFalse($fresh->isFillable($field));
        }
    }

    #[Test]
    #[DataProvider('invalidBooleans')]
    public function invalid_booleans_return_400_before_recording_either_declaration(mixed $value): void
    {
        $this->policy(required: true);
        [$application, $token] = $this->applicant(complete: true);
        foreach (['terms_accepted', 'safety_gear'] as $field) {
            $this->submit($token, array_replace(['terms_accepted' => true, 'safety_gear' => true], [$field => $value]))
                ->assertStatus(400)->assertJsonStructure(['errors' => [$field]]);
            $this->assertUnknown($application);
        }
    }

    public static function invalidBooleans(): array
    {
        return [['true'], ['false'], ['yes'], [2], [null], [[]]];
    }

    #[Test]
    #[DataProvider('booleanRepresentations')]
    public function validated_boolean_representations_are_normalized_without_truthy_string_shortcuts(mixed $yes, mixed $no): void
    {
        $this->policy(required: true);
        [$application, $token] = $this->applicant(complete: true);
        $this->submit($token, ['terms_accepted' => $no, 'safety_gear' => $no])->assertStatus(422)
            ->assertJsonPath('missing', ['terms_accepted', 'safety_gear']);
        $this->assertUnknown($application);
        $this->submit($token, ['terms_accepted' => $yes, 'safety_gear' => $yes])->assertOk();
        $this->assertNotNull($application->fresh()->terms_accepted_at);
        $this->assertNotNull($application->fresh()->safety_gear_declared_at);
    }

    public static function booleanRepresentations(): array
    {
        return [[true, false], [1, 0], ['1', '0']];
    }

    #[Test]
    #[DataProvider('unavailablePolicies')]
    public function invalid_terms_policy_preserves_compatibility_off_and_fails_closed_when_required(array $policy, bool $required): void
    {
        $policy['required'] = $required;
        config(['boda.onboarding.declarations.brands.testing' => $policy]);
        [$application, $token] = $this->applicant(complete: true);
        $response = $this->submit($token, ['terms_accepted' => true, 'safety_gear' => true]);
        if ($required) {
            $response->assertStatus(503)->assertExactJson(['error' => 'Rider terms are unavailable. Try again later.', 'reason' => 'terms_unavailable']);
            $this->assertUnknown($application);
        } else {
            $response->assertOk()->assertJsonPath('application.terms_accepted', false)
                ->assertJsonPath('application.accepted_terms_version', null)->assertJsonPath('application.safety_gear', true);
            $this->assertNull($application->fresh()->terms_accepted_at);
            $this->assertNull($application->fresh()->terms_version);
            $this->assertSame(now()->toIso8601String(), $application->fresh()->safety_gear_declared_at->toIso8601String());
        }
        $view = ApplicationView::forApplicant($application->fresh());
        $this->assertNull($view['terms_version']);
        $this->assertNull($view['terms_url']);
        $this->assertSame($required ? ApplicationStatus::Draft : ApplicationStatus::UnderReview, $application->fresh()->status);
    }

    public static function unavailablePolicies(): array
    {
        $policies = [
            'missing' => [],
            'no version' => ['url' => 'https://terms.example.test/v1'],
            'no URL' => ['version' => 'v1'],
            'HTTP' => ['version' => 'v1', 'url' => 'http://terms.example.test/v1'],
            'bad URL' => ['version' => 'v1', 'url' => 'not a URL'],
            'long version' => ['version' => str_repeat('v', 81), 'url' => 'https://terms.example.test/v1'],
        ];
        $cases = [];
        foreach ($policies as $name => $policy) {
            $cases[$name.' enforcement off'] = [$policy, false];
            $cases[$name.' enforcement on'] = [$policy, true];
        }

        return $cases;
    }

    #[Test]
    public function required_with_invalid_policy_fails_closed_even_without_acceptance_and_503_can_be_retried(): void
    {
        config(['boda.onboarding.declarations.brands.testing' => ['required' => true, 'version' => null, 'url' => null]]);
        [$application, $token] = $this->applicant(complete: true);
        $this->submit($token, ['safety_gear' => true], 'policy-retry')->assertStatus(503)->assertJsonPath('reason', 'terms_unavailable');
        $this->assertUnknown($application);
        $this->policy(required: true);
        $this->submit($token, ['terms_accepted' => true, 'safety_gear' => true], 'policy-retry')->assertOk()->assertHeader('Idempotent-Replayed', 'false');
    }

    #[Test]
    public function there_is_no_other_brand_or_global_terms_fallback(): void
    {
        config(['boda.onboarding.declarations' => [
            'required' => true, 'version' => 'global', 'url' => 'https://wrong.example.test/global',
            'brands' => ['other' => ['required' => true, 'version' => 'other-v1', 'url' => 'https://other.example.test/terms']],
        ]]);
        [$application, $token] = $this->applicant(complete: true);
        $this->submit($token, ['terms_accepted' => true])->assertOk()
            ->assertJsonPath('application.terms_accepted', false)->assertJsonPath('application.terms_version', null)
            ->assertJsonPath('application.terms_url', null);
        $this->assertUnknown($application);
    }

    #[Test]
    public function unconfigured_optional_terms_do_not_mask_incomplete_photos_or_manufacture_acceptance(): void
    {
        [$application, $token] = $this->applicant();
        $this->submit($token, ['terms_accepted' => true, 'safety_gear' => true])->assertStatus(422)
            ->assertJsonPath('reason', 'incomplete')->assertJsonPath('missing', ['plate', 'colour', 'face', 'bike', 'id_front']);
        $this->assertNull($application->fresh()->terms_accepted_at);
        $this->assertNull($application->fresh()->terms_version);
        $this->assertSame(now()->toIso8601String(), $application->fresh()->safety_gear_declared_at->toIso8601String());
    }

    #[Test]
    public function removing_optional_policy_keeps_historical_terms_and_can_record_safety_later(): void
    {
        $this->policy(required: false);
        [$application, $token] = $this->applicant();
        $this->submit($token, ['terms_accepted' => true])->assertStatus(422)->assertJsonPath('reason', 'incomplete');
        $first = $application->fresh()->terms_accepted_at->toIso8601String();
        config(['boda.onboarding.declarations.brands' => []]);
        $this->travel(60)->seconds();

        $this->submit($token, ['terms_accepted' => true, 'safety_gear' => true])->assertStatus(422)->assertJsonPath('reason', 'incomplete');
        $this->assertSame($first, $application->fresh()->terms_accepted_at->toIso8601String());
        $this->assertSame('v1', $application->fresh()->terms_version);
        $this->assertSame(now()->toIso8601String(), $application->fresh()->safety_gear_declared_at->toIso8601String());
        $this->as($token)->getJson(self::BASE)->assertOk()
            ->assertJsonPath('application.terms_accepted', true)->assertJsonPath('application.safety_gear', true)
            ->assertJsonPath('application.accepted_terms_version', 'v1')
            ->assertJsonPath('application.terms_version', null)->assertJsonPath('application.terms_url', null);
    }

    #[Test]
    public function the_application_brand_selects_the_current_terms_without_request_context_leakage(): void
    {
        $this->policy(required: false);
        config(['boda.onboarding.declarations.brands.other' => ['required' => false, 'version' => 'other-v2', 'url' => 'https://other.example.test/v2']]);
        $other = app(Applications::class)->firstOrCreate('other', '0711222333');
        $view = ApplicationView::forApplicant($other);
        $this->assertSame('other-v2', $view['terms_version']);
        $this->assertSame('https://other.example.test/v2', $view['terms_url']);
        $this->assertFalse($view['terms_accepted']);
    }

    #[Test]
    public function false_or_omitted_terms_with_enforcement_off_do_not_require_policy_or_clear_safety(): void
    {
        [$application, $token] = $this->applicant();
        $this->submit($token, ['terms_accepted' => false, 'safety_gear' => true])->assertStatus(422)->assertJsonPath('reason', 'incomplete');
        $first = $application->fresh()->safety_gear_declared_at->toIso8601String();
        $this->travel(60)->seconds();
        $this->submit($token)->assertStatus(422)->assertJsonPath('reason', 'incomplete');
        $this->assertSame($first, $application->fresh()->safety_gear_declared_at->toIso8601String());
        $this->assertNull($application->fresh()->terms_accepted_at);
        $this->assertNull($application->fresh()->terms_version);
    }

    #[Test]
    #[DataProvider('closedStatuses')]
    public function existing_status_refusals_precede_declarations_and_do_not_mutate_decided_rows(string $status, int $http, string $reason): void
    {
        [$application, $token] = $this->applicant(complete: true);
        $application->forceFill(['status' => $status])->save();
        $this->submit($token, ['terms_accepted' => true, 'safety_gear' => true])->assertStatus($http)->assertJsonPath('reason', $reason);
        $this->assertUnknown($application);
    }

    public static function closedStatuses(): array
    {
        return [['under_review', 422, 'already_submitted'], ['approved', 409, 'not_editable'], ['rejected', 409, 'not_editable']];
    }

    #[Test]
    public function changed_declarations_need_a_new_attempt_key_after_a_cached_refusal(): void
    {
        $this->policy(required: true);
        [$application, $token] = $this->applicant(complete: true);
        $this->submit($token, ['terms_accepted' => true], 'partial')->assertStatus(422)->assertJsonPath('missing', ['safety_gear']);
        $first = $application->fresh()->terms_accepted_at->toIso8601String();
        $this->travel(60)->seconds();
        $this->submit($token, ['safety_gear' => true], 'partial')->assertStatus(422)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertNull($application->fresh()->safety_gear_declared_at);
        $this->submit($token, ['safety_gear' => true], 'completed')->assertOk();
        $saved = $this->recorded($application);
        $this->travel(60)->seconds();
        $this->submit($token, ['safety_gear' => true], 'completed')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($saved, $this->recorded($application));
        $this->assertSame($first, $application->fresh()->terms_accepted_at->toIso8601String());
    }

    private function policy(bool $required, string $version = 'v1', string $url = 'https://terms.example.test/rider/v1'): void
    {
        config(['boda.onboarding.declarations.brands.testing' => compact('required', 'version', 'url')]);
    }

    private function applicant(bool $complete = false): array
    {
        $application = app(Applications::class)->firstOrCreate('testing', '0798765432');
        if ($complete) {
            $application->forceFill(['plate' => 'KMFA 123A', 'colour' => 'red'])->save();
            BodaApplicationItem::where('application_id', $application->id)->whereIn('key', ['plate', 'face', 'bike', 'id_front'])
                ->update(['state' => 'in_review', 'file_path' => 'fixture.bin']);
        }

        return [$application, app(ApplicantTokens::class)->mint($application)['token']];
    }

    private function as(string $token): self
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withToken($token);
    }

    private function submit(string $token, array $values = [], ?string $key = null): TestResponse
    {
        $this->as($token);
        if ($key !== null) {
            $this->withHeader('Idempotency-Key', $key);
        }

        return $this->postJson(self::BASE.'/submit', $values);
    }

    private function assertUnknown(BodaApplication $application): void
    {
        $fresh = $application->fresh();
        $this->assertNull($fresh->terms_accepted_at);
        $this->assertNull($fresh->terms_version);
        $this->assertNull($fresh->safety_gear_declared_at);
    }

    private function recorded(BodaApplication $application): array
    {
        $fresh = $application->fresh();

        return [$fresh->terms_accepted_at?->toIso8601String(), $fresh->terms_version, $fresh->safety_gear_declared_at?->toIso8601String()];
    }
}
