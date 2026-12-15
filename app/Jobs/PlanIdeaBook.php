<?php

namespace App\Jobs;

use App\Models\SermonBook;
use App\Services\Transcribe\BookWriter;
use App\Services\Transcribe\TranscribeFailed;
use App\Support\IdeaBook;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step one of "write a book with AI": turns the author's idea into a chapter plan they can change.
 * The plan waits in ai_draft in the same shape as the plan of a sermon, so the same screens and the same writing step carry on from it.
 */
class PlanIdeaBook
{
    use Dispatchable;

    public function __construct(public int $bookId) {}

    public function handle(BookWriter $writer): void
    {
        $book = SermonBook::find($this->bookId);
        if (! $book || $book->ai_status !== 'working') {
            return;
        }
        $brief = IdeaBook::brief($book);
        if ($brief === null) {
            $this->fail('This book has no idea to write from.');

            return;
        }

        @set_time_limit(0);
        try {
            $plan = $writer->ideaOutline($brief);
            if (! empty($plan['refuse'])) {
                $this->fail($plan['refuse'] !== '' ? $plan['refuse'] : 'We cannot write a book on that.');

                return;
            }

            $fresh = SermonBook::find($this->bookId);
            if (! $fresh || $fresh->ai_status !== 'working') {
                return;
            }

            $outline = array_map(fn ($c) => ['title' => $c['title'], 'points' => $c['points'], 'sources' => [1]], $plan['chapters']);
            $fresh->ai_draft = [
                'stage' => 'outline',
                'title' => Str::limit($plan['title'], 120, ''),
                'subtitle' => Str::limit($plan['subtitle'], 200, ''),
                'blurb' => Str::limit($plan['blurb'], 420, ''),
                'outline' => $outline,
                // One part of "source" holds the idea, so the screens that count and choose parts still work.
                'parts' => [Str::limit((string) $brief['idea'], 2000, '')],
                'words' => 0,
            ];
            $fresh->ai_brief = json_encode(array_merge($brief, ['cast' => $plan['cast']]), JSON_UNESCAPED_UNICODE);

            // The author may leave the title for the AI to choose.
            if (! empty($brief['title_from_ai']) && $plan['title'] !== '') {
                $fresh->title = Str::limit($plan['title'], 160, '');
            }
            if (trim((string) ($fresh->subtitle ?? '')) === '' && $plan['subtitle'] !== '') {
                $fresh->subtitle = Str::limit($plan['subtitle'], 200, '');
            }

            $fresh->ai_status = 'ready';
            $fresh->ai_progress = 100;
            $fresh->ai_error = null;
            $fresh->save();
        } catch (TranscribeFailed $e) {
            $this->fail($e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->fail('The book could not be planned. Please try again.');
        }
    }

    private function fail(string $message): void
    {
        SermonBook::whereKey($this->bookId)->where('ai_status', 'working')->update(['ai_status' => 'failed', 'ai_error' => mb_substr($message, 0, 200)]);
    }
}
