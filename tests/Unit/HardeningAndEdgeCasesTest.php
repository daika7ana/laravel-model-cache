<?php

namespace Daika7ana\LaravelModelCache\Tests\Unit;

use Daika7ana\LaravelModelCache\CacheableBuilder;
use Daika7ana\LaravelModelCache\ModelCacheDebugger;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\Author;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\Comment;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\DynamicScopedAuthor;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\Post;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\PostWithPlainComments;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\PostWithRelationships;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\PostWithoutCache;
use Daika7ana\LaravelModelCache\Tests\Fixtures\Models\Tag;
use Daika7ana\LaravelModelCache\Tests\Fixtures\RecorderLogger;
use Daika7ana\LaravelModelCache\Tests\TestCase;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Grammar;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class HardeningAndEdgeCasesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    #[Test]
    public function it_respects_global_scopes_that_add_eager_loads_aggregates_callbacks_or_bypasses(): void
    {
        $author = Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        Post::create([
            'title' => 'P1',
            'content' => 'Body',
            'published' => true,
            'author_id' => $author->id,
        ]);

        try {
            // 1. Global scope adding withCount() must cache and invalidate when posts change
            DynamicScopedAuthor::$scope = fn($b) => $b->withCount('posts');

            $this->assertSame(1, DynamicScopedAuthor::query()->first()->posts_count);

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertSame(1, DynamicScopedAuthor::query()->first()->posts_count);
            $this->assertCount(0, DB::getQueryLog(), 'withCount() global scope query should serve from cache');
            DB::disableQueryLog();

            Post::create([
                'title' => 'P2',
                'content' => 'Body',
                'published' => true,
                'author_id' => $author->id,
            ]);

            $this->assertSame(2, DynamicScopedAuthor::query()->first()->posts_count);

            // 2. Global scope adding base-query afterQuery() must bypass cache
            Cache::flush();
            $afterQueryRuns = 0;
            DynamicScopedAuthor::$scope = function ($b) use (&$afterQueryRuns): void {
                $b->getQuery()->afterQuery(function ($rows) use (&$afterQueryRuns) {
                    $afterQueryRuns++;

                    return $rows;
                });
            };

            DynamicScopedAuthor::query()->get();
            DB::flushQueryLog();
            DB::enableQueryLog();
            DynamicScopedAuthor::query()->get();
            $this->assertSame(2, $afterQueryRuns);
            $this->assertGreaterThan(0, count(DB::getQueryLog()));
            DB::disableQueryLog();

            // 3. Global scope adding beforeQuery() must bypass cache
            Cache::flush();
            DynamicScopedAuthor::$scope = fn($b) => $b->beforeQuery(fn($q) => $q->where('name', 'Alice'));

            DynamicScopedAuthor::query()->get();
            DB::flushQueryLog();
            DB::enableQueryLog();
            DynamicScopedAuthor::query()->get();
            $this->assertGreaterThan(0, count(DB::getQueryLog()));
            DB::disableQueryLog();

            // 4. Global scope adding inRandomOrder() or lockForUpdate() must bypass cache
            Cache::flush();
            DynamicScopedAuthor::$scope = fn($b) => $b->inRandomOrder();

            DynamicScopedAuthor::query()->get();
            DB::flushQueryLog();
            DB::enableQueryLog();
            DynamicScopedAuthor::query()->get();
            $this->assertGreaterThan(0, count(DB::getQueryLog()));
            DB::disableQueryLog();

            Cache::flush();
            DynamicScopedAuthor::$scope = fn($b) => $b->lockForUpdate();

            DynamicScopedAuthor::query()->get();
            DB::flushQueryLog();
            DB::enableQueryLog();
            DynamicScopedAuthor::query()->get();
            $this->assertGreaterThan(0, count(DB::getQueryLog()));
            DB::disableQueryLog();
        } finally {
            DynamicScopedAuthor::$scope = null;
        }
    }

    #[Test]
    public function it_detects_subqueries_in_order_by_raw_union_orders_where_column_and_having(): void
    {
        $alice = Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        $bob = Author::create(['name' => 'Bob', 'email' => 'bob@example.com']);
        Post::create(['title' => 'B1', 'content' => 'x', 'published' => true, 'author_id' => $bob->id]);

        // 1. orderByRaw subquery must bypass cache
        $orderRaw = fn() => Author::orderByRaw('(select count(*) from posts where posts.author_id = authors.id) desc')->get();
        $this->assertSame('Bob', $orderRaw()->first()->name);

        Post::create(['title' => 'A1', 'content' => 'x', 'published' => true, 'author_id' => $alice->id]);
        Post::create(['title' => 'A2', 'content' => 'x', 'published' => true, 'author_id' => $alice->id]);

        $this->assertSame('Alice', $orderRaw()->first()->name);

        // 2. unionOrders with orderByRaw subquery must mark query uncertain and bypass cache
        $unionOrderBuilder = Author::select('id', 'name')
            ->union(Author::select('id', 'name')->where('id', $bob->id))
            ->orderByRaw('(select count(*) from posts) desc');
        $unionOrderBuilder->getCacheKey();
        $refBypass = new \ReflectionMethod(CacheableBuilder::class, 'shouldBypassCache');
        $this->assertTrue($refBypass->invoke($unionOrderBuilder, 60));

        // 3. where(subquery, '>', 0) must bypass cache
        $whereSubCol = fn() => Author::where(
            Post::selectRaw('count(*)')->whereColumn('posts.author_id', 'authors.id'),
            '>',
            1,
        )->get();
        $whereSubCol();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $whereSubCol();
        $this->assertGreaterThan(0, count(DB::getQueryLog()));
        DB::disableQueryLog();

        // 4. where(DB::raw('(select ...)'), '>', 0) must bypass cache
        $whereRawExpr = fn() => Author::where(DB::raw('(select count(*) from posts where posts.author_id = authors.id)'), '>', 1)->get();
        $whereRawExpr();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $whereRawExpr();
        $this->assertGreaterThan(0, count(DB::getQueryLog()));
        DB::disableQueryLog();

        // 5. having(DB::raw('(select ...)'), '>', 0) must bypass cache
        $havingRawExpr = fn() => Author::select('id')
            ->groupBy('id')
            ->having(DB::raw('(select count(*) from posts where posts.author_id = authors.id)'), '>', 0)
            ->get();
        $havingRawExpr();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $havingRawExpr();
        $this->assertGreaterThan(0, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    #[Test]
    public function it_bypasses_cache_for_before_query_callbacks_and_handles_expression_contracts(): void
    {
        $alice = Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        $bob = Author::create(['name' => 'Bob', 'email' => 'bob@example.com']);

        $first = Author::query()->beforeQuery(fn($q) => $q->where('id', $alice->id))->get();
        $second = Author::query()->beforeQuery(fn($q) => $q->where('id', $bob->id))->get();

        $this->assertSame([$alice->id], $first->pluck('id')->all());
        $this->assertSame([$bob->id], $second->pluck('id')->all());

        // Custom ExpressionContract (not extending Query\Expression)
        $customSubExpr = new class implements ExpressionContract {
            public function getValue(Grammar $grammar): string
            {
                return '(select count(*) from posts)';
            }
        };

        $customQuery = fn() => Author::query()->get(['id', $customSubExpr]);
        $customQuery();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $customQuery();
        $this->assertGreaterThan(0, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    #[Test]
    public function it_caches_expression_and_array_aggregates_and_bypasses_subquery_aggregates(): void
    {
        $author = Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        Post::create(['title' => 'P1', 'content' => 'x', 'published' => true, 'views' => 10, 'author_id' => $author->id]);
        Post::create(['title' => 'P2', 'content' => 'x', 'published' => true, 'views' => 20, 'author_id' => $author->id]);

        $this->assertEquals(60, Post::sum(DB::raw('views * 2')));
        $this->assertEquals(90, Post::sum(DB::raw('views * 3')));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertEquals(60, Post::sum(DB::raw('views * 2')));
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(1, Post::count(DB::raw('DISTINCT author_id')));
        $this->assertSame(2, Post::count(['id']));

        // Subquery expression passed to aggregate must bypass cache
        Post::sum(DB::raw('(select count(*) from authors)'));
        DB::flushQueryLog();
        DB::enableQueryLog();
        Post::sum(DB::raw('(select count(*) from authors)'));
        $this->assertGreaterThan(0, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    #[Test]
    public function it_does_not_cache_paginate_with_unfingerprintable_column_expressions(): void
    {
        Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);

        $throwingExpr = new class implements ExpressionContract {
            public function getValue(Grammar $grammar): string
            {
                throw new \RuntimeException('Cannot evaluate expression');
            }
        };

        // Call getCacheKey directly via paginateFromCache's unfingerprintable path:
        // losslessFingerprint catches Throwable and sets cacheKeyUnfingerprintable = true.
        $builder = Author::query();
        $refKey = new \ReflectionMethod($builder, 'getCacheKey');
        $refKey->invoke($builder, ['paginate', 15, 'page', 1, [$throwingExpr], '/']);

        $prop = new \ReflectionProperty($builder, 'cacheKeyUnfingerprintable');
        $this->assertTrue($prop->getValue($builder));
    }

    #[Test]
    public function it_bypasses_negative_ttls_and_zero_global_duration_before_key_generation(): void
    {
        Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);

        config()->set('model-cache.debug_mode', true);
        $logger = new RecorderLogger();
        $this->app->instance('log', $logger);

        Author::query()->remember(-5)->get();

        config()->set('model-cache.cache_duration', 0);
        Author::query()->get();

        $keyLogs = array_filter($logger->records, fn($record) => str_contains($record[1], 'Generated cache key'));
        $this->assertSame([], $keyLogs);
    }

    #[Test]
    public function it_fails_open_when_cache_store_resolution_throws(): void
    {
        $author = Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);

        Cache::shouldReceive('store')
            ->andThrow(new \RuntimeException('Redis unavailable'));

        $this->assertCount(1, Author::query()->get());
        $this->assertCount(1, Author::query()->paginate(5));
        $this->assertSame([$author->name], Author::query()->pluck('name')->all());
        $this->assertTrue(Author::query()->exists());
        $this->assertSame(1, Author::query()->count());
    }

    #[Test]
    public function it_bypasses_parent_cache_when_non_cached_eager_relation_uses_in_random_order(): void
    {
        $post = Post::create(['title' => 'First', 'content' => 'Initial', 'published' => true]);

        // Plain eager load without inRandomOrder() must cache cleanly
        PostWithPlainComments::with('plainComments')->where('id', $post->id)->first();
        DB::flushQueryLog();
        DB::enableQueryLog();
        PostWithPlainComments::with('plainComments')->where('id', $post->id)->first();
        $this->assertCount(0, DB::getQueryLog(), 'Non-random eager load on plain relation should cache');
        DB::disableQueryLog();

        // Eager load with inRandomOrder() on a non-cached relation must bypass parent cache
        PostWithPlainComments::with(['plainComments' => fn($q) => $q->inRandomOrder()])->where('id', $post->id)->get();

        PostWithoutCache::where('id', $post->id)->update(['content' => 'Updated']);

        $fresh = PostWithPlainComments::with(['plainComments' => fn($q) => $q->inRandomOrder()])->where('id', $post->id)->first();
        $this->assertSame('Updated', $fresh->content);
    }

    #[Test]
    public function it_caches_exists_or_and_doesnt_exist_or(): void
    {
        Author::create(['name' => 'Alice', 'email' => 'alice@example.com']);

        $this->assertTrue(Author::where('name', 'Alice')->existsOr(fn() => 'fallback'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertTrue(Author::where('name', 'Alice')->existsOr(fn() => 'fallback'));
        $this->assertFalse(Author::where('name', 'Alice')->doesntExistOr(fn() => 'fallback') === true);
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame('missing', Author::where('name', 'Nobody')->existsOr(fn() => 'missing'));
        $this->assertTrue(Author::where('name', 'Nobody')->doesntExistOr(fn() => 'exists'));
    }

    #[Test]
    public function it_batches_pivot_toggle_into_a_single_flush_and_skips_empty_toggle(): void
    {
        $post = PostWithRelationships::create(['title' => 'P', 'content' => 'C', 'published' => true]);
        $tag1 = Tag::create(['name' => 'T1']);
        $tag2 = Tag::create(['name' => 'T2']);

        $post->tags()->attach($tag1->id);

        $spy = new class {
            public int $toggleFlushes = 0;

            public function info(string $message): void
            {
                if (str_contains($message, 'after toggle operation')) {
                    $this->toggleFlushes++;
                }
            }

            public function debug(string $message): void {}

            public function warning(string $message): void {}

            public function error(string $message): void {}
        };

        $this->app->instance(ModelCacheDebugger::class, $spy);
        config()->set('model-cache.debug_mode', true);

        // No-op toggle([]) must not flush
        $post->tags()->toggle([]);
        $this->assertSame(0, $spy->toggleFlushes);

        // Mixed detach ($tag1) + attach ($tag2) must flush once
        $post->tags()->toggle([$tag1->id, $tag2->id]);
        $this->assertSame(1, $spy->toggleFlushes);
    }

    #[Test]
    public function it_deduplicates_morph_type_checks_across_multiple_rows(): void
    {
        Relation::morphMap([
            'posts' => Post::class,
        ]);

        $post = Post::create(['title' => 'P', 'content' => 'C', 'published' => true]);

        Comment::create([
            'post_id' => $post->id,
            'author' => 'A1',
            'body' => 'B1',
            'commentable_type' => 'posts',
            'commentable_id' => $post->id,
        ]);
        Comment::create([
            'post_id' => $post->id,
            'author' => 'A2',
            'body' => 'B2',
            'commentable_type' => 'posts',
            'commentable_id' => $post->id,
        ]);

        // Mapped morph targets across multiple rows must cache
        $first = Comment::with('commentable')->get();
        $this->assertCount(2, $first);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $second = Comment::with('commentable')->get();
        $this->assertCount(2, $second);
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        // Unmapped morph target must still not be cached
        Comment::create([
            'post_id' => $post->id,
            'author' => 'A3',
            'body' => 'B3',
            'commentable_type' => Author::class,
            'commentable_id' => 1,
        ]);

        Cache::flush();
        Comment::with('commentable')->get();

        DB::flushQueryLog();
        DB::enableQueryLog();
        Comment::with('commentable')->get();
        $this->assertGreaterThan(0, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }
}
