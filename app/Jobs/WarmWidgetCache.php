<?php

namespace App\Jobs;

use App\Models\DashboardWidget;
use App\Models\Project;
use App\Models\User;
use App\Services\WidgetDatasetRunner;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Esegue al login le query di tutti i widget visibili all'utente e ne mette i
 * risultati nella cache di {@see WidgetDatasetRunner}, così Cruscotto e Prospetti
 * si aprono senza rieseguire le SELECT. Le query già in cache non vengono rieseguite.
 *
 * Si lancia con dispatchAfterResponse(): gira dopo la risposta di login, senza
 * bisogno di un worker di coda.
 */
class WarmWidgetCache
{
    use Dispatchable;

    public function __construct(public int|string $userId) {}

    public function handle(WidgetDatasetRunner $runner): void
    {
        $user = User::withoutGlobalScopes()->find($this->userId);

        if ($user === null) {
            return;
        }

        ignore_user_abort(true);
        set_time_limit(300);

        auth()->setUser($user);

        $study = ($user->project ?? Project::currentFor($user->getKey()))?->cohortFilters() ?? [];

        $widgets = DashboardWidget::query()
            ->with('project')
            ->where('is_active', true)
            ->whereNotNull('query')
            ->get();

        foreach ($widgets as $widget) {
            // I widget figli con parametri (:nome) girano solo dopo il clic sul master.
            if ($runner->missingParams($widget->query) !== []) {
                continue;
            }

            foreach ($this->filterVariants($widget, $study) as $filters) {
                try {
                    $runner->run($widget->query, $filters);
                } catch (Throwable $e) {
                    Log::warning('Riscaldamento cache widget fallito', ['widget' => $widget->getKey(), 'errore' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * Combinazioni di filtri con cui le pagine eseguono il widget: Cruscotto
     * (filtri dello studio così come sono) e Prospetti (filtri dello studio del
     * widget, poi valori e date dello studio dell'utente).
     *
     * @param  array<int, array<string, mixed>>  $study
     * @return list<array<int, array<string, mixed>>>
     */
    protected function filterVariants(DashboardWidget $widget, array $study): array
    {
        $values = array_values(array_filter($study, fn (array $f): bool => isset($f['values'])));
        $dates = array_values(array_filter($study, fn (array $f): bool => ! isset($f['values'])
            && filled($f['column'] ?? null)
            && (($f['from'] ?? null) !== null || ($f['to'] ?? null) !== null)));

        $table = [...($widget->project?->cohortFilters() ?? []), ...$values, ...$dates];

        $variants = strtolower((string) $widget->type) === 'table' ? [$table] : [$study, $table];

        return array_values(array_unique($variants, SORT_REGULAR));
    }
}
