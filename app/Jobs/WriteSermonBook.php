<?php

namespace App\Jobs;

use App\Models\SermonBook;
use App\Services\Transcribe\BookWriter;
use App\Services\Transcribe\TranscribeFailed;
use App\Support\Bible;
use App\Support\BookText;
use App\Support\Paragraphs;
use App\Support\SpokenCleanup;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step two of "write it as a book": writes each chapter of the plan the author approved, one at a time.
 * The result waits in ai_draft until the author accepts it, exactly like the tidy; the book's own text is never touched here.
 */
class WriteSermonBook
{
    use Dispatchable;

    public function __construct(public int $bookId) {}

    public function handle(BookWriter $writer): void
    {
        $book = SermonBook::find($this->bookId);
        $draft = $book?->ai_draft;
        if (! $book || $book->ai_status !== 'working' || ! is_array($draft) || ($draft['stage'] ?? '') !== 'writing') {
            return;
        }

        @set_time_limit(0);
        $scripture = (bool) ($draft['scripture'] ?? false);
        $factor = BookWriter::LENGTHS[$draft['length'] ?? 'fuller'] ?? BookWriter::LENGTHS['fuller'];
        $parts = (array) ($draft['parts'] ?? []);
        $plan = (array) ($draft['outline'] ?? []);

        try {
            // Chapters written before a failure are kept, so trying again carries on from where it stopped.
            $chapters = array_values((array) ($draft['done'] ?? []));
            $fallbacks = (int) ($draft['done_fallbacks'] ?? 0);
            $scriptures = (int) ($draft['done_scriptures'] ?? 0);
            $count = count($plan);

            foreach ($plan as $i => $c) {
                if ($i < count($chapters)) {
                    continue;
                }
                if (! SermonBook::whereKey($this->bookId)->where('ai_status', 'working')->exists()) {
                    return;
                }

                // A book that starts from the author's idea has no sermon to draw on: it is written from the idea and the plan.
                if (is_array($idea = \App\Support\IdeaBook::brief($book))) {
                    $chapters[] = \App\Support\IdeaBook::chapter($writer, $idea, $plan, $i, $chapters, (string) ($draft['length'] ?? 'fuller'));
                    SermonBook::whereKey($this->bookId)->update(['ai_progress' => (int) min(97, round((($i + 1) / $count) * 97))]);
                    $this->keep($chapters, $fallbacks, $scriptures);

                    continue;
                }

                $sources = array_values(array_filter(array_map(fn ($n) => $parts[(int) $n - 1] ?? null, (array) $c['sources']), fn ($p) => is_string($p) && $p !== ''));
                $source = implode("\n\n", $sources);
                $sourceWords = SpokenCleanup::wordCount($source);
                $target = (int) max(100, min(1400, round($sourceWords * $factor / 10) * 10));

                $text = $writer->chapter((string) $c['title'], (array) ($c['points'] ?? []), $source, $target, $scripture);
                $words = SpokenCleanup::wordCount(Bible::strip($text));

                // A reply that is nearly empty is not a chapter: keep the plain cleaned words and say so.
                if ($text === '' || $words < $target * 0.25) {
                    $fallbacks++;
                    $text = Paragraphs::from($source);
                } elseif ($words < $target * 0.6) {
                    // The model wrote a summary. Ask once for the full chapter, and keep it only if it is longer.
                    $longer = $writer->expand((string) $c['title'], $text, $source, $target);
                    if (SpokenCleanup::wordCount(Bible::strip($longer)) > $words) {
                        $text = $longer;
                    }
                }

                // A book is in the author's own voice: if the model still wrote "the preacher says", ask once for it again.
                if ($text !== '' && BookText::speaksOfPreacher($text)) {
                    $again = $writer->ownVoice($text, $target);
                    if ($again !== '' && ! BookText::speaksOfPreacher($again) && SpokenCleanup::wordCount($again) >= SpokenCleanup::wordCount($text) * 0.8) {
                        $text = $again;
                    }
                }
                // Verses the model typed out itself become markers, so the words come from our King James text.
                $text = BookText::clean($text);

                $expanded = Bible::expand($text);
                $scriptures += $expanded['added'];
                $body = trim(str_replace(['[[', ']]'], ['⟦', '⟧'], $expanded['text']));

                $chapters[] = [
                    'id' => Str::lower(Str::random(8)),
                    'title' => trim((string) $c['title']) !== '' ? Str::limit(trim((string) $c['title']), 90, '') : 'Chapter '.($i + 1),
                    'body' => $body,
                ];

                SermonBook::whereKey($this->bookId)->update(['ai_progress' => (int) min(97, round((($i + 1) / $count) * 97))]);
                $this->keep($chapters, $fallbacks, $scriptures);
            }

            if ($chapters === []) {
                throw new TranscribeFailed('There is nothing to write.');
            }

            $joined = implode("\n\n", array_column($chapters, 'body'));

            $fresh = SermonBook::find($this->bookId);
            if (! $fresh || $fresh->ai_status !== 'working') {
                return;
            }
            $fresh->ai_draft = [
                'chapters' => $chapters,
                'title' => Str::limit((string) ($draft['title'] ?? ''), 120, ''),
                'blurb' => Str::limit((string) ($draft['blurb'] ?? ''), 420, ''),
                'samples' => [],
                'words_before' => (int) ($draft['words'] ?? 0),
                'words_after' => SpokenCleanup::wordCount(str_replace(['⟦', '⟧'], '', $joined)),
                'doubts' => preg_match_all('/⟦[^⟧]*⟧/u', $joined),
                'fallbacks' => $fallbacks,
                'scriptures' => $scriptures,
                'strength' => 'book',
            ];
            $fresh->ai_status = 'ready';
            $fresh->ai_progress = 100;
            $fresh->ai_error = null;
            $fresh->save();
            \App\Support\Emails::bookWritten($fresh, 'write', true);
        } catch (TranscribeFailed $e) {
            $this->fail($e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->fail('The book could not be written. Please try again.');
        }
    }

    /** Saves the chapters finished so far with the plan, so a failure does not lose them. */
    private function keep(array $chapters, int $fallbacks, int $scriptures): void
    {
        $book = SermonBook::find($this->bookId);
        if (! $book || $book->ai_status !== 'working' || ! is_array($book->ai_draft)) {
            return;
        }
        $d = $book->ai_draft;
        $d['done'] = $chapters;
        $d['done_fallbacks'] = $fallbacks;
        $d['done_scriptures'] = $scriptures;
        $book->ai_draft = $d;
        $book->save();
    }

    private function fail(string $message): void
    {
        $wasWorking = SermonBook::whereKey($this->bookId)->where('ai_status', 'working')->exists();
        SermonBook::whereKey($this->bookId)->update(['ai_status' => 'failed', 'ai_error' => mb_substr($message, 0, 200)]);
        if ($wasWorking) {
            \App\Support\Emails::bookWritten(SermonBook::find($this->bookId), 'write', false, $message);
        }
    }
}
