<?php

namespace Tests\Feature;

use App\Jobs\WarmWidgetCache;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Services\WidgetDatasetRunner;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Mockery\MockInterface;
use Tests\TestCase;

class WidgetCacheWarmingTest extends TestCase
{
    use RefreshDatabase;

    private function widget(array $attributes = []): DashboardWidget
    {
        return DashboardWidget::create(array_merge([
            'dashboard_id' => Dashboard::firstOrCreate(['name' => 'D'], ['order' => 0, 'is_active' => true])->id,
            'title' => 'W',
            'type' => 'bar',
            'query' => 'SELECT 1 AS n',
            'order' => 0,
            'is_active' => true,
        ], $attributes));
    }

    public function test_login_schedules_the_warming_job_after_the_response(): void
    {
        config(['data_navigator.widget_cache_ttl' => 600]);
        Bus::fake();

        $user = User::factory()->create();
        Event::dispatch(new Login('web', $user, false));

        Bus::assertDispatchedAfterResponse(WarmWidgetCache::class, fn (WarmWidgetCache $job): bool => $job->userId === $user->getKey());
    }

    public function test_login_does_not_schedule_the_job_when_the_cache_is_disabled(): void
    {
        config(['data_navigator.widget_cache_ttl' => 0]);
        Bus::fake();

        Event::dispatch(new Login('web', User::factory()->create(), false));

        Bus::assertNothingDispatched();
    }

    public function test_job_runs_active_widgets_and_skips_inactive_and_parametric_ones(): void
    {
        $user = User::factory()->create(['is_admin' => true, 'company_id' => null]);

        $this->widget(['title' => 'Attivo', 'type' => 'table', 'query' => 'SELECT 1 AS n']);
        $this->widget(['title' => 'Spento', 'query' => 'SELECT 2 AS n', 'is_active' => false]);
        $this->widget(['title' => 'Figlio', 'query' => 'SELECT :banca AS n']);

        $this->mock(WidgetDatasetRunner::class, function (MockInterface $mock): void {
            $mock->shouldReceive('missingParams')->andReturnUsing(
                fn (?string $sql): array => str_contains((string) $sql, ':banca') ? ['banca'] : [],
            );
            $mock->shouldReceive('run')->once()->with('SELECT 1 AS n', [])->andReturn([]);
        });

        (new WarmWidgetCache($user->getKey()))->handle(app(WidgetDatasetRunner::class));
    }
}
