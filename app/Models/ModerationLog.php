<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ModerationLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['moderator_id', 'subject_type', 'subject_id', 'action', 'reason', 'meta'];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderator_id');
    }

    public static function record(?User $moderator, string $subjectType, string $subjectId, string $action, ?string $reason = null, ?array $meta = null): self
    {
        return self::create([
            'moderator_id' => $moderator?->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'action' => $action,
            'reason' => $reason,
            'meta' => $meta,
        ]);
    }
}
