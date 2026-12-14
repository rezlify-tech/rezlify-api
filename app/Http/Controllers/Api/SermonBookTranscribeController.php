<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\TranscribeSermonBook;
use App\Models\SermonBook;
use App\Models\SiteAudio;
use App\Services\Transcribe\SpeechToText;
use App\Support\AudioSplit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Starting a book from a recording: the recording is turned into text in the background, and the book fills in when it is done. */
class SermonBookTranscribeController extends Controller
{
    /** POST /api/me/books/from-audio */
    public function fromAudio(Request $request): JsonResponse
    {
        $data = $request->validate([
            'audio_id' => ['required', 'integer'],
            'title' => ['nullable', 'string', 'max:160'],
            'author' => ['nullable', 'string', 'max:100'],
        ]);

        if ($unavailable = $this->unavailable()) {
            return $unavailable;
        }

        $audio = SiteAudio::where('user_id', $request->user()->id)->whereKey($data['audio_id'])->firstOrFail();
        if (! $audio->isReady()) {
            throw ValidationException::withMessages(['audio_id' => 'That recording is not ready yet. Try again in a moment.']);
        }
        if ($audio->seconds !== null && $audio->seconds > (int) config('transcribe.max_seconds', 14400)) {
            $hours = round(((int) config('transcribe.max_seconds', 14400)) / 3600, 1);
            throw ValidationException::withMessages(['audio_id' => 'Recordings up to '.$hours.' hours long can be turned into a book. Cut this one into parts.']);
        }
        if (SermonBook::where('user_id', $request->user()->id)->count() >= SermonBook::MAX_PER_PERSON) {
            throw ValidationException::withMessages(['title' => 'You have reached the most books you can keep. Delete one you no longer need.']);
        }

        $title = trim((string) ($data['title'] ?? '')) ?: $audio->title;
        $book = new SermonBook([
            'title' => mb_substr($title, 0, 160),
            'author' => isset($data['author']) ? trim($data['author']) : null,
            'audio_id' => $audio->id,
            'design' => 'classic',
            'settings' => ['accent' => '#2f6f8f', 'font' => 'auto', 'size' => 1],
            'chapters' => [],
        ]);
        $book->user_id = $request->user()->id;
        $book->transcript_status = 'working';
        $book->transcript_progress = 0;
        $book->save();

        TranscribeSermonBook::dispatchAfterResponse($book->id);

        return response()->json(['data' => $book->present()], 201);
    }

    /** POST /api/me/books/{id}/transcript/retry: try again after a failure. */
    public function retry(Request $request, int $id): JsonResponse
    {
        $book = SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
        if ($book->transcript_status !== 'failed') {
            return response()->json(['message' => 'Nothing to try again.'], 422);
        }
        if ($unavailable = $this->unavailable()) {
            return $unavailable;
        }

        $book->transcript_status = 'working';
        $book->transcript_progress = 0;
        $book->transcript_error = null;
        $book->save();

        TranscribeSermonBook::dispatchAfterResponse($book->id);

        return response()->json(['data' => $book->present()]);
    }

    private function unavailable(): ?JsonResponse
    {
        if (! SpeechToText::enabled()) {
            return response()->json(['message' => 'Turning recordings into text is not switched on yet. Please try again later.'], 503);
        }
        if (! AudioSplit::available()) {
            return response()->json(['message' => 'The server cannot process audio yet. Please try again later.'], 503);
        }

        return null;
    }
}
