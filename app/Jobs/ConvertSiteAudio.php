<?php

namespace App\Jobs;

use App\Models\SiteAudio;
use App\Support\AudioConvert;
use App\Support\ImageStore;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Makes the MP3 for a recording that is not one already. Run with dispatchAfterResponse, so no queue worker is needed. */
class ConvertSiteAudio
{
    use Dispatchable;

    public function __construct(public int $audioId) {}

    public function handle(): void
    {
        $audio = SiteAudio::find($this->audioId);
        if (! $audio || $audio->status !== 'processing' || ! $audio->original_path) {
            return;
        }

        @set_time_limit(0);
        $disk = Storage::disk(ImageStore::disk());
        $in = tempnam(sys_get_temp_dir(), 'audin');
        $out = tempnam(sys_get_temp_dir(), 'audout').'.mp3';

        try {
            $stream = $disk->readStream($audio->original_path);
            if (! is_resource($stream)) {
                throw new \RuntimeException('The upload could not be read.');
            }
            $copy = fopen($in, 'wb');
            stream_copy_to_stream($stream, $copy);
            fclose($copy);
            fclose($stream);

            $seconds = AudioConvert::seconds($in);

            if (! AudioConvert::toMp3($in, $out)) {
                $audio->update(['status' => 'failed', 'error' => 'This recording could not be converted. Try an MP3 or M4A, or export it again.', 'seconds' => $seconds]);

                return;
            }

            $folder = dirname($audio->original_path);
            $path = "{$folder}/play.mp3";
            $disk->put($path, fopen($out, 'rb'), 'public');

            $audio->update(['play_path' => $path, 'play_bytes' => filesize($out), 'seconds' => $seconds, 'status' => 'ready', 'error' => null]);
        } catch (Throwable $e) {
            report($e);
            $audio->update(['status' => 'failed', 'error' => 'This recording could not be converted. Please try again.']);
        } finally {
            @unlink($in);
            @unlink($out);
            @unlink(substr($out, 0, -4));
        }
    }
}
