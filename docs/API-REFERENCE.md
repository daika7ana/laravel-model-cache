# API Reference

Complete reference for the package's public surface. For setup, see [HOW-TO-INSTALL](HOW-TO-INSTALL.md); for typical usage, see [HOW-TO-USAGE](HOW-TO-USAGE.md).

## What is cached automatically

With `HasCachedQueries` on a model, these calls read (and write) the cache:

- `get()` — and everything built on it: `first()`, `find()`, `findOrFail()`, `firstOrFail()`, `chunk()` (per page), `simplePaginate()`
- `count()`, `sum()`, `max()`, `min()`, `avg()` (and `average()`)
- `exists()` (and `doesntExist()`, `existsOr()`, `doesntExistOr()`, which reuse the cached `exists()` entry) — cached as a boolean, including `false`
- `paginate()` — cached as a single key (count + items together)

Aggregates are cached including a `null` result, so `max()`/`min()`/`avg()` on an empty set is served from cache as a hit rather than re-queried.

Eager-loaded relationships are cached together with the parent query (`with('tags')` produces a distinct cache key). Global scopes are part of the query SQL and therefore of the key.

Calls that never touch the cache: `withoutCache()` chains (including `getFromCache()`/`firstFromCache()`), `remember(0)` or a negative TTL, `cursor()` (streams straight from the database, bypassing `get()`), `model-cache.enabled = false`, per-model `$cacheMinutes` of `0` or less, and any cache failure (fail-open falls through to the database).

### Bypass conditions

Reads go straight to the database (no cache write, no cache read) when:

- the resolved cache store does not support tags — it could never invalidate what it stored;
- a database transaction is open on the query's connection (`transactionLevel() > 0`) — the matching flush is deferred to commit, so a cache hit would hide the transaction's own writes and an uncommitted result could be cached then rolled back;
- the query uses `lockForUpdate()` / `sharedLock()` — a cache hit runs no SQL, so the row lock would never be acquired;
- the query registers a `beforeQuery()` callback — the callback mutates the SQL after the key is built, so a cached entry could not match the query that actually runs;
- the query uses `inRandomOrder()` (including inside an eager load) — caching would freeze one random ordering for the whole TTL, so every call re-queries. A seed does not help: it only stabilises MySQL's `RAND()`; other drivers ignore it.

The other bypass conditions (raw expressions and opaque subqueries, unmapped `morphTo`, `afterQuery()` callbacks, unfingerprintable bindings) are listed under [Cache keys](#cache-keys).

## Builder methods

All methods below are available on query chains (`Post::where(...)->method()`). Methods without a `FromCache` suffix are the Eloquent overrides that cache automatically.

| Method | Behavior |
|--------|----------|
| `get($columns = ['*'])` | Cached collection; `cacheMinutes` of `0` or less, or disabled → plain query. |
| `getFromCache($columns = ['*'])` | Explicit cached read (same as `get()` when caching is active). |
| `firstFromCache($columns = ['*'])` | Explicit cached single result (`LIMIT 1`, distinct key from `get()`); returns model or `null`. |
| `remember($minutes)` | Per-query TTL in minutes; `0` or a negative value means do not cache. When caching is globally disabled it degrades to `withoutCache()`. |
| `withoutCache()` | Disables caching for this chain (sets `cacheMinutes = 0`). |
| `paginateFromCache($perPage = null, $columns = ['*'], $pageName = 'page', $page = null, $total = null)` | Cached length-aware paginator. A non-null `$total` overrides the total count and changes the cache key. |
| `countFromCache($columns = '*')` | Cached count (int); accepts a column, an array, or an `Expression`. |
| `exists()` / `doesntExist()` | Cached boolean existence check; `false` is cached as a hit, and `doesntExist()` reuses the same entry. |
| `existsOr($callback)` / `doesntExistOr($callback)` | Run the callback only when the cached `exists()` check says so; the existence check itself is cached. |
| `sumFromCache($column)` / `maxFromCache($column)` / `minFromCache($column)` / `avgFromCache($column)` | Cached aggregates; accept a column, an array, or an `Expression`. A raw subquery expression bypasses the cache. |
| `getCacheKey($columns = ['*'])` | The cache key this chain would use (handy for debugging). |
| `flushCache($columns = ['*'])` (alias `flushQueryCache`) | Flushes this exact query's key, then the model's tags. Callable in a chain: `Post::where('published', true)->flushCache()`. |
| `touch($column = null)` | Override that flushes the cache; returns `int|false` like the vendor builder (use `$model->touch()` for the save-based variant). |

`0` or a negative value always means "do not cache". `remember(0)`, `withoutCache()`, or a model with `$cacheMinutes` of `0` or less make `get()`, `getFromCache()`, `firstFromCache()`, `paginateFromCache()`, and the `*FromCache()` aggregates run against the database. An unset or `null` TTL falls back to `config('model-cache.cache_duration')`.

## Model methods

| Method | Behavior |
|--------|----------|
| `Post::flushModelCache($operation = null, $connection = null)` | Static. Flushes the model's tag set; returns `false` (and logs a warning, once per model class) if the store doesn't support tags. `$connection` is the connection the write ran on — flush deferral keys off it; without it, the model's default connection is assumed. |
| `$post->flushCache()` | Instance equivalent of the above. |

`flushCache()` is a builder method, not a scope: `Post::where(...)->flushCache()` works because it is declared on the builder.

### Per-model properties

| Property | Default | Effect |
|----------|---------|--------|
| `$cacheMinutes` | `null` → `config('model-cache.cache_duration')` | TTL in minutes. `0` or a negative value disables caching for this model. When a model is eager-loaded or included through `withCount()`/`withSum()`/`withAvg()`/`withMin()`/`withMax()`/`withExists()`, its TTL also caps the root query's entry, and a non-positive value on the related model disables caching for the root snapshot. Aggregates follow the same rule as `with()`: the shortest TTL across the root and every related model — eager loads and aggregates alike — wins. |
| `$cachePrefix` | `null` → `config('model-cache.cache_key_prefix')` | Cache key prefix. |
| `$cacheLockSeconds` | `null` → `config('model-cache.cache_lock_seconds')` | Stampede lock duration (seconds). |

## Traits

| Trait | Contents |
|-------|----------|
| `HasCachedQueries` | The caching builder + invalidation events. Required for any caching. |
| `HasCachedRelationships` | `belongsToMany()` returns `CachingBelongsToMany` and `morphToMany()`/`morphedByMany()` return `CachingMorphToMany`; both auto-flush on pivot changes. Also provides legacy helper methods (below). |
| `HasCacheableModel` | Convenience: both of the above. |

### Pivot operations that auto-flush

On a model with `HasCachedRelationships`, these flush the model cache — gated on actual changes:

- `attach()` — skips entirely (no flush) for an empty id list
- `detach()` — flushes only when rows were actually detached
- `sync()` / `syncWithoutDetaching()` — flushes only when pivot rows changed
- `toggle()` — batches the detach and attach into a single flush; never flushes when nothing changed (e.g. `toggle([])`)
- `updateExistingPivot()` — flushes only when a row was updated
- `morphToMany()` / `morphedByMany()` follow the same rules: attach/detach/sync/toggle on a polymorphic pivot flush the parent, the related model and the pivot table's tag. A relation on a model **without** `HasCachedRelationships` keeps Laravel's plain `MorphToMany` and does not flush.

### Legacy helper methods (optional)

Equivalent one-liners on the model that call the relation and flush explicitly:

| Method | Notes |
|--------|-------|
| `syncRelationshipAndFlushCache($relation, array $ids, $detaching = true)` | Returns the sync result array; flushes only when changes occurred. |
| `attachRelationshipAndFlushCache($relation, $ids, array $attributes = [], $touch = true)` | Empty `$ids` → no-op, no flush. |
| `detachRelationshipAndFlushCache($relation, $ids = null, $touch = true)` | Flushes only when rows were detached. |

## Cache keys

A key is a hash (via `config('model-cache.hash_algorithm')`, default `xxh128`; invalid algorithms are rejected at boot) over the serialized components: prefix, model class, connection name, database name, connection host/url/port, table, SQL, bindings, columns, locale (optional), and the resolved state of every eager load. Including the host/url/port keeps two tenants that share a connection name and database but live on different servers from colliding. Eager loads are always resolved against a fresh relation so their query SQL/bindings, global scopes, `$with`, pivot settings, `as()`/`using()`, and nested relations are part of the key. Constraint closures run on every key and tag computation, including cache hits; keep them side-effect free and do not run database queries inside them. A `morphTo` eager load includes the resolved query state of every type registered in `Relation::morphMap()`, so scoped polymorphic targets cannot share a key across tenants. Without a morph map the possible target set cannot be enumerated safely, so `morphTo` eager-load queries bypass the cache; register every morph type in the map to enable caching. A result containing an unmapped type is returned to the caller but is not written to the cache.

Bindings and columns are fingerprinted losslessly with PHP's `serialize()`: binary strings, binding types and objects are preserved exactly, and `Expression` objects use their raw SQL. Scalar bindings are serialized as one array, which keeps large `whereIn()` key builds fast. If a value cannot be serialized safely (a resource, a closure, or an opaque subquery source), the query bypasses the cache instead of risking a collision.

Queries with `afterQuery()` callbacks — registered on the Eloquent builder or the base `Query\Builder`, including callbacks on eager-loaded relations — bypass the cache, because those callbacks mutate the result after the query runs. Aggregates check only base-level callbacks, since Eloquent-level ones never run on aggregates.

A different value in any component — e.g. a different column list, eager load, locale (when `include_locale_in_key` is on), page/per-page, or a non-null `$total` — yields a different key, so related queries are cached separately and safely.

## Invalidation

- **Model events** — `created`, `updated`, `deleted`, `restored` flush the model's cache.
- **Mass operations** — `update`, `delete`, `insert`, `insertGetId`, `insertOrIgnore`, `insertOrIgnoreReturning` (Laravel 13+), `updateOrInsert`, `upsert`, `truncate`, `increment`, `decrement`, `forceDelete`, `restore`, `touch` flush via the builder.
- **Single flush per operation** — instance operations (e.g. `$post->delete()`) flush once even though both the builder and the model event fire (identity-based markers).
- **Transactions** — flushes are deferred until the transaction commits; a rollback never flushes. Model/builder flushes defer on the model's own connection (`$model->getConnection()->afterCommit()`), while pivot writes defer on the related model's connection (the connection that actually performs the pivot write). In multi-connection apps, Laravel attaches the callback to the most recent pending transaction, so defer reads/writes until all transactions have closed.
- **Non-tag stores** — `flushModelCache()` skips the flush, logs a warning once per model class, and returns `false` rather than wiping unrelated application cache. Use Redis/Memcached for tag-based invalidation.
- **Flush scope** — every cached query stores the shared `model_cache` tag plus its root model/table and any dependency tags it reads (eager-loaded relations, pivot/through tables, joins, `whereHas` subqueries, unions, and `withCount`/`withSum` relations). A per-model flush resets only that model's class/table tags, so writing one model does not evict unrelated models. Destructive flushes (`delete`, `forceDelete`, `truncate`) also reset the shared `model_cache` tag, because a database-level cascade deletes rows of other models without firing their events. `php artisan mcache:flush` with no argument still flushes the shared `model_cache` tag and clears every cached model query.
- **Dependency limits** — `morphTo` eager loads are keyed and tagged per mapped morph type (via `Relation::morphMap()`); without a morph map they bypass the cache, and every morph type must be registered in the map. Building a `morphTo` key queries the resolved state of every registered morph type, so a large morph map adds CPU work to every read, including cache hits. Opaque subquery sources (`fromSub()`, `joinSub()`, `selectSub()` closures/raw SQL) still cannot be tagged safely; queries using them bypass the cache instead of returning stale data. The same applies to raw SQL subqueries in `selectRaw`/`addSelect`, `whereRaw`/`havingRaw`/`groupByRaw`, join `ON` clauses, nested `where` blocks, and `whereIn($column, $subquery)`. `morphToMany()` / `morphedByMany()` pivot writes are flushed like `belongsToMany()` when the model uses `HasCachedRelationships`; without the trait they stay stale until the TTL expires.
- **Manual** — `Post::flushModelCache()` (optionally passing the writing connection), `$post->flushCache()`, or `php artisan mcache:flush`. Inside a transaction these return `true` as soon as the flush is scheduled rather than executed.

## Stampede prevention

When `model-cache.use_cache_locks` (env `MODEL_CACHE_USE_LOCKS`) is enabled, a cache miss acquires a lock on `stampede:{cacheKey}`. Concurrent requests re-read the cache every 50 ms, but only for at most `min(cache_lock_seconds [default 5] or $cacheLockSeconds per model, lock_wait_seconds [default 0.25])` seconds — then they fall back to executing the query themselves instead of pinning the worker for the whole lock duration. `MODEL_CACHE_LOCK_WAIT_SECONDS` / `model-cache.lock_wait_seconds` controls this cap; raise it for slow queries so concurrent requests collapse onto the lock holder's result, or lower it to keep workers unblocked when a result is never cacheable.

## Console command

`php artisan mcache:flush [ModelClass]`

- No argument — flushes the `model_cache` tag for all models (or asks to flush the entire cache on non-tag stores; confirmation defaults to **No**).
- With a model class — validates it (`class_exists`, `is_a(..., Model::class)`); invalid input prints an error and exits with code **1**.
- Exit code **1** also signals a flush that was skipped (non-tag store), declined, or failed; **0** means a flush actually ran.
