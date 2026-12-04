<?php

declare(strict_types=1);

use App\Http\Controllers\APIs\Boda\Onboarding\ApplicationController;
use App\Http\Middleware\BodaApplicant;
use App\Models\Boda\BodaApplication;
use App\Services\Boda\Onboarding\PhotoStore;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;

require dirname(__DIR__, 3).'/vendor/autoload.php';

try {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    config($input['config']);
    DB::purge('pgsql');
    $app->forgetInstance('redis');
    Redis::clearResolvedInstances();
    Cache::purge('onboarding_concurrency');
    $app->forgetInstance(CacheRateLimiter::class);
    RateLimiter::clearResolvedInstance(CacheRateLimiter::class);
    Http::preventStrayRequests();
    Bus::fake();
    Context::add('brand', 'testing');

    $app->instance(PhotoStore::class, new class($input['directory'], $input['worker'], $input['hold']) extends PhotoStore
    {
        public function __construct(private string $directory, private string $worker, private ?string $hold)
        {
            parent::__construct();
        }

        public function put(BodaApplication|string $application, ?UploadedFile $file): string
        {
            $path = parent::put($application, $file);
            $this->pause('put');

            return $path;
        }

        public function purgeApplicationFiles(BodaApplication|string $application): void
        {
            file_put_contents($this->directory.'/purges', "purge\n", FILE_APPEND | LOCK_EX);
            $this->pause('purge');
            parent::purgeApplicationFiles($application);
        }

        private function pause(string $point): void
        {
            if ($point !== $this->hold) {
                return;
            }
            file_put_contents($this->directory.'/'.$this->worker.'.entered', $point);
            $deadline = microtime(true) + 30;
            while (! is_file($this->directory.'/'.$this->worker.'.release')) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Concurrency barrier timed out.');
                }
                usleep(10000);
                clearstatcache();
            }
        }
    });

    $application = BodaApplication::findOrFail($input['application']);
    $level = DB::transactionLevel();
    $pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
    file_put_contents($input['directory'].'/'.$input['worker'].'.started', json_encode(['pid' => $pid], JSON_THROW_ON_ERROR));
    $request = Request::create('http://localhost/api/v1/auth/boda/application/'.$input['action'], 'POST');
    $request->attributes->set(BodaApplicant::ATTRIBUTE, $application);
    if ($input['action'] === 'upload') {
        $request->files->set('photo', UploadedFile::fake()->image('photo.jpg', 20, 20));
        $response = $app->make(ApplicationController::class)->photo($request, 'face');
    } elseif ($input['action'] === 'reopen') {
        $response = $app->make(ApplicationController::class)->reopen($request);
    } else {
        throw new InvalidArgumentException('Unknown fixture action.');
    }
    echo json_encode([
        'status' => $response->getStatusCode(),
        'body' => $response->getData(true),
        'retry_after' => $response->headers->get('Retry-After'),
        'transaction_level_before' => $level,
        'pid' => $pid,
        'redis_client' => get_class(Redis::connection('onboarding_test')->client()),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage()."\n");
    exit(1);
}
