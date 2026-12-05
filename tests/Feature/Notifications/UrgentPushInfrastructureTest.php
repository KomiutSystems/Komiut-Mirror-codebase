<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

final class UrgentPushInfrastructureTest extends TestCase
{
    #[Test]
    public function production_consumers_isolate_urgent_pushes_and_bound_reserved_work(): void
    {
        $connection = config('queue.connections.urgent');
        $this->assertSame('redis', $connection['driver']);
        $this->assertSame('default', $connection['connection']);
        $this->assertSame('urgent', $connection['queue']);
        $this->assertTrue($connection['after_commit']);
        $this->assertSame(1, $connection['block_for']);

        foreach (['docker-compose.prod.yml', 'docker-compose.prod-self.yml', 'docker-compose.staging.yml'] as $filename) {
            $services = Yaml::parseFile(base_path($filename))['services'];
            $worker = $services['urgent-worker'];
            $this->assertSame($services['worker']['image'], $worker['image']);
            $this->assertSame('.env', $worker['env_file']);
            $this->assertSame('unless-stopped', $worker['restart']);
            $this->assertContains('storage:/var/www/storage', $worker['volumes']);
            $this->assertSame(['cli-entrypoint'], $worker['entrypoint']);
            $this->assertSame('queue:work', $worker['command'][0]);
            $this->assertSame('urgent', $worker['command'][1]);
            $this->assertContains('--queue=urgent', $worker['command']);
            $this->assertContains('--sleep=0', $worker['command']);
            $this->assertContains('--timeout=10', $worker['command']);
            $this->assertGreaterThan(10, $connection['retry_after']);
            $this->assertSame('15s', $worker['stop_grace_period']);
            $this->assertNotContains('urgent', $services['worker']['command']);
            $this->assertNotContains('--queue=urgent', $services['worker']['command']);
            $this->assertSame(['schedule:work'], $services['scheduler']['command']);
        }
        $this->assertStringContainsString('pull app worker urgent-worker scheduler reverb', file_get_contents(base_path('Docker/staging/deploy.sh')));
    }

    #[Test]
    public function pending_age_monitor_runs_often_and_uses_shared_scheduler_locks(): void
    {
        $events = collect(app(Schedule::class)->events());
        $urgent = $events->first(fn ($event) => str_contains((string) $event->command, 'platform:check-queue-backlog --urgent'));
        $this->assertNotNull($urgent);
        $this->assertSame(10, $urgent->repeatSeconds);
        $this->assertTrue($urgent->onOneServer);
        $this->assertTrue($urgent->withoutOverlapping);
        $this->assertFalse($urgent->runInBackground);
        $this->assertSame(1, $urgent->expiresAt);

        $prune = $events->first(fn ($event) => str_contains((string) $event->command, 'notifications:prune-push-receipts'));
        $this->assertNotNull($prune);
        $this->assertTrue($prune->onOneServer);
        $this->assertTrue($prune->withoutOverlapping);
    }

    #[Test]
    public function new_wire_format_is_opt_in_and_legacy_role_fallback_is_on_by_default(): void
    {
        $this->assertFalse(config('notifications.boda_push_v2'));
        $this->assertTrue(config('notifications.legacy_device_role_fallback'));
    }
}
