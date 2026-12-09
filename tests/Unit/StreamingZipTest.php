<?php

use App\Support\StreamingZip;

function zipOf(array $files): ZipArchive
{
    $data = '';
    $zip = new StreamingZip(function (string $piece) use (&$data) {
        $data .= $piece;
    });
    foreach ($files as $name => $content) {
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $content);
        rewind($stream);
        $zip->addStream($name, $stream);
        fclose($stream);
    }
    $zip->finish();

    $path = tempnam(sys_get_temp_dir(), 'szip');
    file_put_contents($path, $data);
    $archive = new ZipArchive();
    expect($archive->open($path, ZipArchive::CHECKCONS))->toBeTrue();

    return $archive;
}

it('writes a zip that any unzipper can read, byte for byte', function () {
    if (! class_exists(ZipArchive::class)) {
        $this->markTestSkipped('The zip extension is not installed.');
    }

    $random = random_bytes(300_000);
    $archive = zipOf(['a.jpg' => $random, 'a (2).jpg' => $random, 'empty file.bin' => '', 'note.txt' => str_repeat('hello ', 5000)]);

    expect($archive->numFiles)->toBe(4)
        ->and($archive->getFromName('a.jpg'))->toBe($random)
        ->and($archive->getFromName('a (2).jpg'))->toBe($random)
        ->and($archive->getFromName('empty file.bin'))->toBe('')
        ->and($archive->getFromName('note.txt'))->toBe(str_repeat('hello ', 5000));
});

it('writes a valid empty zip when there is nothing in it', function () {
    if (! class_exists(ZipArchive::class)) {
        $this->markTestSkipped('The zip extension is not installed.');
    }

    expect(zipOf([])->numFiles)->toBe(0);
});
