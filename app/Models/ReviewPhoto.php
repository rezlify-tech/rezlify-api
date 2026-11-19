<?php

namespace App\Models;

use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A photo of the finished work on a booking review. */
class ReviewPhoto extends Model
{
    public $timestamps = false;

    protected $fillable = ['review_id', 'path', 'width', 'height', 'sort_order'];

    protected function casts(): array
    {
        return ['width' => 'integer', 'height' => 'integer', 'sort_order' => 'integer'];
    }

    public function url(): ?string
    {
        return ImageStore::url($this->path);
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }
}
