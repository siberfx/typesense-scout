# Changelog

All notable changes to `siberfx/typesense-scout` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [2.0.0] - 2026-12-20

Major release: PHP 8.3 is dropped and the Laravel and Guzzle floors move to patched versions.

### Breaking
- **PHP 8.3 is no longer supported.** `composer.json` requires `php ^8.4`. CI tests PHP 8.4 and 8.5.
  Stay on `1.13.x` if you must run PHP 8.3.
- **Laravel floors raised:** `illuminate/*` requires `^12.77|^13.48` (was `^12.69|^13.30`).
  Apps on earlier patch releases must update Laravel first.
- **Guzzle floor raised:** `guzzlehttp/guzzle` requires `^7.19.1|^8.8.1` (was `^7.8|^8.0`).
- `php-http/client-common` requires `^2.7.4` (was `^2.7.2`).

### Changed
- Dev dependencies are current; `composer audit` reports no advisories.
- `SearchResult::facet()` uses `array_find()` (PHP 8.4).

### Not yet supported
- **PHP 8.6.** The only paratest release that allows it requires PHPUnit 13.5.x, which has an open
  security advisory, so it cannot be resolved securely yet.

## [1.13.0] - 2026-12-06

Security and stability release. Upgrade notes: see **Security** — filter values are now
escaped when your `config/scout.php` has no `escape_filter_values` key, and scoped keys
can no longer be signed with the client's own key.

### Security
- `where()` / `whereIn()` / `whereNotIn()` values are escaped unless
  `scout.typesense.escape_filter_values` is explicitly `false`. Before, the engine fell back
  to **no escaping** when the key was missing, which is the case for every app using
  Laravel Scout's own published `config/scout.php`. Request input such as
  `a || tenant_id:=8` could then rewrite `filter_by`.
- `generateScopedSearchKey()` and `browserCredentials()` (Scout facade, `HasScopedApiKey`
  and standalone connections) refuse the client's own API key as the parent key and throw
  an `InvalidArgumentException`. A scoped key inherits every permission of its parent, so
  one signed with the admin key grants admin access once it reaches a browser. Only a
  SHA-256 hash of the client key is kept for the comparison.
- `api_key_file` (`TYPESENSE_API_KEY_FILE`) reads the API key from a file, for example a
  Docker or Kubernetes secret, when the client is built. `php artisan config:cache` then
  stores only the path, not the key. `api_key` wins when both are set. Available on the
  Scout client settings and on every standalone connection.
- `Typesense` and `TypesenseConnection` refuse to be serialized (into a cache, queued job or
  session), and `var_dump()` / `dd()` show only the class names of the objects they hold,
  so the client's API key does not leak.

### Added
- HTTP 429 handling: a rate-limited request is retried after the server's `Retry-After`
  (header, or `retry_after` in the body), up to `typesense.rate_limit.max_retries` (2)
  times. If the server asks for longer than `max_wait_seconds` (5), the error is raised at
  once instead of blocking the worker. Turn it off with `TYPESENSE_RETRY_RATE_LIMITED=false`.
- Request logging to a dedicated channel (`typesense.logging`, `TYPESENSE_LOG_ENABLED`,
  `TYPESENSE_LOG_CHANNEL`): method, path, status, duration and retries per request. Failed
  requests log as `warning` (4xx) or `error` (5xx / network). Headers (which carry the key),
  query strings and bodies are never logged.
- `php artisan typesense:check [--connection=name]` checks the configuration, `/health`, that
  the server accepts the key, timeouts, filter escaping and where the key comes from. It
  exits with 1 when a check fails, for deploy pipelines and monitors.
- `typesense.collection_cache_ttl` (`TYPESENSE_COLLECTION_CACHE_TTL`) makes long-running
  workers look collections up again after the given number of seconds.
  `Typesense::forgetAllCollections()` clears the cache by hand.
- `multiSearchStrict()` on the `Typesense` facade and on standalone connections throws the
  matching exception (e.g. `ObjectNotFound`, message "Search #1 failed: ...") when any search
  in the batch failed, instead of returning its error entry among the results.
- `TypesenseDirect::searchResult()` returns a read-only `SearchResult` with `found`, `outOf`,
  `page`, `searchTimeMs`, `documents()`, `ids()`, `facet($field)` and `isEmpty()`. Array access
  still reads the raw response.
- `importChunked()` takes an `onProgress` callback, called after each chunk with
  `processed` / `imported` / `failed`, and a `skip` count to resume an interrupted import. The
  result gains a `processed` key, and error `row` numbers stay positions in the full source.
- Opt-in search audit log (`typesense.audit`, `TYPESENSE_AUDIT_ENABLED`,
  `TYPESENSE_AUDIT_CHANNEL`): one entry per Scout search with the collection, `q`,
  `query_by`, `filter_by`, page, result count, user id and duration.
- `request_timeout_seconds` (`TYPESENSE_REQUEST_TIMEOUT_SECONDS`, default 60) limits a whole
  request.
- README: production checklist, and a pointer to the official Typesense OpenAPI spec for
  contract testing.
- Laravel Pint (`pint.json`, Laravel preset), `composer lint`, `composer lint:fix`,
  `composer check`, and a CI lint job.

### Changed
- Timeouts are applied. `typesense-php` never reads `connection_timeout_seconds`, and the
  Guzzle client it discovers has no timeout, so a hung node could block a PHP worker
  forever. Every client the package builds now uses `connection_timeout_seconds` (default 2)
  as the connect timeout and `request_timeout_seconds` (default 60) for the whole request.
  An HTTP client you pass as `client` in the settings is used as-is.
- Client settings are validated when the client is built, not at boot. A missing key,
  invalid node host/port/protocol or non-positive timeout throws
  `Typesense\Exceptions\ConfigError` with a message that names the setting.
- Guzzle 7.8+ and 8 are supported. `guzzlehttp/guzzle` (`^7.8|^8.0`) is required directly,
  and `php-http/guzzle7-adapter` is no longer required (Guzzle is PSR-18 itself). So that a
  `Typesense\Client` built without the package's settings still finds Guzzle as its PSR-18
  client, `php-http/discovery` (`^1.19`) and `php-http/client-common` (`^2.7.2`) are now
  required directly.
- `illuminate/console` is now a direct requirement (for `typesense:check`).
- A missing `laravel/ai` explains how to fix it (`composer require laravel/ai`, precomputed
  vectors, or the `typesense` driver).
- The code base follows the Pint Laravel preset.

### Fixed
- The engine reads `scout.soft_delete` through the `Config` facade instead of the global
  `config()` helper. Soft-delete filtering of a mixed batch (trashed and active models) is
  now covered by tests.

## [1.12.0] - 2026-11-26

### Added
- `TypesenseDirect::swapAlias($alias, $collection, dropPrevious: false)` points an alias at
  another collection and returns the collection it pointed to before (null for a new
  alias). With `dropPrevious: true` it also deletes that previous collection, so a reindex
  into a fresh collection can switch over without downtime. It never deletes the
  collection the alias now points to.
- `TypesenseDirect::aliasTarget($alias)` returns the collection an alias points to, or null
  when the alias does not exist.
- `TypesenseDirect::truncateCollection($name)` deletes every document but keeps the schema
  (server v28+) and returns the number deleted.
- `documents($c)->updateByFilter($fields, $filterBy)` partially updates every matching
  document and returns the number updated.
- `documents($c)->importChunked($documents, $action, $chunkSize = 100)` imports any iterable
  (generators, lazy collections) one chunk per request, so the source never has to sit in
  memory. Failed rows do not stop the import. It returns
  `['imported' => int, 'failed' => int, 'errors' => [...]]`, where each error holds the
  row's position in the source, the HTTP code and the message. At most 100 errors are
  listed (`DocumentActions::IMPORT_ERROR_LIMIT`); `failed` counts all of them.
- `TypesenseDirect::browserCredentials($searchKey, $parameters, $ttlSeconds = 3600)` returns a
  scoped search key together with the host, port, protocol and path a frontend should send
  it to, plus its `expires_at`. Pass `null` as the TTL to keep an `expires_at` you set in
  `$parameters`.
- A `public` block on each standalone connection (`TYPESENSE_PUBLIC_HOST`, `_PORT`,
  `_PROTOCOL`, `_PATH`) sets the host `browserCredentials()` reports. When no public host is
  set, it uses the connection's first node. Missing port and protocol values are taken
  from that node. The block is not passed to the Typesense client.

## [1.11.0] - 2026-11-22

### Changed
- Removing models from the index (`unsearchable()`, deleting a searchable model) deletes
  their documents by an `id:[...]` filter, at most 100 ids per request
  (`TypesenseEngine::DELETE_BATCH_SIZE`), instead of sending one request per model. Ids are
  backtick-quoted, so ids that hold commas or filter syntax are matched literally. Ids
  that are not indexed are still ignored.
- The `count()` builder method searches with `per_page` 0, so it reads only the total
  and fetches no hits. The builder's own limit is unchanged afterwards.
- The Scout engine uses the `Typesense` singleton from the container, so it shares one
  client and one collection cache with the `Typesense` facade. Before, it built its own,
  and the facade could not clear the engine's cached collections.

### Fixed
- `flush()` (and `scout:flush`) no longer creates a missing collection only to delete it.
  It deletes the collection directly and treats a missing collection as already flushed.

## [1.10.11] - 2026-11-10

### Changed
- The test suite is written in Pest. `composer test` and `composer test:integration` run it,
  and CI runs `vendor/bin/pest`. Test behaviour and coverage are unchanged: 146 unit tests
  and 19 integration tests (the integration tests skip when no server is reachable).
- The integration tests share a connection trait (`IntegrationServer`) in place of the old
  base class.
- Pest 4.7 is a dev dependency (`pestphp/pest-plugin` is allowed in `config.allow-plugins`).

## [1.10.10] - 2026-11-10

### Changed
- `TypesenseEngine` is split into focused classes: `Engines\Filters\FilterBuilder` (the
  `filter_by` string), `Engines\Semantic\EmbeddingSettings` (reading and validating
  embedding settings) and `Engines\Semantic\SemanticQueryBuilder` (hybrid, semantic and
  nearest-neighbour query parameters). The engine keeps its public methods (`filters`,
  `parseWhereFilter`, `escapeFilterValue`, ...) as delegates, so nothing changes for callers.

## [1.10.9] - 2026-11-10

### Changed
- Per-query search options (`groupBy`, `facetBy`, `vectorQuery`, `nearestNeighbors`,
  `searchMulti`, highlight and cache settings, v30 options, ...) are now stored on the
  Scout builder that they were set on, not on the shared engine. One query's options can
  no longer leak into another search in the same process, and nothing is reset after a
  search. The builder methods keep their names and behaviour.

### Removed (breaking)
- The per-query setter methods on `TypesenseEngine` (for example `$engine->groupBy()`,
  `$engine->vectorQuery()`, `$engine->searchMulti()`) are removed. Set these options on the
  builder instead: `Todo::search($q)->groupBy(...)`. Code that drove the engine directly must
  move to the builder.

## [1.10.8] - 2026-11-10

### Fixed
- The CI integration suite failed on 1.10.3 to 1.10.7 because a new test read a private
  constant from an anonymous class. The package code was not affected.

## [1.10.7] - 2026-11-10

### Fixed
- `php-http/guzzle7-adapter` is a runtime requirement, not a dev one. The Typesense SDK
  needs a PSR-18 client to send any request, so apps that installed only this package
  failed on their first search. The README no longer asks for a separate install step.

## [1.10.6] - 2026-11-10

### Changed
- `map()` and `lazyMap()` check each record against the hits with a key lookup, not
  `in_array()` inside a loop. Results and their order are unchanged.
- The published `config/scout.php` reads `TYPESENSE_API_KEY` with no default. Before, a
  missing variable sent the placeholder `xyz`, which the server rejects with a 401. Now
  the client fails at creation with a configuration error. Apps that relied on the
  placeholder must set `TYPESENSE_API_KEY`.
- `composer.json` sets `prefer-stable` and adds `support` links (issues and source).

### Fixed
- The 1.9.0 entry said the lock file ships with the package. It does not: `composer.lock`
  is git-ignored, so consumers resolve their own dependencies.

## [1.10.5] - 2026-11-10

### Added
- PHPStan (level 5) over `src/`, run with `composer analyse` and in a new CI job.
- `composer test` runs the unit suite.

### Fixed
- Docblocks of the batch-search setters (`groupBy`, `facetBy`, `includeFields`,
  `excludeFields`, `highlightFields`, `pinnedHits`, `hiddenHits`, `highlightFullFields`)
  declared `mixed` where the parameter is an `array`. The `@var` on the document
  upsert in `Typesense.php` was malformed.

## [1.10.4] - 2026-11-10

### Changed
- A failed batch import now reports every failed row: the count, the row positions and
  their errors (first ten, then "and N more"). Before, it stopped at the first failed row
  and named only that one. Scout still retries the whole batch, as before.

## [1.10.3] - 2026-11-10

### Changed
- Collection handles are cached per process. Searches, updates and deletes no longer
  make an extra request to check that the collection exists, which saves one request
  per search and one per deleted model.
- If a cached collection was dropped by another process, the next operation looks it
  up again and retries once, so the search or import still succeeds.
- `flush()` and `Typesense::deleteCollection()` remove the cached handle.

## [1.10.2] - 2026-11-10

### Fixed
- `whereIn()` and `whereNotIn()` split string values that contain a comma, space,
  bracket or backtick. `->whereIn('name', ['Red, Blue'])` produced `name:=[Red, Blue]`,
  which Typesense reads as two items. Such values are now backtick-quoted. Plain
  values and numbers render as before. Empty strings are quoted too.

## [1.10.1] - 2026-11-10

### Changed
- The published `config/scout.php` now sets `escape_filter_values` to `true`
  (env `TYPESENSE_ESCAPE_FILTER_VALUES`), so new installs quote `where()` and
  `whereIn()` values and request input cannot change `filter_by`. The engine default
  stays `false`, so existing installs keep their behaviour until they add the key.

### Fixed
- README: the `config/scout.php` example put `api_key` and `nodes` directly under
  `typesense`. The package reads them from `typesense.client-settings`, so the example
  now matches that.

## [1.10.0] - 2026-11-10

### Fixed
- `Model::setScopedApiKey()` no longer changes the search engine for the whole
  process. The scoped key used to stay active for every later search in the same
  PHP process (queue workers, Octane, long-running commands), so a later search,
  for example another tenant's, could run with the wrong key. The key now applies
  only to the search it starts.

### Changed
- `Model::setScopedApiKey($key)` returns a `Siberfx\Typesense\Scout\ScopedSearch`,
  whose `search()` returns the Scout builder. The usual chain
  `Model::setScopedApiKey($key)->search(...)` is unchanged.
- `Typesense::setScopedApiKey()` now throws `BadMethodCallException`. Use
  `Model::setScopedApiKey()` instead. This is a breaking change for code that
  called the old method, because the old behaviour was the leak above.

## [1.9.0] - 2026-10-29

### Added
- PHP 8.3 support: `composer.json` now requires `php ^8.3`, and CI tests PHP 8.3
  alongside 8.4 and 8.5.

### Changed
- Composer's platform PHP is pinned to `8.3.0` (was `8.4.1`), so the lock file
  resolves dependencies that install on every supported PHP version.
- `phpunit/phpunit` is `^12.0|^13.4`: PHPUnit 13 requires PHP 8.4, so PHP 8.3
  installs PHPUnit 12.

## [1.8.0] - 2026-10-20

Covers the Typesense server v30 features (up to v30.2, the latest release)
that were only reachable through the raw client. v30.1 and v30.2 are
server-side bug fix releases with no API changes.

### Added
- Scout search builder: `synonymSets()`, `curationTags()`, `diversityLambda()`
  and `groupMaxCandidates()` for the v30 `synonym_sets`, `curation_tags`,
  `diversity_lambda` (MMR diversity) and `group_max_candidates` parameters.
- Scout's `options()` is now passed through to Typesense, so any search
  parameter (e.g. `facet_sample_slope`, `facet_return_parent`) can be set.
  Options take precedence over the driver's defaults; Scout's own `vector`
  option is not sent.
- `Typesense` facade: synonym set helpers (`upsertSynonymSet`,
  `retrieveSynonymSets`, `retrieveSynonymSet`, `deleteSynonymSet`), curation
  set helpers (`upsertCurationSet`, `retrieveCurationSets`,
  `retrieveCurationSet`, `deleteCurationSet`) and curation set item helpers
  (`upsertCurationSetItem`, `retrieveCurationSetItems`,
  `retrieveCurationSetItem`, `deleteCurationSetItem`).
- `Typesense` facade: `retrieveApiKeys`, `retrieveApiKey`, `deleteApiKey`,
  `createAnalyticsEvent` and `retrieveAnalyticsEvents`.
- Standalone: `unionSearch()`, and a third `$body` argument on `multiSearch()`
  for `union` / `remove_duplicates`.
- Standalone: `cloneCollection($source, $name, $copyDocuments)`, and an
  `$options` argument on `createCollection()` for query parameters such as
  `src_name` / `copy_documents`.
- Integration tests for union search, cloning with documents, per-search
  synonym sets, curation set items and API keys (run in CI against 30.2).

### Changed
- The deprecated per-collection synonym and override helpers now point to the
  new synonym set and curation set helpers.

## [1.7.2] - 2026-10-19

### Fixed
- `Typesense::upsertAnalyticsRule()` failed with "Call to undefined method
  AnalyticsRules::upsert()": typesense-php 6.x (server v30) has no such
  method. It now upserts through `PUT /analytics/rules/{name}`. The README
  example uses the v30 rule structure (`collection`, `event_type`).
- A missing collection is now always created under the name it is looked up by
  (`searchableAs()`): when `getCollectionSchema()` omits `name`, it defaults to
  `searchableAs()` instead of the create call failing. Explicit schema names are
  kept. Ported from laravel/scout 11.9 (#1013).

### Changed
- Require `laravel/scout` `^11.9` (was `^11.8`), which also preserves the queue
  and connection for queued imports (`scout:queue-import`).
- `typesense/typesense-php` stays at `^6.0`: 6.0.0 is still the latest stable
  SDK release. 6.1.0 is only available as a release candidate (RC2), so this
  release doesn't adopt it.
- Lock file refreshed (`illuminate/*` 13.37, `phpunit/phpunit` 13.4.3).
  `composer audit` reports no advisories.

## [1.7.1] - 2026-10-05

### Fixed
- README Tests badge showed "no status" after successful runs: GitHub's workflow
  badge reports no status whenever a `branch=` filter is set. It now filters by
  `event=push` (tests only run on pushes to `main`, so the result is the same).

## [1.7.0] - 2026-10-05

### Security
- Raised the Laravel floor above every release covered by a published advisory:
  `illuminate/*` now requires `^12.69|^13.30` (was `^12.0|^13.0`). This excludes
  versions affected by CVE-2026-102279 (XSS in debug page information,
  `<12.69.0` / `<13.30.0`), CVE-2026-48019 (CRLF injection in the default email
  rule), the temporary signed URL path confusion advisory (`<12.61.1` /
  `<13.12.0`) and CVE-2025-27515 (file validation bypass). Because
  `laravel/framework` replaces the `illuminate/*` packages, Composer now refuses
  to install the driver next to a vulnerable framework release.

### Changed
- Require `laravel/scout` `^11.8` (was `^11.7`), matching the Scout 11.8 features
  already ported into the engine.
- Dev dependencies: `phpunit/phpunit` `^13.4`, `vlucas/phpdotenv` `^5.7`,
  `php-http/guzzle7-adapter` `^1.1`. `composer audit` reports no advisories for
  either the lowest or the highest dependency set.
- README: the Tests badge now uses GitHub's native workflow badge; added a Laravel badge,
  a Requirements table and a Changelog section; replaced the upstream
  "development paused" notice with a description of this package; fixed the
  Migrating anchor, the License link and the Authors section; refreshed the
  installation note (Laravel 12/13 ship Guzzle 7).
- LICENSE: added the maintainer's copyright line alongside the original
  Typesense, Inc notice.
- `composer.json`: homepage points to the GitHub repository; added `scout` and
  `vector-search` keywords.

### Removed
- Internal planning docs (`docs/`) are no longer tracked; `docs/`, `.superpowers/`
  and `.claude/` are now git-ignored.
- `scout-import.yml` workflow: it checked out and tested an unrelated external
  repository and never exercised this package's code.
- Redundant `suggest` entry for `typesense/typesense-php` (already a hard
  requirement) and the unused `pestphp/pest-plugin` allow-plugins entry.

### Added
- `.gitattributes` with `export-ignore` rules so Packagist dist archives ship only
  `src/`, `config/`, `composer.json`, README and LICENSE (no tests, CI or
  phpunit config).

## [1.6.1] - 2026-09-29

### Added
- Scout `semantic()` and `hybrid()` searches (ported from laravel/scout 11.7).
  The engine now implements `SupportsSemanticSearch`; previously `semantic()`
  threw `NotSupportedException` and `hybrid()` was silently ignored. Configure
  embeddings per model in `scout.typesense.model-settings.{Model}.embedding`
  (or a model `typesenseEmbeddingSettings()` method) with the `typesense`
  driver (native `embed` fields) or the `laravel-ai` driver (embeddings
  generated through the optional `laravel/ai` SDK from `toSearchableEmbedding()`).
- `scout.typesense.escape_filter_values` (opt-in): backtick-escape string values
  from `where` / `whereIn` / `whereNotIn`, so values containing `&&`, `||`, `,`
  or `]` cannot alter the filter. `TypesenseEngine::escapeFilterValue()` is
  public for hand-written filters (equivalent to typesense-php 6.1 `FilterBy::escape()`).
- Laravel 13 support.
- `whereNotIn()` support in the search engine — Scout's `whereNotIn` now
  produces a Typesense `field:!=[...]` filter (previously silently ignored).
- Comparison / range filter operators via array values, e.g.
  `where('price', ['>', 100])` => `price:>100` and
  `where('price', ['[10..100]'])` => `price:[10..100]`.
- Boolean filter values now render as Typesense literals (`true`/`false`)
  instead of `1`/`0`, via a new `parseFilterValue()` applied to all where
  clauses.
- Real Typesense scoped search keys: `Typesense::generateScopedSearchKey()`
  (and the `HasScopedApiKey::generateScopedSearchKey()` helper) produce an
  HMAC-signed key embedding search parameters such as a tenant `filter_by` or
  `expires_at`. Added `Typesense::createApiKey()` for API key creation.
- Vector / hybrid semantic search: `nearestNeighbors($field, $vector, $k, ...)`
  builds a Typesense `vector_query`, and `vectorQuery($raw)` accepts a raw
  string for full control. Both are chainable on the Scout builder. Pure vector
  search uses `search('*')`; supplying a text query performs a hybrid search.
- Admin API wrappers on `Typesense` (also available via the facade):
  - Synonyms: `upsertSynonym`, `retrieveSynonyms`, `retrieveSynonym`, `deleteSynonym`.
  - Curation / overrides: `upsertOverride`, `retrieveOverrides`, `retrieveOverride`, `deleteOverride`.
  - Collection aliases: `upsertAlias`, `retrieveAliases`, `retrieveAlias`, `deleteAlias`.
  - Analytics rules: `upsertAnalyticsRule`, `retrieveAnalyticsRules`, `retrieveAnalyticsRule`, `deleteAnalyticsRule`.
  - Search presets: `upsertPreset`, `retrievePresets`, `retrievePreset`, `deletePreset`.
  - Stopwords: `upsertStopword`, `retrieveStopwords`, `retrieveStopword`, `deleteStopword`.
  - Stemming dictionaries: `upsertStemmingDictionary`, `retrieveStemmingDictionaries`, `retrieveStemmingDictionary`.
  - Conversation models (RAG): `createConversationModel`, `retrieveConversationModels`, `retrieveConversationModel`, `updateConversationModel`, `deleteConversationModel`.
  - Natural language search models: `createNLSearchModel`, `retrieveNLSearchModels`, `retrieveNLSearchModel`, `updateNLSearchModel`, `deleteNLSearchModel`.
- Test suite: PHPUnit harness with unit coverage for filter generation,
  filter-value normalisation, scoped key generation, and the published config
  shape.
- Guarded integration test suite (`tests/Integration`) that exercises real
  end-to-end flows (collections, documents, filtered search, synonyms,
  overrides, aliases, presets, stopwords) against a live Typesense server, and
  skips automatically when none is reachable (configurable via `TYPESENSE_*`
  environment variables).
- Standalone Typesense subsystem (no Scout): `TypesenseManager`, `TypesenseConnection`,
  `DocumentActions`, `TypesenseConnectionFactory`, and the `TypesenseDirect` facade.
  Named multi-connection support via a new publishable `config/typesense.php`; the
  `default` connection inherits `scout.typesense.client-settings`.
- v6 global resources on the standalone client: `TypesenseDirect::synonymSets()`,
  `curationSets()`, and `analyticsV1()` (Typesense server 30+).

### Deprecated
- Per-collection synonym and curation/override methods on `Typesense`
  (`upsertSynonym`, `retrieveSynonyms`, `retrieveSynonym`, `deleteSynonym`,
  `upsertOverride`, `retrieveOverrides`, `retrieveOverride`, `deleteOverride`).
  Typesense server **v30 removed the per-collection synonyms/curation
  endpoints** (they now 404); use the global synonym sets / curation sets
  instead — `TypesenseDirect::synonymSets()` / `curationSets()`. The methods are
  kept for talking to servers older than v30 and will be removed in a future
  major release. The admin integration tests now exercise the global resources.

### Fixed
- `where()` clauses produced invalid filters on Scout 11 (e.g. `0:...`): Scout 11
  stores them as `[field, operator, value]` entries, which the engine read as
  `field => value` pairs. Both shapes are now handled, and Scout's operator form
  `where('price', '>', 100)` (`=`, `!=`, `<`, `>`, `<=`, `>=`) is supported.
- Vector searches (`nearestNeighbors()` / `vectorQuery()`) are sent in the POST
  body of a multi-search instead of the GET query string, where a typical
  768-1536 dimension embedding exceeded Typesense's query string length limit.
  Multi-search error entries are rethrown as the matching Typesense exception.
- Search parameters with legitimate falsy values are no longer stripped before
  the request: `enableOverrides(false)` and `setPrioritizeExactMatch(false)`
  previously vanished from the query (silently reverting to server defaults),
  and an empty search string (`Model::search('')`, a filter-only search)
  dropped the required `q` parameter entirely.
- Per-query engine state (groupBy, facetBy, vector/multi-search options,
  highlight settings, ...) is now reset after every search. The engine is a
  long-lived singleton, so options set on one search previously leaked into
  every subsequent search — including other requests in queue workers and
  Octane. A stale `searchMulti()` would even turn later searches into
  multi-searches.
- `update()` (indexing): decides soft-delete handling per model instead of
  from the first model of the batch (a mixed batch could be skipped or
  imported wholesale), skips models whose `toSearchableArray()` is empty
  (previously imported an empty document and failed), and no-ops on an empty
  model collection instead of erroring.
- `mapIds()` and `lazyMap()` now handle grouped (`group_by`) search responses;
  previously they read the absent `hits` key and returned no ids.
- `performSearch()`: removed a duplicated code block that issued a redundant
  collection lookup (an extra HTTP round-trip on every multi-search).
- `Typesense::setScopedApiKey()` now evicts the cached engine before
  re-registering it; previously it was a silent no-op once any search had
  already resolved the engine.
- `Typesense::deleteDocument()` no longer swallows every exception: network or
  auth failures now surface instead of returning an empty success (which left
  the index silently out of sync). Deleting an already-missing document
  remains a no-op, now via a single HTTP call instead of retrieve-then-delete.
- `Typesense::upsertDocument()` uses Typesense's native upsert instead of a
  non-atomic retrieve → delete → create sequence (three HTTP calls, and a
  failure mid-sequence could lose the document).
- Config mismatch: the published `config/scout.php` now nests Typesense
  connection settings under `typesense.client-settings`, the key the service
  provider and `Typesense` class actually read. Previously the shipped config
  was flat, so `new Client(null)` would fail out of the box. Settings now also
  honour `TYPESENSE_*` environment variables.

### Changed
- Require `laravel/scout` `^11.7` (for `SupportsSemanticSearch`). `laravel/ai` is
  suggested for the `laravel-ai` embedding driver.
- `TypesenseEngine` now receives the `scout.typesense` config as a second
  (optional) constructor argument.
- Upgraded the dev test toolchain to PHPUnit 13: `phpunit/phpunit` constraint
  bumped from `^11.5|^12.0` to `^13.0`, and `config.platform.php` pinned to
  `8.4.1` (PHPUnit 13's minimum PHP, still within the package's `^8.4`).
- README: documented the full standalone (`TypesenseDirect`) API — collections,
  documents, single & federated search, scoped keys, admin resources, cluster
  ops, and the raw `client()` escape hatch — with a beginner-friendly
  "first search in 60 seconds" guide, a Scout-vs-standalone comparison, and an
  API summary table.
- CI workflows aligned with the codebase: set up PHP 8.4, test the dependency
  range via a `lowest`/`highest` matrix (Laravel 12 and 13), bump Typesense to
  27.1, update actions to current major versions, drop the unused Node matrix,
  and run the MySQL-backed project test against a MySQL service container.
- Require PHP `^8.4`.
- Resolved the `main` merge between local and remote: PHP set to `^8.4`,
  `typesense/typesense-php` set to `^5.0`.
- Pinned `laravel/scout` to `^11.0` (Scout's latest major, which supports both
  Laravel 12 and 13 — Scout versions are independent of the framework version).
- README now states support for "Laravel 12 and 13".
- Upgraded `typesense/typesense-php` to `^6.0`; the package now targets
  Typesense server **30.x**. CI runs against the `typesense/typesense:30.2`
  image.

### Removed
- Dropped Laravel 10 and 11 support: `illuminate/*` constraints narrowed from
  `^11.0|^12.0|^13.0` to `^12.0|^13.0`, and the previously invalid
  `laravel/scout` constraint (`^10.0|^11.0|^12.0|^13.0`) was corrected to `^11.0`.

[Unreleased]: https://github.com/siberfx/typesense-scout/compare/1.13.0...HEAD
[1.13.0]: https://github.com/siberfx/typesense-scout/compare/1.12.0...1.13.0
[1.12.0]: https://github.com/siberfx/typesense-scout/compare/1.11.0...1.12.0
[1.11.0]: https://github.com/siberfx/typesense-scout/compare/1.10.11...1.11.0
[1.9.0]: https://github.com/siberfx/typesense-scout/compare/1.8.0...1.9.0
[1.8.0]: https://github.com/siberfx/typesense-scout/compare/1.7.2...1.8.0
[1.7.2]: https://github.com/siberfx/typesense-scout/compare/1.7.1...1.7.2
[1.7.1]: https://github.com/siberfx/typesense-scout/compare/1.7.0...1.7.1
[1.7.0]: https://github.com/siberfx/typesense-scout/compare/1.6.1...1.7.0
[1.6.1]: https://github.com/siberfx/typesense-scout/compare/1.5.0...1.6.1
