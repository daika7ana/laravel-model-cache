<?php

namespace Daika7ana\LaravelModelCache\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class PostWithPlainComments extends Post
{
    protected $table = 'posts';

    public function plainComments(): HasMany
    {
        return $this->hasMany(PlainComment::class, 'post_id');
    }
}
