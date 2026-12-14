<?php

namespace App\Jobs;

use App\Models\SermonBook;
use App\Services\Transcribe\TextEditor;
use App\Services\Transcribe\TranscribeFailed;
use App\Support\Bible;
use App\Support\Paragraphs;
use App\Support\PullQuotes;
use App\Support\SpokenCleanup;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prepares a tidied version of a book's text: plain clean-up, then the writing model piece by piece, then the chapters.
 * The result waits in ai_draft until the author accepts it; the book's own text is never touched here.
 * Run with dispatchAfterResponse, so no queue worker is needed.
 */
class TidySermonBook
{
    use Dispatchable;

    public function __construct(public int $bookId) {}

    public function handle(TextEditor $editor): void
    {
        $book = SermonBook::find($this->bookId);
        if (! $book || $book->ai_status !== 'working') {
            return;
        }

        @set_time_limit(0);
        // ai_strength is "light" or "full", then b (put in Bible passages) and q (mark quotable lines) when asked for.
        $mode = (string) $book->ai_strength;
        $full = str_starts_with($mode, 'full');
        $extras = substr($mode, $full ? 4 : 5);
        $scripture = str_contains($extras, 'b');
        $quotes = str_contains($extras, 'q');

        try {
            $original = implode("\n\n", array_map(fn ($c) => (string) ($c['body'] ?? ''), (array) $book->chapters));
            $windows = SpokenCleanup::windows(SpokenCleanup::clean($original, $full), (int) config('transcribe.tidy_window_words', 700));
            if ($windows === []) {
                throw new TranscribeFailed('There is no text to tidy.');
            }

            $paragraphs = [];
            $samples = [];
            $fallbacks = 0;
            $scriptures = 0;
            $quoted = 0;
            $count = count($windows);

            foreach ($windows as $i => $window) {
                if (! SermonBook::whereKey($this->bookId)->where('ai_status', 'working')->exists()) {
                    return; // discarded, or the book was deleted, while this ran
                }

                $tidied = $editor->tidy($window, $full, $scripture, $quotes);
                $before = SpokenCleanup::wordCount($window);
                $after = SpokenCleanup::wordCount(str_replace(['[[', ']]'], '', Bible::strip($tidied)));

                // A reply that lost most of the words, or added many, is not a tidy: keep the plain text and say so.
                // With scripture on, the preacher's reading is replaced by a marker and the comments are tightened, so more may go.
                $least = $scripture ? 0.3 : 0.45;
                if ($tidied === '' || $after < $before * $least || $after > $before * 1.15) {
                    $fallbacks++;
                    $tidied = Paragraphs::from($window);
                } else {
                    $samples[] = ['lost' => $before - $after, 'before' => Str::limit($window, 520), 'after' => Str::limit(preg_replace('/\{\{([^{}]+)\}\}/u', '[$1 goes here]', str_replace(['[[', ']]'], ['⟦', '⟧'], $tidied)), 520)];
                }

                if ($quotes) {
                    $marked = PullQuotes::apply($tidied);
                    $tidied = $marked['text'];
                    $quoted += $marked['added'];
                }
                if ($scripture) {
                    $expanded = Bible::expand($tidied);
                    $tidied = $expanded['text'];
                    $scriptures += $expanded['added'];
                }

                foreach (preg_split('/\n\s*\n/u', $tidied) ?: [] as $p) {
                    $p = trim((string) preg_replace('/\s+/u', ' ', $p));
                    if ($p !== '') {
                        $paragraphs[] = str_replace(['[[', ']]'], ['⟦', '⟧'], $p);
                    }
                }

                SermonBook::whereKey($this->bookId)->update(['ai_progress' => (int) min(88, round((($i + 1) / $count) * 88))]);
            }

            if ($paragraphs === []) {
                throw new TranscribeFailed('There is no text to tidy.');
            }

            $plain = array_map(fn ($p) => str_replace(['⟦', '⟧'], '', $p), $paragraphs);
            $plan = $this->plan($editor, $plain);
            $chapters = $this->chapters($paragraphs, $plan['chapters']);
            SermonBook::whereKey($this->bookId)->update(['ai_progress' => 96]);

            usort($samples, fn ($a, $b) => $b['lost'] <=> $a['lost']);
            $joined = implode("\n\n", $paragraphs);

            $fresh = SermonBook::find($this->bookId);
            if (! $fresh || $fresh->ai_status !== 'working') {
                return;
            }
            $fresh->ai_draft = [
                'chapters' => $chapters,
                'title' => Str::limit($plan['title'], 120, ''),
                'blurb' => Str::limit($plan['blurb'], 420, ''),
                'samples' => array_map(fn ($s) => ['before' => $s['before'], 'after' => $s['after']], array_slice($samples, 0, 3)),
                'words_before' => SpokenCleanup::wordCount($original),
                'words_after' => SpokenCleanup::wordCount(str_replace(['⟦', '⟧'], '', $joined)),
                'doubts' => preg_match_all('/⟦[^⟧]*⟧/u', $joined),
                'fallbacks' => $fallbacks,
                'scriptures' => $scriptures,
                'quotes' => $quoted,
                'strength' => $full ? 'full' : 'light',
            ];
            $fresh->ai_status = 'ready';
            $fresh->ai_progress = 100;
            $fresh->ai_error = null;
            $fresh->save();
            \App\Support\Emails::bookWritten($fresh, 'tidy', true);
        } catch (TranscribeFailed $e) {
            $this->fail($e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->fail('The text could not be tidied. Please try again.');
        }
    }

    /** The model's chapter plan, or an empty one when it could not be had (the chapters are then cut by length). */
    private function plan(TextEditor $editor, array $plain): array
    {
        try {
            return $editor->outline($plain);
        } catch (Throwable $e) {
            // The tidying is the costly part and is done: a failed chapter plan only means the chapters are cut by length.
            report($e);

            return ['title' => '', 'blurb' => '', 'chapters' => []];
        }
    }

    /**
     * @param  list<string>  $paragraphs
     * @param  list<array{start: int, title: string}>  $plan
     * @return list<array{id: string, title: string, body: string}>
     */
    private function chapters(array $paragraphs, array $plan): array
    {
        $n = count($paragraphs);
        $starts = [];
        foreach ($plan as $c) {
            if ($c['start'] >= 1 && $c['start'] <= $n) {
                $starts[$c['start']] = $c['title'] !== '' ? Str::limit($c['title'], 90, '') : '';
            }
        }
        ksort($starts);
        $good = count($starts) >= 2 && count($starts) <= 14;

        if (! $good) {
            // No usable plan: cut into parts of about 1,200 words.
            $starts = [];
            $words = 0;
            $part = 0;
            foreach ($paragraphs as $i => $p) {
                if ($i === 0 || $words >= 1200) {
                    $part++;
                    $starts[$i + 1] = 'Part '.$part;
                    $words = 0;
                }
                $words += SpokenCleanup::wordCount($p);
            }
        } elseif (! isset($starts[1])) {
            $starts = [1 => 'Opening'] + $starts;
        }

        $out = [];
        $keys = array_keys($starts);
        foreach ($keys as $k => $start) {
            $end = ($keys[$k + 1] ?? $n + 1) - 1;
            $body = implode("\n\n", array_slice($paragraphs, $start - 1, $end - $start + 1));
            $out[] = ['id' => Str::lower(Str::random(8)), 'title' => $starts[$start] !== '' ? $starts[$start] : 'Chapter '.($k + 1), 'body' => $body];
        }

        return $out;
    }

    private function fail(string $message): void
    {
        $wasWorking = SermonBook::whereKey($this->bookId)->where('ai_status', 'working')->exists();
        SermonBook::whereKey($this->bookId)->update(['ai_status' => 'failed', 'ai_error' => mb_substr($message, 0, 200)]);
        if ($wasWorking) {
            \App\Support\Emails::bookWritten(SermonBook::find($this->bookId), 'tidy', false, $message);
        }
    }
}
