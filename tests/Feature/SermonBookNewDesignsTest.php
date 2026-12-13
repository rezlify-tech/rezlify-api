<?php

use App\Models\SermonBook;

it('knows the six new page designs', function () {
    foreach (['novel', 'memoir', 'business', 'poetry', 'workbook', 'quoteopen'] as $d) {
        expect(SermonBook::DESIGNS)->toContain($d);
    }
});

it('builds typst source for every design', function () {
    foreach (SermonBook::DESIGNS as $d) {
        $src = \App\Support\BookTypst::source([
            'title' => 'T', 'subtitle' => '', 'author' => 'A', 'design' => $d,
            'settings' => ['accent' => '#2f6f8f', 'font' => 'auto', 'size' => 1],
            'chapters' => [['id' => 'a', 'title' => 'One', 'body' => "Line one\nline two\n\n> A quote\n\n___"]],
        ], null, null);
        expect($src)->toContain('One');
    }
});
