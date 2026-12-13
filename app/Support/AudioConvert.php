<?php

namespace App\Support;

/**
 * Turns a recording into an MP3 that plays on every phone, using ffmpeg on the server. Plain PHP, no packages.
 * Nothing here throws: a missing converter or a broken file is an answer (false / null), so the caller can say what happened.
 */
class AudioConvert
{
    /** Kinds of file that play in every browser and on every phone as they are, so they are kept untouched. */
    public const PLAYS_EVERYWHERE = ['mp3', 'm4a', 'aac'];

    /** Everything we accept: the rest is converted to MP3. Telegram and WhatsApp voice notes are ogg, oga or opus. */
    public const ACCEPTED = ['mp3', 'm4a', 'aac', 'wav', 'ogg', 'oga', 'opus', 'webm', 'mp4', '3gp', 'amr', 'flac', 'wma'];

    private static array $found = [];

    /** The full path of a program, or null when it is not installed. */
    public static function binary(string $name): ?string
    {
        if (array_key_exists($name, self::$found)) {
            return self::$found[$name];
        }

        $dirs = array_merge(explode(PATH_SEPARATOR, (string) getenv('PATH')), ['/usr/bin', '/usr/local/bin', '/opt/homebrew/bin']);
        foreach ($dirs as $dir) {
            $file = rtrim($dir, '/')."/{$name}";
            if ($dir !== '' && is_file($file) && is_executable($file)) {
                return self::$found[$name] = $file;
            }
        }

        return self::$found[$name] = null;
    }

    public static function available(): bool
    {
        return self::binary('ffmpeg') !== null;
    }

    public static function playsAsItIs(string $ext): bool
    {
        return in_array(strtolower($ext), self::PLAYS_EVERYWHERE, true);
    }

    /** How long the recording is, in whole seconds, or null when that cannot be told. */
    public static function seconds(string $file): ?int
    {
        $probe = self::binary('ffprobe');
        if ($probe === null) {
            return null;
        }

        [$ok, $out] = self::run([$probe, '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $file], 60);
        $value = trim($out);

        return $ok && is_numeric($value) && (float) $value > 0 ? (int) round((float) $value) : null;
    }

    /** Makes an MP3 of the recording at $to. Returns whether it worked. */
    public static function toMp3(string $from, string $to): bool
    {
        $ffmpeg = self::binary('ffmpeg');
        if ($ffmpeg === null) {
            return false;
        }

        [$ok] = self::run([$ffmpeg, '-nostdin', '-y', '-i', $from, '-vn', '-map_metadata', '-1', '-codec:a', 'libmp3lame', '-b:a', '96k', '-ar', '44100', $to], 3600);

        return $ok && is_file($to) && filesize($to) > 0;
    }

    /** @return array{0: bool, 1: string} whether it exited cleanly, and what it printed */
    private static function run(array $command, int $seconds): array
    {
        $log = tempnam(sys_get_temp_dir(), 'audlog');
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
        if (! is_resource($process)) {
            @unlink($log);

            return [false, ''];
        }

        $deadline = microtime(true) + $seconds;
        $code = null;
        while (true) {
            $status = proc_get_status($process);
            if (! $status['running']) {
                $code = $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                break;
            }
            usleep(100000);
        }
        proc_close($process);

        $out = (string) @file_get_contents($log);
        @unlink($log);

        return [$code === 0, $out];
    }
}
