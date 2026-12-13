<?php

namespace App\Jobs;

use App\Models\SermonBook;
use App\Services\Transcribe\BookWriter;
use App\Services\Transcribe\TranscribeFailed;
use App\Support\SpokenCleanup;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step one of "write it as a book": notes on each part of the teaching, then a chapter plan for the author to change.
 * The plan waits in ai_draft (under "outline", never "chapters", so it can not be accepted as the book's text).
 * Run with dispatchAfterResponse, so no queue worker is needed.
 */
class PlanSermonBook
{
    use Dispatchable;

    public function __construct(public int $bookId) {}

    public function handle(BookWriter $writer): void
    {
        $book = SermonBook::find($this->bookId);
        // Only while the plan is being made: a book that is already being written (it has a draft) is left alone.
        if (! $book || $book->ai_status !== 'working' || $book->ai_draft !== null) {
            return;
        }

        @set_time_limit(0);

        try {
            $original = implode("\n\n", array_map(fn ($c) => (string) ($c['body'] ?? ''), (array) $book->chapters));
            $parts = SpokenCleanup::windows(SpokenCleanup::clean($original, true), (int) config('transcribe.write_window_words', 900));
            if ($parts === []) {
                throw new TranscribeFailed('There is no text to write from.');
            }

            $notes = [];
            $count = count($parts);
            foreach ($parts as $i => $part) {
                if (! SermonBook::whereKey($this->bookId)->where('ai_status', 'working')->exists()) {
                    return; // discarded, or the book was deleted, while this ran
                }
                $notes[] = $writer->notes($part);
                SermonBook::whereKey($this->bookId)->update(['ai_progress' => (int) min(85, round((($i + 1) / $count) * 85))]);
            }

            $plan = $writer->outline($notes);

            $fresh = SermonBook::find($this->bookId);
            if (! $fresh || $fresh->ai_status !== 'working') {
                return;
            }
            $fresh->ai_draft = [
                'stage' => 'outline',
                'title' => Str::limit($plan['title'], 120, ''),
                'subtitle' => Str::limit($plan['subtitle'], 160, ''),
                'blurb' => Str::limit($plan['blurb'], 420, ''),
                'outline' => array_map(fn ($c) => [
                    'title' => Str::limit($c['title'], 90, ''),
                    'points' => array_map(fn ($p) => Str::limit($p, 300, ''), $c['points']),
                    'sources' => $c['sources'],
                ], $plan['chapters']),
                'parts' => $parts,
                'words' => SpokenCleanup::wordCount($original),
            ];
            $fresh->ai_status = 'ready';
            $fresh->ai_progress = 100;
            $fresh->ai_error = null;
            $fresh->save();
        } catch (TranscribeFailed $e) {
            $this->fail($e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->fail('The book plan could not be made. Please try again.');
        }
    }

    private function fail(string $message): void
    {
        SermonBook::whereKey($this->bookId)->update(['ai_status' => 'failed', 'ai_error' => mb_substr($message, 0, 200)]);
    }
}
