<?php

namespace Daika7ana\LaravelModelCache;

/**
 * Flushes both models' caches after a pivot change, batching sync()'s per-row
 * writes into a single flush — even when a partial write throws.
 *
 * Shared by the belongsToMany and morphToMany relation classes so both pivot
 * kinds invalidate identically.
 */
trait FlushesPivotCache
{
    /**
     * True while a batched sync() performs its per-id writes.
     */
    protected $flushSuppressed = false;

    /**
     * Attach a model to the parent.
     *
     * @param  mixed  $id
     * @param  bool  $touch
     * @return void
     */
    public function attach($id, array $attributes = [], $touch = true)
    {
        if (empty($this->parseIds($id))) {
            return;
        }

        parent::attach($id, $attributes, $touch);

        if (! $this->flushSuppressed) {
            $this->flushCache('attach');
        }
    }

    /**
     * Detach models from the relationship.
     *
     * @param  mixed  $ids
     * @param  bool  $touch
     * @return int
     */
    public function detach($ids = null, $touch = true)
    {
        $result = parent::detach($ids, $touch);

        if ($result && ! $this->flushSuppressed) {
            $this->flushCache('detach');
        }

        return $result;
    }

    /**
     * Update an existing pivot record on the table.
     *
     * @param  mixed  $id
     * @param  bool  $touch
     * @return int
     */
    public function updateExistingPivot($id, array $attributes, $touch = true)
    {
        $result = parent::updateExistingPivot($id, $attributes, $touch);

        if ($result && ! $this->flushSuppressed) {
            $this->flushCache('updateExistingPivot');
        }

        return $result;
    }

    /**
     * Sync the intermediate tables with a list of IDs or collection of models.
     *
     * @param  mixed  $ids
     * @param  bool  $detaching
     * @return array
     */
    public function sync($ids, $detaching = true)
    {
        $this->flushSuppressed = true;

        try {
            $changes = parent::sync($ids, $detaching);
        } catch (\Throwable $e) {
            // sync() is not transactional: a partial write may already be committed.
            $this->flushCache('sync');

            throw $e;
        } finally {
            $this->flushSuppressed = false;
        }

        if ($changes['attached'] || $changes['detached'] || $changes['updated']) {
            $this->flushCache('sync');
        }

        return $changes;
    }

    /**
     * Toggles a model (or models) from the parent, batching detach + attach
     * into a single cache flush.
     *
     * @param  mixed  $ids
     * @param  bool  $touch
     * @return array
     */
    public function toggle($ids, $touch = true)
    {
        $this->flushSuppressed = true;

        try {
            $changes = parent::toggle($ids, $touch);
        } catch (\Throwable $e) {
            $this->flushCache('toggle');

            throw $e;
        } finally {
            $this->flushSuppressed = false;
        }

        if ($changes['attached'] || $changes['detached']) {
            $this->flushCache('toggle');
        }

        return $changes;
    }

    /**
     * Flush the parent model's cache after a pivot operation.
     *
     * @param  string  $operation
     * @return void
     */
    protected function flushCache($operation)
    {
        // Pivot writes go through newPivotStatement(), which uses the related
        // model's builder/connection — not the parent's. Defer on that same
        // connection so a rollback on it never leaves a stale cache behind.
        $connection = $this->getQuery()->getConnection();

        $flush = function () use ($operation, $connection) {
            if (method_exists($this->parent, 'flushModelCache')) {
                $this->parent->flushModelCache(connection: $connection);
            } elseif (method_exists($this->parent, 'flushCache')) {
                $this->parent->flushCache();
            } else {
                throw new \Exception('The parent model must have a flushCache() or flushModelCache() method defined. Make sure your model uses the HasCachedQueries trait. The HasCachedRelationships trait should be used in conjunction with the HasCachedQueries trait. See the documentation for more information.');
            }

            // A pivot write changes results cached from both sides of the
            // relation, not just the parent's.
            $related = $this->getRelated();

            if (method_exists($related, 'flushModelCache')) {
                $related->flushModelCache(connection: $connection);
            }

            $this->flushPivotTag();

            ModelCacheDebugger::ifEnabled()?->info("Cache flushed after {$operation} operation for model: " . get_class($this->parent));
        };

        HasCachedQueries::deferFlushUntilCommit($connection, $flush);
    }

    /**
     * Reset the pivot table's tag so cached eager loads and relation queries on
     * either side see the changed pivot rows.
     */
    protected function flushPivotTag(): void
    {
        try {
            $cache = CacheStoreResolver::resolve();

            if (method_exists($cache, 'supportsTags') && $cache->supportsTags()) {
                $cache->tags([$this->getTable()])->flush();
            }
        } catch (\Throwable $e) {
            resolve(ModelCacheDebugger::class)->warning('Could not flush pivot cache tag: ' . $e->getMessage());
        }
    }
}
