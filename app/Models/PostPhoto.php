<?php

namespace App\Models;

use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One photo on a feed post. */
class PostPhoto extends Model
{
    public $timestamps = false;

    protected $fillable = ['path', 'width', 'height', 'sort_order'];

    protected function casts(): array
    {
        return ['width' => 'integer', 'height' => 'integer', 'sort_order' => 'integer'];
    }

    public function url(): ?string
    {
        return ImageStore::url($this->path);
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }
}
