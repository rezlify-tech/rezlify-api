<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A website someone brought themselves, served at name.sites.rezlify.com. */
class HostedSite extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = ['live_version' => 'integer', 'taken_down_at' => 'datetime', 'removed_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function versions(): HasMany
    {
        return $this->hasMany(HostedVersion::class)->orderByDesc('number');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(HostedReport::class);
    }

    public function url(): string
    {
        return 'https://'.$this->name.'.'.config('hosting.domain');
    }

    /** live, taken_down (by the owner) or removed (by Rezlify). */
    public function status(): string
    {
        return $this->removed_at ? 'removed' : ($this->taken_down_at ? 'taken_down' : 'live');
    }

    /** @return array<string, mixed> */
    public function present(bool $withVersions = false): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url(),
            'status' => $this->status(),
            'live_version' => $this->live_version,
            'removed_reason' => $this->removed_reason,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ] + ($withVersions ? ['versions' => $this->versions->map(fn (HostedVersion $v) => [
            'number' => $v->number,
            'source' => $v->source,
            'files' => $v->files,
            'bytes' => $v->bytes,
            'created_at' => $v->created_at?->toIso8601String(),
        ])->all()] : []);
    }
}
