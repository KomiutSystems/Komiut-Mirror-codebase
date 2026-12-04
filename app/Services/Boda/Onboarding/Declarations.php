<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Models\Boda\BodaApplication;

class Declarations
{
    /** @return array{required: bool, version: ?string, url: ?string} */
    public function policyFor(?string $brand): array
    {
        $brands = (array) config('boda.onboarding.declarations.brands', []);
        $policy = $brand !== null && is_array($brands[$brand] ?? null) ? $brands[$brand] : [];
        $required = ($policy['required'] ?? false) === true;
        $version = is_string($policy['version'] ?? null) ? trim($policy['version']) : '';
        $url = is_string($policy['url'] ?? null) ? trim($policy['url']) : '';
        if ($version === '' || strlen($version) > 80 || preg_match('/[\x00-\x1F\x7F]/', $version)
            || filter_var($url, FILTER_VALIDATE_URL) === false || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            return ['required' => $required, 'version' => null, 'url' => null];
        }

        return ['required' => $required, 'version' => $version, 'url' => $url];
    }

    /**
     * Caller holds the application row lock. Values are validated, normalized booleans.
     * Partial declarations persist even when the submit is refused afterwards.
     *
     * @param  array{terms_accepted?: bool, safety_gear?: bool}  $values
     */
    public function record(BodaApplication $application, array $values): ?OnboardingResult
    {
        $policy = $this->policyFor($application->brand);
        $terms = ($values['terms_accepted'] ?? false) === true;
        if ($policy['required'] && $policy['version'] === null) {
            return OnboardingResult::refused(503, 'Rider terms are unavailable. Try again later.', 'terms_unavailable');
        }

        $changes = [];
        $now = now();
        // Legacy clients already send this boolean. With enforcement off and
        // no published policy, continue without inventing terms acceptance.
        if ($terms && $policy['version'] !== null && $application->terms_accepted_at === null) {
            $changes['terms_accepted_at'] = $now;
            $changes['terms_version'] = $policy['version'];
        }
        if (($values['safety_gear'] ?? false) === true && $application->safety_gear_declared_at === null) {
            $changes['safety_gear_declared_at'] = $now;
        }
        if ($changes !== []) {
            $application->forceFill($changes)->save();
        }

        $missing = [];
        if ($application->terms_accepted_at === null) {
            $missing[] = 'terms_accepted';
        }
        if ($application->safety_gear_declared_at === null) {
            $missing[] = 'safety_gear';
        }
        if ($policy['required'] && $missing !== []) {
            return OnboardingResult::refused(422, 'Accept the rider terms and declare your safety gear before submitting.', 'declarations_required', ['missing' => $missing]);
        }

        return null;
    }
}
