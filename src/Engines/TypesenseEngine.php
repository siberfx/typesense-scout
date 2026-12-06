<?php

namespace Siberfx\Typesense\Engines;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Laravel\Scout\Builder;
use Laravel\Scout\Contracts\SupportsSemanticSearch;
use Laravel\Scout\Engines\Engine;
use Laravel\Scout\Exceptions\ScoutException;
use Siberfx\Typesense\Engines\Filters\FilterBuilder;
use Siberfx\Typesense\Engines\Semantic\EmbeddingSettings;
use Siberfx\Typesense\Engines\Semantic\SemanticQueryBuilder;
use Siberfx\Typesense\Support\MultiSearchErrors;
use Siberfx\Typesense\Support\SearchAuditor;
use Siberfx\Typesense\Typesense;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Exceptions\TypesenseClientError;

/**
 * Class TypesenseEngine.
 *
 * @date    4/5/20
 *
 * @author  Selim Görmüş <info@siberfx.com>
 */
class TypesenseEngine extends Engine implements SupportsSemanticSearch
{
    /**
     * Maximum number of document ids sent in one delete-by-filter request.
     */
    public const DELETE_BATCH_SIZE = 100;

    private Typesense $typesense;

    /**
     * The `scout.typesense` configuration (used for `model-settings`).
     */
    private array $config = [];

    /**
     * Records each search when `typesense.audit.enabled` is on.
     */
    private ?SearchAuditor $auditor = null;

    /**
     * TypesenseEngine constructor.
     *
     * @param  array  $config  The `scout.typesense` configuration.
     */
    public function __construct(Typesense $typesense, array $config = [], ?SearchAuditor $auditor = null)
    {
        $this->typesense = $typesense;
        $this->config = $config;
        $this->auditor = $auditor;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, Model>|Model[]  $models
     *
     * @throws \Http\Client\Exception
     * @throws \JsonException
     * @throws TypesenseClientError
     *
     * @noinspection NotOptimalIfConditionsInspection
     */
    public function update($models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        if ($this->usesSoftDelete($models->first())) {
            if (Config::get('scout.soft_delete', false)) {
                $models->each->pushSoftDeleteMetadata();
            } else {
                // Trashed models must not be (re-)indexed when soft-deleted
                // records are excluded from the index; decide per model, not
                // from the first model of the batch.
                $models = $models->filter(static fn ($model) => is_null($model->getAttribute('deleted_at')))->values();
            }
        }

        $records = $models->map(static fn ($model) => ['model' => $model, 'document' => $model->toSearchableArray()])
            ->filter(static fn (array $record) => ! empty($record['document']))
            ->values()
            ->all();

        if ($records === []) {
            return;
        }

        $settings = $this->embeddings()->has($models->first())
            ? $this->embeddings()->settings($models->first())
            : null;

        $documents = $settings !== null && ! $this->embeddings()->usesNative($settings)
            ? $this->addEmbeddingsToDocuments($records, $settings)
            : array_column($records, 'document');

        $this->typesense->withCollection(
            $models->first(),
            fn ($collection) => $this->typesense->importDocuments($collection, $documents)
        );
    }

    private function filterBuilder(): FilterBuilder
    {
        // Escaping is on unless explicitly disabled: Laravel Scout's own published
        // config/scout.php has no escape_filter_values key, and request input
        // must not be able to rewrite filter_by.
        return new FilterBuilder((bool) ($this->config['escape_filter_values'] ?? true));
    }

    private function embeddings(): EmbeddingSettings
    {
        return new EmbeddingSettings($this->config);
    }

    private function semanticQueries(): SemanticQueryBuilder
    {
        return new SemanticQueryBuilder(
            $this->embeddings(),
            fn (array $inputs, array $settings): array => $this->generateEmbeddings($inputs, $settings)
        );
    }

    protected function filters(Builder $builder): string
    {
        return $this->filterBuilder()->build($builder);
    }

    public function parseFilterValue(array|string|bool|int|float $value): array|string|bool|int|float
    {
        return $this->filterBuilder()->parseFilterValue($value);
    }

    public static function escapeFilterValue(string|int|float|bool $value): string
    {
        return FilterBuilder::escapeFilterValue($value);
    }

    public function parseWhereFilter(array|string $value, string $key, string $operator = '='): string
    {
        return $this->filterBuilder()->parseWhereFilter($value, $key, $operator);
    }

    public function parseWhereInFilter(array $value, string $key): string
    {
        return $this->filterBuilder()->parseWhereInFilter($value, $key);
    }

    public function parseWhereNotInFilter(array $value, string $key): string
    {
        return $this->filterBuilder()->parseWhereNotInFilter($value, $key);
    }

    protected function embeddingSettings($model): array
    {
        return $this->embeddings()->settings($model);
    }

    /**
     * Add generated (or precomputed) embeddings to the documents being indexed.
     *
     * Each model's toSearchableEmbedding() returns either the text to embed,
     * which is sent to the Laravel AI SDK in batches of 100, or a ready-made
     * embedding array, which is used as-is.
     *
     * @param  array  $records  List of ['model' => Model, 'document' => array].
     * @param  array  $settings  Validated embedding settings.
     */
    protected function addEmbeddingsToDocuments(array $records, array $settings): array
    {
        $documents = [];

        foreach (array_chunk($records, 100) as $batch) {
            $inputs = [];
            $vectors = [];

            foreach ($batch as $index => $record) {
                if (! method_exists($record['model'], 'toSearchableEmbedding')) {
                    throw new ScoutException('Searchable models using generated embeddings must define a [toSearchableEmbedding] method.');
                }

                $input = $record['model']->toSearchableEmbedding();

                if (is_array($input)) {
                    $vectors[$index] = $input;

                    continue;
                }

                if (! is_string($input) || trim($input) === '') {
                    throw new ScoutException('The [toSearchableEmbedding] method must return a non-empty string or an embedding array.');
                }

                $inputs[$index] = $input;
            }

            if ($inputs !== []) {
                $generated = $this->generateEmbeddings(array_values($inputs), $settings);

                foreach (array_keys($inputs) as $position => $index) {
                    $vectors[$index] = $generated[$position];
                }
            }

            foreach ($batch as $index => $record) {
                $documents[] = array_merge($record['document'], [$settings['attribute'] => $vectors[$index]]);
            }
        }

        return $documents;
    }

    /**
     * Remove the models' documents from the index.
     *
     * Documents are deleted by an `id` filter, in batches of
     * DELETE_BATCH_SIZE ids, so removing many models takes a few requests
     * rather than one per model. Ids that are not indexed are ignored.
     *
     * @param  \Illuminate\Database\Eloquent\Collection  $models
     *
     * @throws \Http\Client\Exception
     * @throws TypesenseClientError
     */
    public function delete($models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        // The document id is the Scout key (see TypesenseDocument), not the primary key.
        $ids = $models->map(static fn ($model) => (string) $model->getScoutKey())
            ->unique()
            ->values()
            ->all();

        $this->typesense->withCollection($models->first(), function ($collection) use ($ids) {
            foreach (array_chunk($ids, self::DELETE_BATCH_SIZE) as $batch) {
                $this->typesense->deleteDocuments($collection, ['filter_by' => self::idFilter($batch)]);
            }
        });
    }

    /**
     * Build an `id:[...]` filter. Each id is backtick-quoted, so ids holding
     * commas, spaces or filter syntax cannot change the filter.
     *
     * @param  array<int, string>  $ids
     */
    private static function idFilter(array $ids): string
    {
        return 'id:['.implode(',', array_map(FilterBuilder::escapeFilterValue(...), $ids)).']';
    }

    /**
     * @throws \Http\Client\Exception
     * @throws TypesenseClientError
     */
    public function search(Builder $builder): mixed
    {
        return $this->audited($builder, $this->filterSearchParams($this->buildSearchParams($builder, 1, $builder->limit)));
    }

    /**
     * @param  int  $perPage
     * @param  int  $page
     *
     * @throws \Http\Client\Exception
     * @throws TypesenseClientError
     */
    public function paginate(Builder $builder, $perPage, $page): mixed
    {
        return $this->audited($builder, $this->filterSearchParams($this->buildSearchParams($builder, $page, $perPage)));
    }

    /**
     * Run the search and, when search auditing is enabled, record it.
     */
    private function audited(Builder $builder, array $params): mixed
    {
        if ($this->auditor === null) {
            return $this->performSearch($builder, $params);
        }

        $started = microtime(true);
        $results = $this->performSearch($builder, $params);

        $this->auditor->record(
            $builder->index ?: $builder->model->searchableAs(),
            $params,
            $results,
            (microtime(true) - $started) * 1000,
        );

        return $results;
    }

    /**
     * Drop unset (null/empty-string) parameters before sending the search.
     *
     * A bare array_filter() would also strip legitimate falsy values: boolean
     * options set to false (enable_overrides, prioritize_exact_match, ...)
     * would silently revert to the server defaults, and an empty `q` (a
     * filter-only search) would be dropped entirely even though Typesense
     * requires the parameter.
     */
    private function filterSearchParams(array $params): array
    {
        return array_filter(
            $params,
            static fn ($value, string $key): bool => $key === 'q' || ($value !== null && $value !== ''),
            ARRAY_FILTER_USE_BOTH
        );
    }

    private function buildSearchParams(Builder $builder, int $page, ?int $perPage): array
    {
        $searchOptions = SearchOptions::for($builder);

        $params = [
            'q' => $builder->query,
            'query_by' => implode(',', $builder->model->typesenseQueryBy()),
            'filter_by' => $this->filters($builder),
            'per_page' => $perPage,
            'page' => $page,
            'highlight_start_tag' => $searchOptions->startTag,
            'highlight_end_tag' => $searchOptions->endTag,
            'snippet_threshold' => $searchOptions->snippetThreshold,
            'exhaustive_search' => $searchOptions->exhaustiveSearch,
            'use_cache' => $searchOptions->useCache,
            'cache_ttl' => $searchOptions->cacheTtl,
            'prioritize_exact_match' => $searchOptions->prioritizeExactMatch,
            'enable_overrides' => $searchOptions->enableOverrides,
            'highlight_affix_num_tokens' => $searchOptions->highlightAffixNumTokens,
            'infix' => $searchOptions->infix,
        ];

        if ($searchOptions->limitHits > 0) {
            $params['limit_hits'] = $searchOptions->limitHits;
        }

        if (! empty($searchOptions->groupBy)) {
            $params['group_by'] = implode(',', $searchOptions->groupBy);
            $params['group_limit'] = $searchOptions->groupByLimit;
        }

        if (! empty($searchOptions->facetBy)) {
            $params['facet_by'] = implode(',', $searchOptions->facetBy);
            $params['max_facet_values'] = $searchOptions->maxFacetValues;
        }

        if (! empty($searchOptions->facetQuery)) {
            $params['facet_query'] = $searchOptions->facetQuery;
        }

        if (! empty($searchOptions->includeFields)) {
            $params['include_fields'] = implode(',', $searchOptions->includeFields);
        }

        if (! empty($searchOptions->excludeFields)) {
            $params['exclude_fields'] = implode(',', $searchOptions->excludeFields);
        }

        if (! empty($searchOptions->highlightFields)) {
            $params['highlight_fields'] = implode(',', $searchOptions->highlightFields);
        }

        if (! empty($searchOptions->highlightFullFields)) {
            $params['highlight_full_fields'] = implode(',', $searchOptions->highlightFullFields);
        }

        if (! empty($searchOptions->pinnedHits)) {
            $params['pinned_hits'] = implode(',', $searchOptions->pinnedHits);
        }

        if (! empty($searchOptions->hiddenHits)) {
            $params['hidden_hits'] = implode(',', $searchOptions->hiddenHits);
        }

        if (! empty($searchOptions->locationOrderBy)) {
            $params['sort_by'] = $this->parseOrderByLocation(...$searchOptions->locationOrderBy);
        }

        if (! empty($builder->orders)) {
            if (! empty($params['sort_by'])) {
                $params['sort_by'] .= ',';
            } else {
                $params['sort_by'] = '';
            }
            $params['sort_by'] .= $this->parseOrderBy($builder->orders);
        }

        if (! empty($searchOptions->prefix)) {
            $params['prefix'] = $searchOptions->prefix;
        }

        if (! empty($searchOptions->vectorQuery)) {
            $params['vector_query'] = $searchOptions->vectorQuery;
        }

        if (! empty($searchOptions->synonymSets)) {
            $params['synonym_sets'] = implode(',', $searchOptions->synonymSets);
        }

        if (! empty($searchOptions->curationTags)) {
            $params['curation_tags'] = implode(',', $searchOptions->curationTags);
        }

        if ($searchOptions->diversityLambda !== null) {
            $params['diversity_lambda'] = $searchOptions->diversityLambda;
        }

        if ($searchOptions->groupMaxCandidates !== null) {
            $params['group_max_candidates'] = $searchOptions->groupMaxCandidates;
        }

        // Scout's options() passes any other Typesense search parameter
        // through; `vector` is Scout's precomputed embedding, not a parameter.
        $params = array_merge($params, array_diff_key($builder->options, ['vector' => true]));

        return $this->semanticQueries()->apply($builder, $params, $searchOptions);
    }

    /**
     * Generate embeddings through the optional Laravel AI SDK (laravel/ai).
     */
    protected function generateEmbeddings(array $inputs, array $settings): array
    {
        $embeddingsClass = 'Laravel\\Ai\\Embeddings';

        if (! class_exists($embeddingsClass)) {
            throw new ScoutException(
                'Generating embeddings with the [laravel-ai] driver requires the Laravel AI SDK: run `composer require laravel/ai`. '
                .'Alternatively return precomputed vectors from toSearchableEmbedding() or use the [typesense] driver.'
            );
        }

        $response = $embeddingsClass::for(array_values($inputs))
            ->dimensions($settings['dimensions'])
            ->cache()
            ->generate($settings['provider'] ?? null, $settings['model'] ?? null);

        $embeddings = $response->embeddings;

        if (! is_array($embeddings) || count($embeddings) !== count($inputs)) {
            throw new ScoutException('Laravel AI returned an unexpected number of embeddings.');
        }

        return $embeddings;
    }

    /**
     * Parse location order by for sort_by.
     *
     *
     * @noinspection PhpPureAttributeCanBeAddedInspection
     */
    private function parseOrderByLocation(string $column, float $lat, float $lng, string $direction = 'asc'): string
    {
        $direction = Str::lower($direction) === 'asc' ? 'asc' : 'desc';
        $str = $column.'('.$lat.', '.$lng.')';

        return $str.':'.$direction;
    }

    /**
     * Parse sort_by fields.
     */
    private function parseOrderBy(array $orders): string
    {
        $sortByArr = [];
        foreach ($orders as $order) {
            $sortByArr[] = $order['column'].':'.$order['direction'];
        }

        return implode(',', $sortByArr);
    }

    /**
     * @throws \Http\Client\Exception
     * @throws TypesenseClientError
     */
    protected function performSearch(Builder $builder, array $options = []): mixed
    {
        $searchOptions = SearchOptions::for($builder);

        if ($builder->callback) {
            $documents = $this->typesense->withCollection(
                $builder->model,
                static fn ($collection) => $collection->getDocuments()
            );

            return call_user_func($builder->callback, $documents, $builder->query, $options);
        }

        if ($searchOptions->optionsMulti) {
            return $this->typesense->multiSearch(...$this->moveVectorQueryIntoSearches($searchOptions->optionsMulti, $options));
        }

        if (! isset($options['vector_query'])) {
            return $this->typesense->withCollection(
                $builder->model,
                static fn ($collection) => $collection->getDocuments()->search($options)
            );
        }

        // Vector queries go through multi-search, which needs no handle, but the
        // collection is still ensured to exist, as a plain search does.
        $this->typesense->withCollection($builder->model, static fn ($collection) => $collection);

        // A serialized embedding easily exceeds Typesense's query string
        // length limit on a GET search, so vector queries are sent in the
        // POST body of a single-entry multi-search instead.
        $results = $this->typesense->multiSearch([
            'searches' => [
                array_merge($options, ['collection' => $builder->model->searchableAs()]),
            ],
        ], []);

        $result = $results['results'][0] ?? [];

        if (isset($result['error'])) {
            throw MultiSearchErrors::exceptionFor($result);
        }

        return $result;
    }

    /**
     * Move a common `vector_query` out of the multi-search query string and
     * into each search body (unless a search defines its own), for the same
     * query-string length reason as single vector searches.
     *
     *
     * @return array{0: array, 1: array}
     */
    private function moveVectorQueryIntoSearches(array $searches, array $commonParams): array
    {
        if (isset($commonParams['vector_query'])) {
            $searches = array_map(
                static fn (array $search): array => $search + ['vector_query' => $commonParams['vector_query']],
                $searches
            );

            unset($commonParams['vector_query']);
        }

        return [['searches' => $searches], $commonParams];
    }

    /**
     * @param  mixed  $results
     */
    public function mapIds($results): Collection
    {
        return collect($this->extractHitIds($results));
    }

    /**
     * Extract the matched document ids from a search response, transparently
     * handling grouped (`group_by`) responses, whose hits live under
     * `grouped_hits` instead of `hits`.
     *
     * @param  mixed  $results
     */
    private function extractHitIds($results): array
    {
        $grouped = ! empty($results['grouped_hits'] ?? null);

        return collect($grouped ? $results['grouped_hits'] : ($results['hits'] ?? []))
            ->pluck($grouped ? 'hits.0.document.id' : 'document.id')
            ->values()
            ->all();
    }

    /**
     * @param  mixed  $results
     * @param  Model  $model
     */
    public function map(Builder $builder, $results, $model): \Illuminate\Database\Eloquent\Collection
    {
        if ($this->getTotalCount($results) === 0) {
            return $model->newCollection();
        }

        $objectIds = $this->extractHitIds($results);

        $objectIdPositions = array_flip($objectIds);

        return $model->getScoutModelsByIds($builder, $objectIds)
            ->filter(static function ($model) use ($objectIdPositions) {
                return isset($objectIdPositions[$model->getScoutKey()]);
            })
            ->sortBy(static function ($model) use ($objectIdPositions) {
                return $objectIdPositions[$model->getScoutKey()];
            })
            ->values();
    }

    /**
     * {@inheritDoc}
     */
    public function getTotalCount($results): int
    {
        return (int) ($results['found'] ?? 0);
    }

    /**
     * Drop the model's collection. A collection that does not exist counts as
     * already flushed: it is not created first just to be deleted.
     *
     * @param  Model  $model
     *
     * @throws \Http\Client\Exception
     * @throws TypesenseClientError
     */
    public function flush($model): void
    {
        $name = $model->searchableAs();

        try {
            $this->typesense->deleteCollection($name);
        } catch (ObjectNotFound) {
            $this->typesense->forgetCollection($name);
        }
    }

    protected function usesSoftDelete($model): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($model), true);
    }

    /**
     * @param  mixed  $results
     * @param  Model  $model
     */
    public function lazyMap(Builder $builder, $results, $model): LazyCollection
    {
        if ($this->getTotalCount($results) === 0) {
            return LazyCollection::make($model->newCollection());
        }

        $objectIds = $this->extractHitIds($results);

        $objectIdPositions = array_flip($objectIds);

        return $model->queryScoutModelsByIds($builder, $objectIds)
            ->cursor()
            ->filter(static function ($model) use ($objectIdPositions) {
                return isset($objectIdPositions[$model->getScoutKey()]);
            })
            ->sortBy(static function ($model) use ($objectIdPositions) {
                return $objectIdPositions[$model->getScoutKey()];
            })
            ->values();
    }

    /**
     * @param  string  $name
     *
     * @throws Exception
     */
    public function createIndex($name, array $options = []): void
    {
        throw new Exception('Typesense indexes are created automatically upon adding objects.');
    }

    /**
     * @param  string  $name
     *
     * @throws TypesenseClientError
     * @throws \Http\Client\Exception
     * @throws ObjectNotFound
     */
    public function deleteIndex($name): array
    {
        return $this->typesense->deleteCollection($name);
    }
}
