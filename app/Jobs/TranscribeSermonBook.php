<?php

namespace App\Jobs;

use App\Models\SermonBook;
use App\Models\SiteAudio;
use App\Services\Transcribe\SpeechToText;
use App\Services\Transcribe\TranscribeFailed;
use App\Support\AudioSplit;
use App\Support\ImageStore;
use App\Support\Paragraphs;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** Turns the recording of a new book into the book's first chapter. Run with dispatchAfterResponse, so no queue worker is needed. */
class TranscribeSermonBook
{
    use Dispatchable;

    public function __construct(public int $bookId) {}

    public function handle(SpeechToText $speech): void
    {
        $book = SermonBook::find($this->bookId);
        if (! $book || $book->transcript_status !== 'working') {
            return;
        }

        @set_time_limit(0);
        $audio = SiteAudio::where('user_id', $book->user_id)->find($book->audio_id);
        $path = $audio?->play_path ?: $audio?->original_path;
        if (! $audio || ! $path) {
            $this->fail('That recording is no longer in your audio library.');

            return;
        }

        $dir = sys_get_temp_dir().'/bk'.Str::lower(Str::random(12));
        File::makeDirectory($dir, 0700, true);

        try {
            $stream = Storage::disk(ImageStore::disk())->readStream($path);
            if (! is_resource($stream)) {
                throw new TranscribeFailed('The recording could not be read.');
            }
            $whole = $dir.'/whole';
            $copy = fopen($whole, 'wb');
            stream_copy_to_stream($stream, $copy);
            fclose($copy);
            fclose($stream);

            $pieces = AudioSplit::chunks($whole, $dir, (int) config('transcribe.chunk_seconds', 600));
            $total = count($pieces);
            $texts = [];

            foreach ($pieces as $i => $piece) {
                if (! SermonBook::whereKey($this->bookId)->exists()) {
                    return; // the book was deleted while this ran
                }
                $texts[] = $speech->transcribe($piece);
                SermonBook::whereKey($this->bookId)->update(['transcript_progress' => (int) min(95, round((($i + 1) / $total) * 95))]);
            }

            $body = Paragraphs::from(implode(' ', array_filter($texts)));
            if ($body === '') {
                throw new TranscribeFailed('No speech could be found in this recording.');
            }

            $fresh = SermonBook::find($this->bookId);
            if (! $fresh) {
                return;
            }
            $fresh->chapters = [['id' => Str::lower(Str::random(8)), 'title' => 'Transcript', 'body' => $body]];
            $fresh->transcript_status = 'ready';
            $fresh->transcript_progress = 100;
            $fresh->transcript_error = null;
            $fresh->save();
        } catch (TranscribeFailed $e) {
            $this->fail($e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->fail('This recording could not be turned into text. Please try again.');
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function fail(string $message): void
    {
        SermonBook::whereKey($this->bookId)->update(['transcript_status' => 'failed', 'transcript_error' => mb_substr($message, 0, 200)]);
    }
}
