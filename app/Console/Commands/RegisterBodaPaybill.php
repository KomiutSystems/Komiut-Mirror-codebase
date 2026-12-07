<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\CommissionPayments;
use Illuminate\Console\Command;

/**
 * Registers a boda brand's C2B confirmation URL with Safaricom, so Paybill payments
 * reach us. Riders are shown the Paybill only once this has succeeded for the
 * brand's current shortcode and URL and Pull covers that shortcode (a lost
 * confirmation is found only by Pull): run it again after rotating the secret.
 */
class RegisterBodaPaybill extends Command
{
    protected $signature = 'boda:register-paybill {brand : komiut or safiri}';

    protected $description = 'Register the boda fee Paybill confirmation URL with Safaricom for a brand';

    public function handle(CommissionPayments $payments): int
    {
        $brand = (string) $this->argument('brand');
        $client = $payments->c2bClient($brand);
        $shortCode = $payments->paybillShortCode($brand);
        $confirmation = $payments->c2bConfirmationUrl($brand);
        $validation = $payments->c2bValidationUrl($brand);
        if ($client === null || $shortCode === null || $confirmation === null || $validation === null) {
            $this->error("{$brand}: the Daraja consumer key and secret, the shortcode and the C2B secret must all be set first.");

            return self::FAILURE;
        }

        $answer = $client->registerC2bUrls($shortCode, $confirmation, $validation);
        if ($answer === null) {
            $this->error("{$brand}: no answer from Safaricom; run it again.");

            return self::FAILURE;
        }
        // Never print the URL: the secret is in it.
        $this->line("{$brand} {$shortCode}: ".json_encode(array_intersect_key($answer, array_flip(['ResponseCode', 'ResponseDescription', 'errorCode', 'errorMessage']))));

        // v2 answers success as "00000000".
        if (preg_match('/^0+$/', (string) ($answer['ResponseCode'] ?? '')) !== 1) {
            return self::FAILURE;
        }
        $payments->recordRegistration($brand, $shortCode);
        if (! CommissionPayments::pullRegistered($brand, $shortCode)) {
            $this->warn("{$brand} {$shortCode}: not registered for Pull, so riders are not shown it yet: run boda:pull-paybill --register.");
        }

        return self::SUCCESS;
    }
}
