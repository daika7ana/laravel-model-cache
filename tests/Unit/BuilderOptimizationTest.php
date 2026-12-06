<?php

namespace Daika7ana\LaravelModelCache\Tests\Unit;

use Daika7ana\LaravelModelCache\CacheableBuilder;
use Daika7ana\LaravelModelCache\ModelCacheDebugger;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\Author;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\DynamicScopedAuthor;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\Post;
use Daika7ana\LaravelModelCache\Tests\TestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class BuilderOptimizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    #[Test]
    public function it_does_not_resolve_debugger_on_hit_or_miss_when_debug_mode_is_disabled(): void
    {
        Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);

        config()->set('model-cache.debug_mode', false);

        $resolutions = 0;
        $this->app->bind(ModelCacheDebugger::class, function () use (&$resolutions) {
            $resolutions++;

            return new ModelCacheDebugger();
        });

        config()->set('model-cache.use_cache_locks', false);
        Author::query()->get(); // miss
        Author::query()->get(); // hit

        Cache::flush();
        config()->set('model-cache.use_cache_locks', true);
        Author::query()->get(); // miss with lock
        Author::query()->get(); // hit with lock

        $this->assertSame(0, $resolutions);
    }

    #[Test]
    public function it_still_detects_raw_select_subqueries_and_allows_plain_select_substrings(): void
    {
        $author = Author::create(['name' => 'selected', 'email' => 'sel@example.com']);
        Post::create([
            'title' => 'P1',
            'content' => 'Body',
            'published' => true,
            'author_id' => $author->id,
        ]);

        // Raw select subquery in selectRaw must bypass cache
        $selectRawQuery = fn() => Author::selectRaw('authors.*, (select count(*) from posts) as post_count')->get();
        $this->assertSame(1, $selectRawQuery()->first()->post_count);

        Post::create([
            'title' => 'P2',
            'content' => 'Body',
            'published' => true,
            'author_id' => $author->id,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(2, $selectRawQuery()->first()->post_count);
        $this->assertGreaterThan(0, count(DB::getQueryLog()));

        // Raw select subquery passed as column expression to get() must bypass cache
        $colRawQuery = fn() => Author::query()->get(['id', DB::raw('(select count(*) from posts) as post_count')]);
        $this->assertSame(2, $colRawQuery()->first()->post_count);

        Post::create([
            'title' => 'P3',
            'content' => 'Body',
            'published' => true,
            'author_id' => $author->id,
        ]);

        DB::flushQueryLog();
        $this->assertSame(3, $colRawQuery()->first()->post_count);
        $this->assertGreaterThan(0, count(DB::getQueryLog()));

        // whereRaw with subquery select must bypass cache
        $whereRawQuery = fn() => Author::whereRaw('id in (select author_id from posts)')->get();
        $whereRawQuery();
        DB::flushQueryLog();
        $whereRawQuery();
        $this->assertGreaterThan(0, count(DB::getQueryLog()));

        // Plain column/value containing "select" as substring without word boundary still caches
        Cache::flush();
        $plainQuery = fn() => Author::where('name', 'selected')->get(['id', 'name']);
        $this->assertCount(1, $plainQuery());

        DB::flushQueryLog();
        $this->assertCount(1, $plainQuery());
        $this->assertCount(0, DB::getQueryLog());
    }

    #[Test]
    public function it_returns_exact_base_tags_on_single_table_fast_path(): void
    {
        $builder = Author::where('name', 'Alice');

        $ref = new \ReflectionMethod(CacheableBuilder::class, 'getCacheTags');
        $tags = $ref->invoke($builder);

        $this->assertSame([
            'model_cache',
            Author::class,
            'authors',
        ], $tags);

        // Query with join still includes joined table
        $joinBuilder = Author::join('posts', 'posts.author_id', '=', 'authors.id');
        $joinTags = $ref->invoke($joinBuilder);

        $this->assertSame([
            'model_cache',
            Author::class,
            'authors',
            'posts',
        ], $joinTags);

        // Query with nested whereHas still includes related table
        $whereHasBuilder = Author::whereHas('posts');
        $whereHasTags = $ref->invoke($whereHasBuilder);

        $this->assertSame([
            'model_cache',
            Author::class,
            'authors',
            'posts',
        ], $whereHasTags);

        // Aliased from() still strips alias and bails out of fast path
        $aliasBuilder = Author::query()->from('authors as a');
        $this->assertSame([
            'model_cache',
            Author::class,
            'authors',
        ], $ref->invoke($aliasBuilder));

        // fromSub() marks query uncertain and bails out of fast path
        $fromSubBuilder = Author::query()->fromSub(Post::query(), 'sub');
        $ref->invoke($fromSubBuilder);
        $uncertainProp = new \ReflectionProperty(CacheableBuilder::class, 'queryDependencyUncertain');
        $this->assertTrue($uncertainProp->getValue($fromSubBuilder));

        // union() includes union table
        $unionBuilder = Author::query()->select('id')->union(Post::query()->select('id'));
        $this->assertSame([
            'model_cache',
            Author::class,
            'authors',
            'posts',
        ], $ref->invoke($unionBuilder));

        // with() includes eager-loaded model and table
        $withBuilder = Author::with('posts');
        $this->assertSame([
            'model_cache',
            Author::class,
            'authors',
            Post::class,
            'posts',
        ], $ref->invoke($withBuilder));

        // withCount() includes aggregate table
        $withCountBuilder = Author::withCount('posts');
        $this->assertSame([
            'model_cache',
            Author::class,
            'authors',
            'posts',
        ], $ref->invoke($withCountBuilder));

        // Nested closure where(fn => whereHas) includes related table
        $nestedWhereBuilder = Author::where(fn($q) => $q->whereHas('posts'));
        $this->assertSame([
            'model_cache',
            Author::class,
            'authors',
            'posts',
        ], $ref->invoke($nestedWhereBuilder));
    }

    #[Test]
    public function it_applies_global_scopes_only_once_per_cached_read(): void
    {
        $scopeRuns = 0;
        Author::create(['name' => 'Scoped', 'email' => 'scoped@example.com']);

        DynamicScopedAuthor::$scope = function ($builder) use (&$scopeRuns): void {
            $scopeRuns++;
            $builder->whereNotNull('name');
        };

        try {
            $scopeRuns = 0;
            DynamicScopedAuthor::query()->get();
            $this->assertSame(2, $scopeRuns, 'Cache miss applies global scopes once in getFromCache() and once in parent::get()');

            $scopeRuns = 0;
            DB::flushQueryLog();
            DB::enableQueryLog();
            DynamicScopedAuthor::query()->get();
            $this->assertCount(0, DB::getQueryLog(), 'Second read must be a cache hit');
            DB::disableQueryLog();
            $this->assertSame(1, $scopeRuns, 'Cache hit should apply global scopes once, not 4x');
        } finally {
            DynamicScopedAuthor::$scope = null;
        }
    }

    #[Test]
    public function it_skips_cache_key_generation_on_non_taggable_stores(): void
    {
        Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);

        config()->set('cache.default', 'database');
        $this->ensureDatabaseCacheTables();
        config()->set('model-cache.debug_mode', true);

        $logger = new \Daika7ana\LaravelModelCache\Tests\Fixtures\RecorderLogger();
        $this->app->instance('log', $logger);

        Author::query()->get();
        Author::query()->count();
        Author::query()->exists();
        Author::query()->pluck('name');
        Author::query()->paginate(5);

        $keyLogs = array_filter($logger->records, fn($record) => str_contains($record[1], 'Generated cache key'));
        $this->assertSame([], $keyLogs);
    }

    #[Test]
    public function it_handles_large_wherein_lists_and_still_detects_subquery_expressions(): void
    {
        $author = Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        Post::create([
            'title' => 'P1',
            'content' => 'Body',
            'published' => true,
            'author_id' => $author->id,
        ]);

        $ids = range(1, 500);
        $largeQuery = fn() => Author::whereIn('id', $ids)->get(['id', 'name']);

        $this->assertCount(1, $largeQuery());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertCount(1, $largeQuery());
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        $subqueryWhereIn = fn() => Author::whereIn('id', [DB::raw('(select author_id from posts)')])->get();
        $subqueryWhereIn();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $subqueryWhereIn();
        $this->assertGreaterThan(0, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }
}
