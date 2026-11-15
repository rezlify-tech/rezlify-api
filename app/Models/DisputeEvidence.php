<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class DisputeEvidence extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'dispute_evidence';

    protected $fillable = ['dispute_id', 'user_id', 'path', 'note'];

    protected $appends = ['url'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function dispute(): BelongsTo
    {
        return $this->belongsTo(Dispute::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getUrlAttribute(): string
    {
        return Storage::url($this->path);
    }
}
