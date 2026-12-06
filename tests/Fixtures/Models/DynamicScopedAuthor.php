<?php

namespace Daika7ana\LaravelModelCache\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DynamicScopedAuthor extends Author
{
    public static ?\Closure $scope = null;

    protected $table = 'authors';

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class, 'author_id');
    }

    protected static function booted(): void
    {
        static::addGlobalScope('dynamic', function (Builder $builder) {
            if (self::$scope !== null) {
                (self::$scope)($builder);
            }
        });
    }
}
