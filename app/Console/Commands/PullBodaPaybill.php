<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\CommissionPayments;
use App\Services\Boda\PaybillPull;
use Illuminate\Console\Command;

/**
 * Fee payments Safaricom took but never confirmed: replays kept bodies, then
 * pulls each brand's shortcodes and records what we don't hold.
 *
 * One-time ops step per brand: --register --nominated=<the org's Safaricom
 * number>. Until then Pull answers "no records", which is never taken as a quiet
 * window: the code is alerted as stale, riders get no prompt on it and are not
 * shown it as the Paybill.
 */
class PullBodaPaybill extends Command
{
    protected $signature = 'boda:pull-paybill
        {--hours=3 : Trailing window, at most 48}
        {--brand=* : Only these brands}
        {--register : Register each brand shortcode for Daraja Pull instead (once per shortcode)}
        {--nominated= : The org\'s nominated Safaricom number, for --register}';

    protected $description = 'Record boda fee payments Safaricom never confirmed (mpesa_logs replay, then Daraja Pull)';

    public function handle(PaybillPull $pull): int
    {
        $brands = array_values(array_intersect($pull->allBrands(), (array) $this->option('brand') ?: $pull->allBrands()));
        if ($this->option('register')) {
            return $this->register($pull, $brands);
        }
        $r = $pull->run((int) $this->option('hours'), $brands);
        foreach ($r['replayed'] as $id => $outcome) {
            $this->line("replayed {$id}: {$outcome}");
        }
        $ok = true;
        foreach ($r['pulled'] as $brand => $p) {
            $ok = $ok && $p['ok'];
            $this->line("{$brand}: pulled {$p['pulled']}, missing ".count($p['missing']).($p['unanswered'] !== [] ? ', no answer for '.implode(', ', $p['unanswered']) : '')
                .($p['blind'] !== [] ? ', no records though we hold payments: '.implode(', ', $p['blind']) : '')
                .($p['unregistered'] !== [] ? ', not registered for Pull: '.implode(', ', $p['unregistered']) : ''));
            foreach ($p['outcomes'] as $id => $outcome) {
                $this->line("  {$id}: {$outcome}");
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** @param  list<string>  $brands */
    private function register(PaybillPull $pull, array $brands): int
    {
        $nominated = preg_replace('/\D/', '', (string) ($this->option('nominated') ?: config('services.mpesa_pull.nominated_number')));
        if ($nominated === '') {
            $this->error('--register needs --nominated=<the org\'s nominated Safaricom number> (or MPESA_PULL_NOMINATED_NUMBER).');

            return self::INVALID;
        }
        $nominated = str_starts_with($nominated, '0') ? '254'.substr($nominated, 1) : $nominated;
        $callback = rtrim((string) config('services.mpesa_pull.callback_url'), '/').'/0';
        $ok = true;
        foreach ($brands as $brand) {
            $client = app(CommissionPayments::class)->c2bClient($brand);
            if ($client === null) {
                if ($pull->codes($brand) !== []) {
                    $this->error("{$brand}: no Daraja consumer key and secret.");
                    $ok = false;
                }

                continue;
            }
            foreach ($pull->codes($brand) as $code) {
                $reg = $client->registerPull($code, $nominated, $callback);
                $answer = is_array($reg) ? (string) ($reg['ResponseCode'] ?? $reg['errorCode'] ?? '') : '';
                // 1000 registered, 1001 already. Prompts on the code need it.
                $registered = in_array($answer, ['1000', '1001'], true);
                if ($registered) {
                    CommissionPayments::recordPullRegistration($brand, $code);
                }
                $ok = $ok && $registered;
                $this->line("{$brand} {$code}: ".(is_array($reg) ? json_encode(array_intersect_key($reg, array_flip(['ResponseCode', 'ResponseStatus', 'ResponseDescription', 'errorCode', 'errorMessage']))) : 'no answer'));
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
