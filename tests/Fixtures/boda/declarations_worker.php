<?php

declare(strict_types=1);

use App\Http\Controllers\APIs\Boda\Onboarding\ApplicationController;
use App\Http\Middleware\BodaApplicant;
use App\Models\Boda\BodaApplication;
use App\Services\Boda\Onboarding\Declarations;
use App\Services\Boda\Onboarding\OnboardingResult;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 3).'/vendor/autoload.php';

try {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    config($input['config']);
    DB::purge('pgsql');
    Http::preventStrayRequests();
    Bus::fake();
    Context::add('brand', 'testing');
    Carbon::setTestNow(Carbon::parse($input['time']));

    $app->instance(Declarations::class, new class($input['directory'], $input['worker'], $input['hold']) extends Declarations
    {
        public function __construct(private string $directory, private string $worker, private bool $hold) {}

        public function record(BodaApplication $application, array $values): ?OnboardingResult
        {
            $result = parent::record($application, $values);
            if ($this->hold) {
                file_put_contents($this->directory.'/'.$this->worker.'.entered', 'consent written inside transaction');
                $deadline = microtime(true) + 30;
                while (! is_file($this->directory.'/'.$this->worker.'.release')) {
                    if (microtime(true) >= $deadline) {
                        throw new RuntimeException('Consent concurrency barrier timed out.');
                    }
                    usleep(10000);
                    clearstatcache();
                }
            }

            return $result;
        }
    });

    $application = BodaApplication::findOrFail($input['application']);
    $level = DB::transactionLevel();
    $pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
    file_put_contents($input['directory'].'/'.$input['worker'].'.started', json_encode(['pid' => $pid], JSON_THROW_ON_ERROR));
    $request = Request::create('http://localhost/api/v1/auth/boda/application/submit', 'POST', $input['values']);
    $request->attributes->set(BodaApplicant::ATTRIBUTE, $application);
    $response = $app->make(ApplicationController::class)->submit($request);
    echo json_encode([
        'status' => $response->getStatusCode(), 'body' => $response->getData(true),
        'transaction_level_before' => $level, 'pid' => $pid,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage()."\n");
    exit(1);
}
