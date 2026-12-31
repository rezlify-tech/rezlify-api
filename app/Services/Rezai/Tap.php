<?php

namespace App\Services\Rezai;

/**
 * Lets us watch a download as cURL writes it: put on the file cURL writes into, it hands each piece to a function
 * and passes it on untouched.
 */
class Tap extends \php_user_filter
{
    public static function on($stream, \Closure $watch): void
    {
        if (! in_array('rezai.tap', stream_get_filters(), true)) {
            stream_filter_register('rezai.tap', self::class);
        }
        stream_filter_append($stream, 'rezai.tap', STREAM_FILTER_WRITE, $watch);
    }

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $consumed += $bucket->datalen;
            try {
                ($this->params)($bucket->data);
            } catch (\Throwable $e) {
                // Watching must never break the download.
                report($e);
            }
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}
