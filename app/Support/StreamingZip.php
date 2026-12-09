<?php

namespace App\Support;

use RuntimeException;

/**
 * Writes a zip file piece by piece, so a download can start at once and never holds the pictures in memory.
 *
 * Each file is sent compressed (quickly: pictures hardly shrink), with its size and checksum written after it, which is
 * the standard way to stream a zip and opens everywhere, including Windows, macOS and phones. It does not do Zip64, so a
 * file or the whole bundle must stay under 4 GB, which a project of 20 pictures of up to 25 MB always does.
 */
final class StreamingZip
{
    private const CHUNK = 65536;

    /** @var array<int, array{name: string, crc: int, compressed: int, size: int, offset: int}> */
    private array $entries = [];

    private int $offset = 0;

    private int $time;

    private int $date;

    /** @param callable(string): void $write Receives each piece of the zip, in order. */
    public function __construct(private $write)
    {
        $now = getdate();
        $this->time = ($now['hours'] << 11) | ($now['minutes'] << 5) | intdiv($now['seconds'], 2);
        $this->date = ((max(1980, $now['year']) - 1980) << 9) | ($now['mon'] << 5) | $now['mday'];
    }

    /** Adds one file, read from an open stream. The name is kept as given (use plain letters, digits, spaces and . _ - ). */
    public function addStream(string $name, $stream): void
    {
        $offset = $this->offset;

        // Local header. Flags: bit 3 (size and checksum come after the data) and bit 11 (the name is UTF-8). Method 8 is deflate.
        $this->send(pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0808, 8, $this->time, $this->date, 0, 0, 0, strlen($name), 0).$name);

        $hash = hash_init('crc32b');
        $deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => 1]);
        $size = 0;
        $compressed = 0;

        while (! feof($stream)) {
            $chunk = fread($stream, self::CHUNK);
            if ($chunk === false || $chunk === '') {
                break;
            }
            hash_update($hash, $chunk);
            $size += strlen($chunk);
            $compressed += $this->send(deflate_add($deflate, $chunk, ZLIB_NO_FLUSH));
        }
        $compressed += $this->send(deflate_add($deflate, '', ZLIB_FINISH));

        if ($size > 0xFFFFFFFF || $compressed > 0xFFFFFFFF) {
            throw new RuntimeException('A file is too large for a zip without Zip64.');
        }

        $crc = hexdec(hash_final($hash));
        $this->send(pack('VVVV', 0x08074b50, $crc, $compressed, $size));
        $this->entries[] = ['name' => $name, 'crc' => $crc, 'compressed' => $compressed, 'size' => $size, 'offset' => $offset];
    }

    /** Writes the list of files at the end. Call once, after the last file. */
    public function finish(): void
    {
        $start = $this->offset;

        foreach ($this->entries as $e) {
            $this->send(pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0808, 8, $this->time, $this->date, $e['crc'], $e['compressed'], $e['size'], strlen($e['name']), 0, 0, 0, 0, 0, $e['offset']).$e['name']);
        }

        if ($this->offset > 0xFFFFFFFF) {
            throw new RuntimeException('The bundle is too large for a zip without Zip64.');
        }

        $count = count($this->entries);
        $this->send(pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, $this->offset - $start, $start, 0));
    }

    /** Passes a piece on and counts it. Returns its length. */
    private function send(string $bytes): int
    {
        $length = strlen($bytes);
        if ($length > 0) {
            ($this->write)($bytes);
            $this->offset += $length;
        }

        return $length;
    }
}
