<?php

namespace App\Services;

use App\Support\DataNavigatorProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Esegue la query SQL di un DashboardWidget sulla connessione DBAI applicando,
 * quando richiesto, uno o più filtri data/valore di coorte iniettati nel SQL
 * prima del raggruppamento. Le "tabelle di coorte" sono quelle del profilo
 * DataNavigator attivo (config/data_navigator.php), non più solo patients /
 * patient_visits: così i filtri funzionano anche cambiando il database `dbai`.
 *
 * Unico punto di verità condiviso dalla UI Filament e dalla vista pubblica.
 */
class WidgetDatasetRunner
{
    private const CACHE_VERSION_KEY = 'widget-dataset:version';

    /** Oltre questo numero di righe il risultato non viene messo in cache. */
    private const CACHE_MAX_ROWS = 10000;

    public function __construct(
        protected TableSchemaInspector $inspector,
        protected DateFieldSemanticsMap $semantics,
        protected ResearchDateRangeResolver $research,
        protected DateRangeResolver $generic,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $columnFilters  voci data ({column, from, to}) e/o valore ({column, values})
     * @param  array<string, scalar|null>  $params  valori dei parametri di drill-down (`:nome`) delle query figlie
     * @return array{columns: list<string>, rows: array<int, array<string, mixed>>, numericColumns: list<string>, error: ?string}
     */
    public function run(?string $sql, array $columnFilters = [], array $params = [], bool $fresh = false): array
    {
        $empty = ['columns' => [], 'rows' => [], 'numericColumns' => [], 'error' => null];

        $query = $this->stripLeadingComments((string) $sql);

        if ($query === '') {
            return [...$empty, 'error' => 'Nessuna query definita per questo widget.'];
        }

        if (! preg_match('/^\s*SELECT\b/i', $query)) {
            return [...$empty, 'error' => 'Sono consentite solo istruzioni SELECT.'];
        }

        $query = $this->bindParams($query, $params);

        $missing = $this->unboundParams($query);

        if ($missing !== []) {
            return [...$empty, 'error' => 'Seleziona un valore nel grafico master per il parametro :'.implode(', :', $missing).'.'];
        }

        [$query, $bindings] = $this->applyFilters($query, $columnFilters);

        $ttl = (int) config('data_navigator.widget_cache_ttl', 0);
        $cacheKey = $this->cacheKey($query, $bindings);

        if ($ttl > 0 && ! $fresh) {
            $cached = Cache::get($cacheKey);

            if (is_array($cached)) {
                return $cached;
            }
        }

        try {
            $results = DB::connection('dbai')->select($query, $bindings);
        } catch (Throwable $e) {
            return [...$empty, 'error' => 'Errore nell\'esecuzione della query: '.$e->getMessage()];
        }

        if ($results === []) {
            $dataset = $empty;
        } else {
            $columns = array_keys((array) $results[0]);
            $rows = array_values(array_map(static fn ($row): array => (array) $row, $results));

            $numericColumns = array_values(array_filter(
                $columns,
                fn (string $column): bool => $this->columnIsNumeric($column, $rows),
            ));

            $dataset = ['columns' => $columns, 'rows' => $rows, 'numericColumns' => $numericColumns, 'error' => null];
        }

        if ($ttl > 0 && count($dataset['rows']) <= self::CACHE_MAX_ROWS) {
            Cache::put($cacheKey, $dataset, $ttl);
        }

        return $dataset;
    }

    /**
     * Invalida in blocco tutti i risultati in cache dei widget (cambia la versione della chiave).
     */
    public function flushCache(): void
    {
        Cache::forever(self::CACHE_VERSION_KEY, (string) Str::uuid());
    }

    /**
     * Chiave di cache: versione, database collegato, SQL finale e parametri
     * (identica per tutti gli utenti, perché la query non dipende dall'utente).
     *
     * @param  array<int, mixed>  $bindings
     */
    protected function cacheKey(string $query, array $bindings): string
    {
        $version = (string) Cache::get(self::CACHE_VERSION_KEY, '0');
        $database = DB::connection('dbai')->getDatabaseName();

        return 'widget-dataset:'.md5($version.'|'.$database.'|'.$query.'|'.json_encode($bindings));
    }

    /**
     * Toglie spazi e commenti SQL (di riga `--`/`#` e a blocco) che precedono l'istruzione,
     * così il controllo "solo SELECT" ignora le righe di commento iniziali.
     */
    protected function stripLeadingComments(string $sql): string
    {
        return trim((string) preg_replace('/\A(?:\s+|--[^\n]*(?:\n|\z)|#[^\n]*(?:\n|\z)|\/\*.*?\*\/)+/s', '', $sql));
    }

    /**
     * Parametri `:nome` della query che non hanno un valore in $params.
     *
     * @param  array<string, scalar|null>  $params
     * @return list<string>
     */
    public function missingParams(?string $sql, array $params = []): array
    {
        return array_values(array_diff(
            $this->unboundParams($this->stripLeadingComments((string) $sql)),
            array_keys($params),
        ));
    }

    /**
     * Sostituisce i parametri `:nome` con il valore quotato (solo i nomi presenti in $params).
     *
     * @param  array<string, scalar|null>  $params
     */
    protected function bindParams(string $query, array $params): string
    {
        if ($params === []) {
            return $query;
        }

        $pdo = DB::connection('dbai')->getPdo();

        return (string) preg_replace_callback(
            '/(?<![:\w]):([A-Za-z_]\w*)/',
            fn (array $m): string => array_key_exists($m[1], $params)
                ? ($params[$m[1]] === null ? 'NULL' : $pdo->quote((string) $params[$m[1]]))
                : $m[0],
            $query,
        );
    }

    /**
     * Nomi dei parametri `:nome` rimasti senza valore (fuori dai letterali stringa).
     *
     * @return list<string>
     */
    protected function unboundParams(string $query): array
    {
        $withoutStrings = (string) preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/s", "''", $query);

        preg_match_all('/(?<![:\w]):([A-Za-z_]\w*)/', $withoutStrings, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Metadati delle colonne data filtrabili della coorte referenziata nella query.
     *
     * @return array<string, array{expr: string, label: string, presets: array<int, array{value: string, label: string, from: ?string, to: ?string}>}>
     */
    public function dateFilterMetadata(?string $sql): array
    {
        $aliases = $this->resolveCohortTableAliases((string) $sql);
        $metadata = [];

        foreach ($aliases as $table => $alias) {
            try {
                $columns = $this->inspector->getDateFilterableColumns($table, 'dbai');
            } catch (Throwable) {
                continue;
            }

            foreach ($columns as $meta) {
                $column = $meta['column'];
                $category = $this->semantics->categoryFor($table, $column)
                    ?? $this->semantics->categoryFor($table, strtolower($column));

                $presets = $category !== null
                    ? $this->research->presetsFor($category)
                    : $this->generic->allPresetsWithRanges();

                $metadata["{$table}.{$column}"] = [
                    'expr' => '`'.str_replace('`', '', $alias).'`.`'.str_replace('`', '', $column).'`',
                    'label' => ($meta['label'] ?? $column)." · {$table}",
                    'presets' => collect($presets)
                        ->reject(fn (array $preset): bool => isset($preset['special']))
                        ->map(fn (array $preset): array => [
                            'value' => (string) $preset['value'],
                            'label' => (string) $preset['label'],
                            'from' => $preset['from'] ?? null,
                            'to' => $preset['to'] ?? null,
                        ])
                        ->values()
                        ->all(),
                ];
            }
        }

        return $metadata;
    }

    /**
     * Descrizione testuale dei filtri di coorte attivi (data e valore), o null.
     *
     * @param  array<int, array<string, mixed>>  $columnFilters
     */
    public function describeFilters(?string $sql, array $columnFilters): ?string
    {
        $metadata = $this->dateFilterMetadata($sql);
        $parts = [];

        foreach ($this->normalizeColumnFilters($columnFilters, $metadata) as $filter) {
            $label = $metadata[$filter['column']]['label'] ?? $filter['column'];

            $range = match (true) {
                $filter['from'] !== null && $filter['to'] !== null => "dal {$filter['from']} al {$filter['to']}",
                $filter['from'] !== null => "dal {$filter['from']}",
                default => "fino al {$filter['to']}",
            };

            $parts[] = "{$label} {$range}";
        }

        foreach ($this->normalizeValueFilters($columnFilters, (string) $sql) as $filter) {
            $values = implode(', ', array_map(
                static fn (string $value): string => $value === '' ? '∅' : $value,
                $filter['values'],
            ));

            $parts[] = "{$filter['column']} in [{$values}]";
        }

        return $parts === [] ? null : 'Coorte filtrata · '.implode('   ·   ', $parts);
    }

    /**
     * @param  array<int, array{column?: ?string, from?: ?string, to?: ?string}>  $columnFilters
     * @return array{0: string, 1: array<int, string>}
     */
    protected function applyFilters(string $query, array $columnFilters): array
    {
        if ($columnFilters === []) {
            return [$query, []];
        }

        $metadata = $this->dateFilterMetadata($query);
        $bindings = [];
        $predicates = [];

        foreach ($this->normalizeColumnFilters($columnFilters, $metadata) as $filter) {
            $expr = $metadata[$filter['column']]['expr'];

            if ($filter['from'] !== null) {
                $predicates[] = "{$expr} >= ?";
                $bindings[] = $filter['from'];
            }

            if ($filter['to'] !== null) {
                $predicates[] = "{$expr} <= ?";
                $bindings[] = $filter['to'].' 23:59:59';
            }
        }

        foreach ($this->normalizeValueFilters($columnFilters, $query) as $filter) {
            $placeholders = implode(', ', array_fill(0, count($filter['values']), '?'));
            $predicates[] = "{$filter['expr']} IN ({$placeholders})";
            $bindings = array_merge($bindings, $filter['values']);
        }

        if ($predicates === []) {
            return [$query, []];
        }

        return [$this->injectCohortPredicate($query, implode(' AND ', $predicates)), $bindings];
    }

    /**
     * Filtra e normalizza le voci: colonna nota e almeno un estremo valorizzato.
     *
     * @param  array<int, array{column?: ?string, from?: ?string, to?: ?string}>  $columnFilters
     * @param  array<string, mixed>  $metadata
     * @return array<int, array{column: string, from: ?string, to: ?string}>
     */
    protected function normalizeColumnFilters(array $columnFilters, array $metadata): array
    {
        $normalized = [];

        foreach ($columnFilters as $filter) {
            $column = $filter['column'] ?? null;
            $from = $this->normalizeDate($filter['from'] ?? null);
            $to = $this->normalizeDate($filter['to'] ?? null);

            if (is_string($column) && isset($metadata[$column]) && ($from !== null || $to !== null)) {
                $normalized[] = ['column' => $column, 'from' => $from, 'to' => $to];
            }
        }

        return $normalized;
    }

    /**
     * Normalizza i filtri per valore (flag / lookup): la colonna deve essere
     * `tabella.campo` di una tabella di coorte effettivamente referenziata nella
     * query e almeno un valore deve essere selezionato. Ritorna l'espressione
     * SQL già qualificata con l'alias e i valori (stringa) da confrontare in IN.
     *
     * @param  array<int, array{column?: ?string, values?: mixed}>  $columnFilters
     * @return array<int, array{column: string, expr: string, values: list<string>}>
     */
    protected function normalizeValueFilters(array $columnFilters, string $sql): array
    {
        $aliases = $this->resolveCohortTableAliases($sql);
        $normalized = [];

        foreach ($columnFilters as $filter) {
            $column = $filter['column'] ?? null;

            if (! is_string($column) || ! str_contains($column, '.')) {
                continue;
            }

            [$table, $field] = explode('.', $column, 2);
            $alias = $aliases[strtolower($table)] ?? null;

            if ($alias === null || $field === '') {
                continue;
            }

            // La stringa vuota è un valore lookup legittimo (es. etnia non indicata).
            $values = collect(is_array($filter['values'] ?? null) ? $filter['values'] : [])
                ->map(static fn ($value): string => (string) $value)
                ->unique()
                ->values()
                ->all();

            if ($values === []) {
                continue;
            }

            $expr = '`'.str_replace('`', '', $alias).'`.`'.str_replace('`', '', $field).'`';

            $normalized[] = ['column' => $column, 'expr' => $expr, 'values' => $values];
        }

        return $normalized;
    }

    protected function normalizeDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    protected function columnIsNumeric(string $column, array $rows): bool
    {
        $hasValue = false;

        foreach ($rows as $row) {
            $value = $row[$column] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            if (! is_numeric($value)) {
                return false;
            }

            $hasValue = true;
        }

        return $hasValue;
    }

    /**
     * @return array<string, string> tabella => alias
     */
    public function resolveCohortTableAliases(string $sql): array
    {
        $masked = $this->maskNestedSql($sql);

        // Tabelle del profilo attivo, dalla più lunga alla più corta così che
        // `pratiches_statos` sia riconosciuta prima di `pratiches`.
        $tables = DataNavigatorProfile::cohortTables();
        usort($tables, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $tableList = implode('|', array_map('preg_quote', $tables));

        preg_match_all(
            '/\b(?:from|join)\s+`?('.$tableList.')`?(?![a-z0-9_])(?:\s+(?:as\s+)?`?([a-z_][a-z0-9_]*)`?)?/i',
            $masked,
            $matches,
            PREG_SET_ORDER,
        );

        $reserved = [
            'on', 'where', 'group', 'order', 'having', 'limit', 'inner', 'left',
            'right', 'outer', 'join', 'cross', 'union', 'using', 'natural', 'straight_join',
        ];

        $aliases = [];

        foreach ($matches as $match) {
            $table = strtolower($match[1]);
            $alias = $match[2] ?? '';

            if ($alias === '' || in_array(strtolower($alias), $reserved, true)) {
                $alias = $table;
            }

            $aliases[$table] ??= $alias;
        }

        return $aliases;
    }

    protected function maskNestedSql(string $sql): string
    {
        $out = '';
        $depth = 0;
        $quote = null;
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if ($quote !== null) {
                $out .= ' ';

                if ($char === $quote && ($i === 0 || $sql[$i - 1] !== '\\')) {
                    $quote = null;
                }

                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $out .= ' ';

                continue;
            }

            if ($char === '(') {
                $depth++;
                $out .= ' ';

                continue;
            }

            if ($char === ')') {
                $depth = max(0, $depth - 1);
                $out .= ' ';

                continue;
            }

            $out .= $depth === 0 ? $char : ' ';
        }

        return $out;
    }

    protected function injectCohortPredicate(string $sql, string $predicate): string
    {
        $base = rtrim(trim($sql), "; \t\n\r\0\x0B");
        $masked = $this->maskNestedSql($base);

        $boundary = strlen($base);

        if (preg_match(
            '/\b(?:group\s+by|having|order\s+by|limit|union|window|offset)\b/i',
            $masked,
            $match,
            PREG_OFFSET_CAPTURE,
        )) {
            $boundary = $match[0][1];
        }

        $hasMainWhere = preg_match('/\bwhere\b/i', $masked, $whereMatch, PREG_OFFSET_CAPTURE)
            && $whereMatch[0][1] < $boundary;

        $clause = $hasMainWhere ? " AND ({$predicate}) " : " WHERE ({$predicate}) ";

        return substr($base, 0, $boundary).$clause.substr($base, $boundary);
    }
}
