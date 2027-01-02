<?php

namespace App\Models;

use App\Services\Rezai\RezaiProblem;
use App\Services\Rezai\VisualEdit;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One website someone is making with Rezlify AI. */
class RezaiProject extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = ['charge' => 'array', 'pages' => 'array', 'messages' => 'array', 'version' => 'integer', 'published_version' => 'integer'];

    /** A build that has said nothing for this long died with the server process. */
    public const STUCK_MINUTES = 17;

    /** One still waiting for a free worker is given longer. */
    public const QUEUED_MINUTES = 45;

    public function site(): BelongsTo
    {
        return $this->belongsTo(HostedSite::class, 'hosted_site_id');
    }

    /** Whether the last change by hand can still be taken back. */
    public function canStepBack(): bool
    {
        $messages = $this->messages ?? [];
        $last = end($messages) ?: [];

        return ($last['kind'] ?? '') === 'edit' && ($last['version'] ?? 0) === $this->version && $this->published_version !== $this->version
            && count(glob($this->folder($this->version).'.undo/*', GLOB_ONLYDIR) ?: []) > 0;
    }

    public function folder(?int $version = null): string
    {
        return rtrim(config('rezai.path'), '/').'/'.$this->id.($version === null ? '' : '/v'.$version);
    }

    /** @param  array<string, mixed>  $more */
    public function say(string $from, string $text, array $more = []): void
    {
        $this->messages = array_slice([...($this->messages ?? []), ['from' => $from, 'text' => $text, 'at' => now()->toIso8601String()] + $more], -40);
    }

    /** @return list<string> links to the pictures on the website, or arriving for the one being built */
    public function photos(bool $building): array
    {
        if ($building && $this->step !== 'photos') {
            return [];
        }
        $folder = $this->folder($this->version + ($building ? 1 : 0)).'/images/';
        $files = array_merge(glob($folder.'*.jpg') ?: [], glob($folder.'*.png') ?: []);
        $base = url("/api/rezai-preview/{$this->preview_token}/".($building ? 'building/' : '').'images');

        return array_map(fn ($file) => $base.'/'.basename($file), $files);
    }

    /** @return list<string> every page of the version on show, the home page first */
    public function sitePages(): array
    {
        if ($this->version < 1 || ! is_dir($folder = $this->folder($this->version))) {
            return [];
        }
        $pages = array_map('basename', glob($folder.'/*.html') ?: []);
        usort($pages, fn ($a, $b) => [$a !== 'index.html', $a] <=> [$b !== 'index.html', $b]);

        return array_values($pages);
    }

    /** @return array<string, mixed>|null the plan waiting to be approved: no build has happened since it was written */
    public function pendingPlan(): ?array
    {
        foreach (array_reverse($this->messages ?? []) as $message) {
            if (($message['kind'] ?? '') === 'proposal') {
                return $message;
            }
            if (isset($message['version']) && ($message['kind'] ?? '') !== 'edit') {
                return null;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function samples(): array
    {
        $home = $this->version > 0 ? $this->folder($this->version).'/index.html' : null;
        if (! $home || ! is_file($home) || ! preg_match('/<meta\s+name="rz-sample"\s+content="([^"]*)"/i', (string) file_get_contents($home), $found)) {
            return [];
        }
        // Only what is still on the pages: a name they have replaced is no longer a sample.
        $seen = '';
        foreach (glob($this->folder($this->version).'/*.html') ?: [] as $page) {
            $body = preg_replace('~<(head|script|style)\b.*?</\1>~is', ' ', (string) file_get_contents($page));
            $seen .= ' '.html_entity_decode(strip_tags((string) $body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $names = array_map(fn (string $n) => trim(html_entity_decode($n, ENT_QUOTES | ENT_HTML5, 'UTF-8')), explode('|', $found[1]));

        return array_slice(array_values(array_filter($names, fn (string $n) => $n !== '' && str_contains($seen, $n))), 0, 8);
    }

    /**
     * The picture that is waiting for their own face: marked by the builder, and not yet a cut-out of theirs.
     *
     * @return array{page: string, index: int, src: string}|null
     */
    public function wantsPhoto(): ?array
    {
        foreach ($this->version > 0 ? $this->sitePages() : [] as $page) {
            $file = $this->folder($this->version).'/'.$page;
            $html = is_file($file) ? (string) file_get_contents($file) : '';
            if (! str_contains($html, 'data-rz-you')) {
                continue;
            }
            try {
                $marked = VisualEdit::mark($html);
            } catch (RezaiProblem) {
                continue;
            }
            if (preg_match('~<img\b[^>]*\bdata-rz-you\b[^>]*>~i', $marked, $img)
                && preg_match('~\sdata-rz-img="(\d+)"~', $img[0], $number)
                && preg_match('~\ssrc="([^"]*)"~i', $img[0], $src)
                && ! preg_match('~^(\.\./)*images/own-[^/]+\.png$~', $src[1])) {
                return ['page' => $page, 'index' => (int) $number[1], 'src' => html_entity_decode($src[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')];
            }
        }

        return null;
    }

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
            'site_pages' => $this->sitePages(),
            'photos' => $this->photos($this->status === 'working' && ! $stuck),
            'messages' => array_map(fn (array $m) => array_diff_key($m, ['brief' => 1, 'pictures' => 1]), $this->messages ?? []),
            'plan_open' => $this->status !== 'working' && $this->pendingPlan() !== null,
            'error' => $stuck ? 'The build stopped before it finished. Please try again.' : $this->error,
            'version' => $this->version,
            'can_undo' => $this->version > 1 && is_dir($this->folder($this->version - 1)),
            'preview_url' => $this->version > 0 ? url("/api/rezai-preview/{$this->preview_token}/index.html") : null,
            'site' => $site ? ['name' => $site->name, 'url' => $site->url(), 'status' => $site->status(),
                'new_messages' => RezaiEnquiry::query()->where('hosted_site_id', $site->id)->whereNull('read_at')->count()] : null,
            'can_step_back' => $this->canStepBack(),
            'samples' => $this->samples(),
            'wants_photo' => $this->wantsPhoto(),
            'unpublished_changes' => $site !== null && $this->published_version !== $this->version,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
