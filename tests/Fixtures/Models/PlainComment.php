<?php

namespace Daika7ana\LaravelModelCache\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

class PlainComment extends Model
{
    protected $table = 'comments';

    protected $fillable = [
        'post_id',
        'author',
        'body',
        'commentable_id',
        'commentable_type',
    ];
}
