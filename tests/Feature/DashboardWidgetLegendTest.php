<?php

namespace Tests\Feature;

use App\Filament\Resources\DashboardWidgets\Pages\ViewDashboardWidget;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardWidgetLegendTest extends TestCase
{
    use RefreshDatabase;

    private DashboardWidget $widget;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['is_admin' => true, 'company_id' => null]));

        $this->widget = DashboardWidget::create([
            'dashboard_id' => Dashboard::create(['name' => 'D', 'order' => 0, 'is_active' => true])->id,
            'title' => 'Pazienti per etnia',
            'type' => 'table',
            'query' => 'SELECT etnia_id, COUNT(*) AS n FROM patients WHERE active = 1 GROUP BY etnia_id',
            'legend' => 'Legenda iniziale',
            'order' => 0,
            'is_active' => true,
        ]);
    }

    public function test_legend_is_stored_on_the_widget(): void
    {
        $this->assertSame('Legenda iniziale', $this->widget->fresh()->legend);
    }

    public function test_legend_action_updates_the_legend(): void
    {
        Livewire::test(ViewDashboardWidget::class, ['record' => $this->widget->id])
            ->assertTableActionVisible('legend')
            ->callTableAction('legend', data: ['legend' => 'Nuova legenda'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('Nuova legenda', $this->widget->fresh()->legend);
    }

    public function test_legend_action_stores_null_when_cleared(): void
    {
        Livewire::test(ViewDashboardWidget::class, ['record' => $this->widget->id])
            ->callTableAction('legend', data: ['legend' => '']);

        $this->assertNull($this->widget->fresh()->legend);
    }
}
