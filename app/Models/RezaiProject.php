<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One website someone is making with Rezlify AI. */
class RezaiProject extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = ['pages' => 'array', 'messages' => 'array', 'version' => 'integer', 'published_version' => 'integer'];

    /** A build that has said nothing for this long died with the server process. */
    public const STUCK_MINUTES = 17;

    /** One still waiting for a free worker is given longer. */
    public const QUEUED_MINUTES = 45;

    public function site(): BelongsTo
    {
        return $this->belongsTo(HostedSite::class, 'hosted_site_id');
    }

    public function folder(?int $version = null): string
    {
        return rtrim(config('rezai.path'), '/').'/'.$this->id.($version === null ? '' : '/v'.$version);
    }

    public function say(string $from, string $text): void
    {
        $this->messages = array_slice([...($this->messages ?? []), ['from' => $from, 'text' => $text]], -40);
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        $minutes = $this->step === 'queued' ? self::QUEUED_MINUTES : self::STUCK_MINUTES;
        $stuck = $this->status === 'working' && $this->updated_at?->lt(now()->subMinutes($minutes));
        $site = $this->site;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'status' => $stuck ? 'failed' : $this->status,
            'step' => $stuck ? null : ($this->step === 'queued' ? 'design' : $this->step),
            'pages' => $this->pages ?? [],
            'messages' => $this->messages ?? [],
            'error' => $stuck ? 'The build stopped before it finished. Please try again.' : $this->error,
            'version' => $this->version,
            'can_undo' => $this->version > 1 && is_dir($this->folder($this->version - 1)),
            'preview_url' => $this->version > 0 ? url("/api/rezai-preview/{$this->preview_token}/index.html") : null,
            'site' => $site ? ['name' => $site->name, 'url' => $site->url(), 'status' => $site->status()] : null,
            'unpublished_changes' => $site !== null && $this->published_version !== $this->version,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
