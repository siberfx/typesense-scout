<?php

namespace Siberfx\Typesense;

use BadMethodCallException;
use Closure;
use Illuminate\Support\Facades\Config;
use Typesense\Exceptions\TypesenseClientError;
use Siberfx\Typesense\Classes\CollectionIndexCache;
use Siberfx\Typesense\Classes\TypesenseDocumentIndexResponse;
use Siberfx\Typesense\Scout\ScopedSearch;
use Siberfx\Typesense\Support\ClientSettings;
use Siberfx\Typesense\Support\ParentKeyGuard;
use Typesense\Client;
use Typesense\Collection;
use Typesense\Document;
use Typesense\Exceptions\ObjectNotFound;

/**
 * Class Typesense
 *
 * @package Siberfx\Typesense
 * @date    4/5/20
 *
 * @author  Selim Görmüş <info@siberfx.com>
 */
class Typesense
{
    /**
     * @var \Typesense\Client
     */
    private Client $client;

    /**
     * Collection handles already looked up, so each operation does not repeat
     * the "does this collection exist?" request.
     */
    private CollectionIndexCache $collectionCache;

    private ParentKeyGuard $parentKeyGuard;

    /**
     * Typesense constructor.
     *
     * @param \Typesense\Client $client
     * @param string|null       $apiKey The client's own API key. When given, it is
     *                                  refused as the parent of a scoped search key.
     * @param CollectionIndexCache|null $collectionCache Defaults to a cache without TTL.
     */
    public function __construct(Client $client, ?string $apiKey = null, ?CollectionIndexCache $collectionCache = null)
    {
        $this->client = $client;
        $this->collectionCache = $collectionCache ?? new CollectionIndexCache();
        $this->parentKeyGuard = new ParentKeyGuard($apiKey);
    }

    /**
     * @return \Typesense\Client
     */
    public function getClient(): Client
    {
        return $this->client;
    }

    /**
     * Start a search that authenticates with a scoped API key.
     *
     * The key applies only to the search returned by ScopedSearch::search();
     * no process-wide engine is changed.
     *
     * @param class-string<\Illuminate\Database\Eloquent\Model> $modelClass
     * @param string $key
     * @param bool $softDelete
     *
     * @throws \Typesense\Exceptions\ConfigError
     */
    public function scopedSearch(string $modelClass, string $key, bool $softDelete = false): ScopedSearch
    {
        $config = Config::get('scout.typesense.client-settings', []);
        $config['api_key'] = $key;

        $client = new Client(ClientSettings::prepare($config, Config::get('typesense', [])));

        return new ScopedSearch($modelClass, $client, Config::get('scout.typesense', []), $softDelete);
    }

    /**
     * @deprecated Removed behaviour: this used to replace the Scout engine for the
     *             whole process, so the key leaked into later searches.
     *
     * @throws \BadMethodCallException Always. Use Model::setScopedApiKey($key)->search(...).
     */
    public function setScopedApiKey($key): void
    {
        throw new BadMethodCallException(
            'Typesense::setScopedApiKey() was removed because it changed the search engine for the whole process. '
            . 'Use Model::setScopedApiKey($key)->search(...), which applies the key to that search only.'
        );
    }

    /**
     * @param $model
     *
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     *
     * @return \Typesense\Collection
     */
    private function getOrCreateCollectionFromModel($model): Collection
    {
        $collectionName = $model->searchableAs();
        $index = $this->client->getCollections()->{$collectionName};

        try {
            $index->retrieve();

            return $index;
        } catch (ObjectNotFound $exception) {
            $schema = $model->getCollectionSchema();

            // Create the collection under the name it was looked up by.
            if (! isset($schema['name'])) {
                $schema['name'] = $collectionName;
            }

            $this->client->getCollections()->create($schema);

            return $this->client->getCollections()->{$collectionName};
        }
    }

    /**
     * @param $model
     *
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     *
     * @return \Typesense\Collection
     */
    public function getCollectionIndex($model): Collection
    {
        return $this->collectionCache->remember(
            $model->searchableAs(),
            fn (): Collection => $this->getOrCreateCollectionFromModel($model)
        );
    }

    /**
     * Run an operation on a model's collection. If the cached collection has been
     * dropped by another process, forget it and retry once against a fresh lookup.
     *
     * @param mixed $model
     * @param Closure(Collection): mixed $operation
     *
     * @return mixed
     */
    public function withCollection($model, Closure $operation): mixed
    {
        try {
            return $operation($this->getCollectionIndex($model));
        } catch (ObjectNotFound) {
            $this->forgetCollection($model->searchableAs());

            return $operation($this->getCollectionIndex($model));
        }
    }

    /**
     * Drop a collection handle from the cache, e.g. after the collection was deleted.
     */
    public function forgetCollection(string $collectionName): void
    {
        $this->collectionCache->forget($collectionName);
    }

    /**
     * Drop every cached collection handle, e.g. after collections were
     * recreated by a deploy or a reindex in another process.
     */
    public function forgetAllCollections(): void
    {
        $this->collectionCache->forgetAll();
    }

    /**
     * @param \Typesense\Collection $collectionIndex
     * @param                       $array
     *
     * @throws \Typesense\Exceptions\ObjectNotFound
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     *
     * @return \Siberfx\Typesense\Classes\TypesenseDocumentIndexResponse
     */
    public function upsertDocument(Collection $collectionIndex, $array): TypesenseDocumentIndexResponse
    {
        return new TypesenseDocumentIndexResponse(200, true, null, $collectionIndex->getDocuments()
                                                                                   ->upsert($array));
    }

    /**
     * @param \Typesense\Collection $collectionIndex
     * @param                       $modelId
     *
     * @throws \Typesense\Exceptions\ObjectNotFound
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     *
     * @return array
     */
    public function deleteDocument(Collection $collectionIndex, $modelId): array
    {
        /**
         * @var Document $document
         */
        $document = $collectionIndex->getDocuments()[(string) $modelId];

        try {
            return $document->delete();
        } catch (ObjectNotFound) {
            // Deleting a document that is already gone is a no-op; any other
            // failure (network, auth, ...) must surface instead of leaving
            // the index silently out of sync.
            return [];
        }
    }

    /**
     * @param \Typesense\Collection $collectionIndex
     * @param array                 $query
     *
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     *
     * @return array
     */
    public function deleteDocuments(Collection $collectionIndex, array $query): array
    {
        return $collectionIndex->getDocuments()
                               ->delete($query);
    }

    /**
     * @param \Typesense\Collection $collectionIndex
     * @param                       $documents
     * @param string                $action
     *
     * @throws \JsonException
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     *
     * @return \Illuminate\Support\Collection
     */
    public function importDocuments(Collection $collectionIndex, $documents, string $action = 'upsert'): \Illuminate\Support\Collection
    {
        $importedDocuments = $collectionIndex->getDocuments()
                                             ->import($documents, ['action' => $action]);

        $result = [];
        $failures = [];
        foreach ($importedDocuments as $row => $importedDocument) {
            if (!$importedDocument['success']) {
                $failures[$row] = (string) ($importedDocument['error'] ?? 'unknown error');

                continue;
            }

            $result[] = new TypesenseDocumentIndexResponse($importedDocument['code'] ?? 0, $importedDocument['success'], $importedDocument['error'] ?? null, json_decode($importedDocument['document'] ?? '[]', true, 512, JSON_THROW_ON_ERROR));
        }

        if ($failures !== []) {
            throw new TypesenseClientError(self::importFailureMessage($failures, count($importedDocuments)));
        }

        return collect($result);
    }

    /**
     * Describe every failed row of a batch import, listing at most ten of them.
     *
     * @param array<int, string> $failures Error message keyed by row position.
     * @param int $total Number of documents in the batch.
     */
    private static function importFailureMessage(array $failures, int $total): string
    {
        $listed = array_slice($failures, 0, 10, true);

        $details = [];
        foreach ($listed as $row => $error) {
            $details[] = "row {$row}: {$error}";
        }

        $more = count($failures) - count($listed);

        return sprintf(
            'Error importing %d of %d documents: %s%s',
            count($failures),
            $total,
            implode('; ', $details),
            $more > 0 ? "; and {$more} more" : ''
        );
    }

    /**
     * @param string $collectionName
     *
     * @throws \Typesense\Exceptions\ObjectNotFound
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     *
     * @return array
     */
    public function deleteCollection(string $collectionName): array
    {
        $result = $this->client->getCollections()->{$collectionName}->delete();
        $this->forgetCollection($collectionName);

        return $result;
    }

    /**
     * @param array $searchRequests
     * @param array $commonSearchParams
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function multiSearch(array $searchRequests, array $commonSearchParams): array
    {
        return $this->client->multiSearch->perform($searchRequests, $commonSearchParams);
    }

    /**
     * Generate a Typesense scoped search API key.
     *
     * The returned key embeds the given search parameters (e.g. a `filter_by`
     * for multi-tenant isolation, or an `expires_at`) and is computed locally
     * via HMAC — no API call is made. Use the result as the `api_key` for
     * search-only clients.
     *
     * @param string $searchKey  A parent search-only API key. The client's own
     *                           (admin) key is refused.
     * @param array  $parameters Embedded search parameters, e.g.
     *                           ['filter_by' => 'company_id:42', 'expires_at' => ...].
     *
     * @return string
     * @throws \JsonException
     * @throws \InvalidArgumentException When $searchKey is the client's own key.
     */
    public function generateScopedSearchKey(string $searchKey, array $parameters): string
    {
        $this->parentKeyGuard->assertAllowed($searchKey);

        return $this->client->getKeys()->generateScopedSearchKey($searchKey, $parameters);
    }

    /**
     * Create a new Typesense API key.
     *
     * @param array $schema The key schema, e.g.
     *                      ['description' => '...', 'actions' => ['documents:search'], 'collections' => ['*']].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function createApiKey(array $schema): array
    {
        return $this->client->getKeys()->create($schema);
    }

    /**
     * Retrieve all API keys (values are not returned, only prefixes).
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveApiKeys(): array
    {
        return $this->client->getKeys()->retrieve();
    }

    /**
     * Retrieve a single API key.
     *
     * @param int $id
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveApiKey(int $id): array
    {
        return $this->client->getKeys()[$id]->retrieve();
    }

    /**
     * Delete an API key.
     *
     * @param int $id
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteApiKey(int $id): array
    {
        return $this->client->getKeys()[$id]->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Synonym Sets (server v30+)
    |
    | Global synonym sets, shared across collections through the collection's
    | `synonym_sets` field or per search via synonymSets().
    |--------------------------------------------------------------------------
    */

    /**
     * Create or update a synonym set.
     *
     * @param string $name
     * @param array  $config e.g. ['items' => [['id' => 'coat', 'synonyms' => ['coat', 'jacket']]]].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function upsertSynonymSet(string $name, array $config): array
    {
        return $this->client->getSynonymSets()->upsert($name, $config);
    }

    /**
     * Retrieve all synonym sets.
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveSynonymSets(): array
    {
        return $this->client->getSynonymSets()->retrieve();
    }

    /**
     * Retrieve a single synonym set.
     *
     * @param string $name
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveSynonymSet(string $name): array
    {
        return $this->client->getSynonymSets()[$name]->retrieve();
    }

    /**
     * Delete a synonym set.
     *
     * @param string $name
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteSynonymSet(string $name): array
    {
        return $this->client->getSynonymSets()[$name]->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Curation Sets (server v30+)
    |
    | Global curation rules (formerly per-collection overrides), shared across
    | collections through the collection's `curation_sets` field. Rules tagged
    | with `tags` are triggered per search via curationTags().
    |--------------------------------------------------------------------------
    */

    /**
     * Create or update a curation set.
     *
     * @param string $name
     * @param array  $config e.g. ['items' => [['id' => 'pin-apple', 'rule' => [...], 'includes' => [...]]]].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function upsertCurationSet(string $name, array $config): array
    {
        return $this->client->getCurationSets()->upsert($name, $config);
    }

    /**
     * Retrieve all curation sets.
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveCurationSets(): array
    {
        return $this->client->getCurationSets()->retrieve();
    }

    /**
     * Retrieve a single curation set.
     *
     * @param string $name
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveCurationSet(string $name): array
    {
        return $this->client->getCurationSets()[$name]->retrieve();
    }

    /**
     * Delete a curation set.
     *
     * @param string $name
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteCurationSet(string $name): array
    {
        return $this->client->getCurationSets()[$name]->delete();
    }

    /**
     * Create or update a single rule in a curation set.
     *
     * @param string $name
     * @param string $itemId
     * @param array  $item e.g. ['rule' => ['query' => 'apple', 'match' => 'exact'], 'includes' => [...]].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function upsertCurationSetItem(string $name, string $itemId, array $item): array
    {
        return $this->client->getCurationSets()[$name]->getItems()[$itemId]->upsert($item);
    }

    /**
     * Retrieve all rules in a curation set.
     *
     * @param string $name
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveCurationSetItems(string $name): array
    {
        return $this->client->getCurationSets()[$name]->getItems()->retrieve();
    }

    /**
     * Retrieve a single rule in a curation set.
     *
     * @param string $name
     * @param string $itemId
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveCurationSetItem(string $name, string $itemId): array
    {
        return $this->client->getCurationSets()[$name]->getItems()[$itemId]->retrieve();
    }

    /**
     * Delete a single rule from a curation set.
     *
     * @param string $name
     * @param string $itemId
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteCurationSetItem(string $name, string $itemId): array
    {
        return $this->client->getCurationSets()[$name]->getItems()[$itemId]->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Synonyms (per collection) — DEPRECATED on Typesense server v30+
    |
    | Per-collection synonyms were removed in Typesense server v30 (replaced by
    | global "synonym sets"). These methods only work against server < 30; on
    | v30+ they return 404. Use global synonym sets instead:
    | upsertSynonymSet() and friends, or TypesenseDirect::synonymSets().
    |--------------------------------------------------------------------------
    */

    /**
     * Create or update a synonym for a collection.
     *
     * @deprecated Removed in Typesense server v30; use global synonym sets
     *             (TypesenseDirect::synonymSets()). Works only on server < 30.
     *
     * @param string $collectionName
     * @param string $synonymId
     * @param array  $config e.g. ['synonyms' => ['blazer', 'coat', 'jacket']].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function upsertSynonym(string $collectionName, string $synonymId, array $config): array
    {
        return $this->client->getCollections()->{$collectionName}->getSynonyms()->upsert($synonymId, $config);
    }

    /**
     * Retrieve all synonyms for a collection.
     *
     * @deprecated Removed in Typesense server v30; use global synonym sets
     *             (TypesenseDirect::synonymSets()). Works only on server < 30.
     *
     * @param string $collectionName
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveSynonyms(string $collectionName): array
    {
        return $this->client->getCollections()->{$collectionName}->getSynonyms()->retrieve();
    }

    /**
     * Retrieve a single synonym from a collection.
     *
     * @deprecated Removed in Typesense server v30; use global synonym sets
     *             (TypesenseDirect::synonymSets()). Works only on server < 30.
     *
     * @param string $collectionName
     * @param string $synonymId
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveSynonym(string $collectionName, string $synonymId): array
    {
        return $this->client->getCollections()->{$collectionName}->getSynonyms()[$synonymId]->retrieve();
    }

    /**
     * Delete a synonym from a collection.
     *
     * @deprecated Removed in Typesense server v30; use global synonym sets
     *             (TypesenseDirect::synonymSets()). Works only on server < 30.
     *
     * @param string $collectionName
     * @param string $synonymId
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteSynonym(string $collectionName, string $synonymId): array
    {
        return $this->client->getCollections()->{$collectionName}->getSynonyms()[$synonymId]->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Overrides / Curation (per collection) — DEPRECATED on Typesense server v30+
    |
    | Per-collection overrides/curation were removed in Typesense server v30
    | (replaced by global "curation sets"). These methods only work against
    | server < 30; on v30+ they return 404. Use global curation sets instead:
    | upsertCurationSet() and friends, or TypesenseDirect::curationSets().
    |--------------------------------------------------------------------------
    */

    /**
     * Create or update a curation override for a collection.
     *
     * @deprecated Removed in Typesense server v30; use global curation sets
     *             (TypesenseDirect::curationSets()). Works only on server < 30.
     *
     * @param string $collectionName
     * @param string $overrideId
     * @param array  $config e.g. ['rule' => [...], 'includes' => [...], 'excludes' => [...]].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function upsertOverride(string $collectionName, string $overrideId, array $config): array
    {
        return $this->client->getCollections()->{$collectionName}->getOverrides()->upsert($overrideId, $config);
    }

    /**
     * Retrieve all curation overrides for a collection.
     *
     * @deprecated Removed in Typesense server v30; use global curation sets
     *             (TypesenseDirect::curationSets()). Works only on server < 30.
     *
     * @param string $collectionName
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveOverrides(string $collectionName): array
    {
        return $this->client->getCollections()->{$collectionName}->getOverrides()->retrieve();
    }

    /**
     * Retrieve a single curation override from a collection.
     *
     * @deprecated Removed in Typesense server v30; use global curation sets
     *             (TypesenseDirect::curationSets()). Works only on server < 30.
     *
     * @param string $collectionName
     * @param string $overrideId
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveOverride(string $collectionName, string $overrideId): array
    {
        return $this->client->getCollections()->{$collectionName}->getOverrides()[$overrideId]->retrieve();
    }

    /**
     * Delete a curation override from a collection.
     *
     * @deprecated Removed in Typesense server v30; use global curation sets
     *             (TypesenseDirect::curationSets()). Works only on server < 30.
     *
     * @param string $collectionName
     * @param string $overrideId
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteOverride(string $collectionName, string $overrideId): array
    {
        return $this->client->getCollections()->{$collectionName}->getOverrides()[$overrideId]->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Collection Aliases
    |--------------------------------------------------------------------------
    */

    /**
     * Create or update a collection alias.
     *
     * @param string $name
     * @param array  $mapping e.g. ['collection_name' => 'products_v2'].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function upsertAlias(string $name, array $mapping): array
    {
        return $this->client->getAliases()->upsert($name, $mapping);
    }

    /**
     * Retrieve all collection aliases.
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveAliases(): array
    {
        return $this->client->getAliases()->retrieve();
    }

    /**
     * Retrieve a single collection alias.
     *
     * @param string $name
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveAlias(string $name): array
    {
        return $this->client->getAliases()[$name]->retrieve();
    }

    /**
     * Delete a collection alias.
     *
     * @param string $name
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteAlias(string $name): array
    {
        return $this->client->getAliases()[$name]->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Analytics Rules
    |--------------------------------------------------------------------------
    */

    /**
     * Create or update an analytics rule.
     *
     * @param string $ruleName
     * @param array  $params v30 rule, e.g. ['type' => 'popular_queries',
     *                       'collection' => 'products', 'event_type' => 'search',
     *                       'params' => [...]].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function upsertAnalyticsRule(string $ruleName, array $params): array
    {
        // v30 has no rules()->upsert(): PUT /analytics/rules/{name} upserts.
        return $this->client->getAnalytics()->rules()[$ruleName]->update($params);
    }

    /**
     * Retrieve all analytics rules.
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveAnalyticsRules(): array
    {
        return $this->client->getAnalytics()->rules()->retrieve();
    }

    /**
     * Retrieve a single analytics rule.
     *
     * @param string $ruleName
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveAnalyticsRule(string $ruleName): array
    {
        return $this->client->getAnalytics()->rules()[$ruleName]->retrieve();
    }

    /**
     * Delete an analytics rule.
     *
     * @param string $ruleName
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteAnalyticsRule(string $ruleName): array
    {
        return $this->client->getAnalytics()->rules()[$ruleName]->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Analytics Events
    |--------------------------------------------------------------------------
    */

    /**
     * Send an analytics event (click, conversion, visit, ...).
     *
     * @param array $event e.g. ['name' => 'product_clicks', 'event_type' => 'click', 'data' => [...]].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function createAnalyticsEvent(array $event): array
    {
        return $this->client->getAnalytics()->events()->create($event);
    }

    /**
     * Retrieve analytics events for a user.
     *
     * @param array $params e.g. ['user_id' => 'u1', 'name' => 'product_clicks', 'n' => 10].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveAnalyticsEvents(array $params): array
    {
        return $this->client->getAnalytics()->events()->retrieve($params);
    }

    /*
    |--------------------------------------------------------------------------
    | Search Presets
    |--------------------------------------------------------------------------
    */

    /**
     * Create or update a search preset.
     *
     * @param string $presetName
     * @param array  $presetsData e.g. ['value' => ['query_by' => 'name', 'sort_by' => '_text_match:desc']].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function upsertPreset(string $presetName, array $presetsData): array
    {
        return $this->client->getPresets()->upsert($presetName, $presetsData);
    }

    /**
     * Retrieve all search presets.
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrievePresets(): array
    {
        return $this->client->getPresets()->retrieve();
    }

    /**
     * Retrieve a single search preset.
     *
     * @param string $presetName
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrievePreset(string $presetName): array
    {
        return $this->client->getPresets()[$presetName]->retrieve();
    }

    /**
     * Delete a search preset.
     *
     * @param string $presetName
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deletePreset(string $presetName): array
    {
        return $this->client->getPresets()[$presetName]->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Stopwords
    |--------------------------------------------------------------------------
    */

    /**
     * Create or update a stopwords set.
     *
     * @param string $name
     * @param array  $config e.g. ['stopwords' => ['a', 'the'], 'locale' => 'en'].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function upsertStopword(string $name, array $config): array
    {
        return $this->client->getStopwords()->put(array_merge($config, ['name' => $name]));
    }

    /**
     * Retrieve all stopwords sets.
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveStopwords(): array
    {
        return $this->client->getStopwords()->getAll();
    }

    /**
     * Retrieve a single stopwords set.
     *
     * @param string $name
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveStopword(string $name): array
    {
        return $this->client->getStopwords()->get($name);
    }

    /**
     * Delete a stopwords set.
     *
     * @param string $name
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteStopword(string $name): array
    {
        return $this->client->getStopwords()->delete($name);
    }

    /*
    |--------------------------------------------------------------------------
    | Stemming Dictionaries
    |--------------------------------------------------------------------------
    */

    /**
     * Create or update a stemming dictionary.
     *
     * @param string $id
     * @param array  $wordRootCombinations e.g. [['word' => 'people', 'root' => 'person']].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function upsertStemmingDictionary(string $id, array $wordRootCombinations): array
    {
        return $this->client->getStemming()->dictionaries()->upsert($id, $wordRootCombinations);
    }

    /**
     * Retrieve all stemming dictionaries.
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveStemmingDictionaries(): array
    {
        return $this->client->getStemming()->dictionaries()->retrieve();
    }

    /**
     * Retrieve a single stemming dictionary.
     *
     * @param string $id
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveStemmingDictionary(string $id): array
    {
        return $this->client->getStemming()->dictionaries()[$id]->retrieve();
    }

    /*
    |--------------------------------------------------------------------------
    | Conversation Models (RAG)
    |--------------------------------------------------------------------------
    */

    /**
     * Create a conversation model (used for conversational / RAG search).
     *
     * @param array $params e.g. ['model_name' => 'openai/gpt-3.5-turbo', 'api_key' => '...', 'history_collection' => '...'].
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function createConversationModel(array $params): array
    {
        return $this->client->getConversations()->getModels()->create($params);
    }

    /**
     * Retrieve all conversation models.
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveConversationModels(): array
    {
        return $this->client->getConversations()->getModels()->retrieve();
    }

    /**
     * Retrieve a single conversation model.
     *
     * @param string $id
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveConversationModel(string $id): array
    {
        return $this->client->getConversations()->getModels()[$id]->retrieve();
    }

    /**
     * Update a conversation model.
     *
     * @param string $id
     * @param array  $params
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function updateConversationModel(string $id, array $params): array
    {
        return $this->client->getConversations()->getModels()[$id]->update($params);
    }

    /**
     * Delete a conversation model.
     *
     * @param string $id
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteConversationModel(string $id): array
    {
        return $this->client->getConversations()->getModels()[$id]->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Natural Language Search Models
    |--------------------------------------------------------------------------
    */

    /**
     * Create a natural language search model.
     *
     * @param array $params
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function createNLSearchModel(array $params): array
    {
        return $this->client->getNLSearchModels()->create($params);
    }

    /**
     * Retrieve all natural language search models.
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveNLSearchModels(): array
    {
        return $this->client->getNLSearchModels()->retrieve();
    }

    /**
     * Retrieve a single natural language search model.
     *
     * @param string $id
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function retrieveNLSearchModel(string $id): array
    {
        return $this->client->getNLSearchModels()[$id]->retrieve();
    }

    /**
     * Update a natural language search model.
     *
     * @param string $id
     * @param array  $params
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function updateNLSearchModel(string $id, array $params): array
    {
        return $this->client->getNLSearchModels()[$id]->update($params);
    }

    /**
     * Delete a natural language search model.
     *
     * @param string $id
     *
     * @return array
     * @throws \Typesense\Exceptions\TypesenseClientError
     * @throws \Http\Client\Exception
     */
    public function deleteNLSearchModel(string $id): array
    {
        return $this->client->getNLSearchModels()[$id]->delete();
    }
}
