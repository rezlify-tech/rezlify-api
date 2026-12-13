<?php

namespace App\Support;

use Symfony\Component\Process\Process;

/** Cuts a long recording into short, small pieces (mono, 32 kbps) that a speech service accepts. */
class AudioSplit
{
    /** Tests set this to skip ffmpeg: fn (string $file, string $dir): list<string>. */
    public static ?\Closure $fake = null;

    public static function available(): bool
    {
        return self::$fake !== null || AudioConvert::available();
    }

    /**
     * @return list<string> the pieces, in order, inside $dir
     *
     * @throws \RuntimeException
     */
    public static function chunks(string $file, string $dir, int $seconds): array
    {
        if (self::$fake) {
            return (self::$fake)($file, $dir);
        }

        $ffmpeg = AudioConvert::binary('ffmpeg');
        if ($ffmpeg === null) {
            throw new \RuntimeException('The server cannot process audio yet.');
        }

        $process = new Process([
            $ffmpeg, '-nostdin', '-y', '-i', $file, '-vn', '-map_metadata', '-1',
            '-ac', '1', '-ar', '16000', '-c:a', 'libmp3lame', '-b:a', '32k',
            '-f', 'segment', '-segment_time', (string) $seconds, '-reset_timestamps', '1',
            $dir.'/part%03d.mp3',
        ]);
        $process->setTimeout(3600);
        $process->run();

        $files = glob($dir.'/part*.mp3') ?: [];
        sort($files);
        if (! $process->isSuccessful() || $files === []) {
            throw new \RuntimeException('The recording could not be read.');
        }

        return $files;
    }
}
