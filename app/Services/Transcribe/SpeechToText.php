<?php

namespace App\Services\Transcribe;

use Illuminate\Support\Facades\Http;

/** Speech to text through Groq's Whisper (free tier). Behind this one class, so another service can replace it later. */
class SpeechToText
{
    /** Tests set this so a "wait and try again" does not really wait. */
    public static ?\Closure $sleeper = null;

    public static function enabled(): bool
    {
        return config('transcribe.driver') === 'groq' && filled(config('transcribe.groq.key'));
    }

    /** The words in one audio file (a few minutes long, a few megabytes). */
    public function transcribe(string $file): string
    {
        $cfg = (array) config('transcribe.groq');

        for ($try = 0;; $try++) {
            try {
                $res = Http::withToken((string) $cfg['key'])
                    ->timeout(300)
                    ->attach('file', (string) file_get_contents($file), basename($file))
                    ->post(rtrim((string) $cfg['base_url'], '/').'/audio/transcriptions', [
                        'model' => $cfg['model'],
                        'response_format' => 'json',
                        'temperature' => 0,
                        'language' => 'en',
                    ]);
            } catch (\Throwable $e) {
                report($e);
                throw new TranscribeFailed('We could not reach the transcription service. Please try again in a moment.');
            }

            // The free tier allows a limited amount of audio per hour: wait as told, a few times, then give up kindly.
            if ($res->status() === 429) {
                if ($try >= 4) {
                    throw new TranscribeFailed('The free transcription service is busy right now. Please try again in about an hour.');
                }
                $wait = (int) $res->header('retry-after');
                $this->wait($wait > 0 ? min($wait, 120) : 20);

                continue;
            }
            if ($res->failed()) {
                report(new \RuntimeException('Transcription failed with status '.$res->status().': '.mb_substr($res->body(), 0, 300)));
                throw new TranscribeFailed($res->status() === 401 ? 'The transcription service is not set up correctly. Please tell support.' : 'This recording could not be turned into text. Please try again.');
            }

            return trim((string) $res->json('text'));
        }
    }

    private function wait(int $seconds): void
    {
        if (self::$sleeper) {
            (self::$sleeper)($seconds);

            return;
        }
        sleep($seconds);
    }
}
