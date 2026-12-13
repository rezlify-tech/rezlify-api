<?php

namespace App\Support;

/**
 * Writes the Typst source for a sermon book's PDF. Pure text in, text out (nothing here touches the database or the
 * disk), so it can be tested alone. The six designs match the ones the web preview draws: a 6 by 9 inch page, the same
 * margins, the same chapter openings. Fonts: Libertinus Serif for serif; Inter (or Liberation Sans) for sans.
 */
class BookTypst
{
    /** Preview units (420 wide) to points on a 432 pt page. */
    private const K = 432 / 420;

    private const BODY = [9.6, 10.5, 11.8];

    /** top, right, bottom, left of the text on the page, in preview units. */
    private const PAD = [
        'classic' => [54, 46, 64, 46],
        'modern' => [54, 48, 64, 48],
        'study' => [50, 34, 64, 46],
        'devotional' => [58, 52, 66, 52],
        'bold' => [44, 46, 64, 46],
        'booklet' => [48, 32, 58, 32],
        'novel' => [56, 48, 66, 48],
        'memoir' => [60, 52, 66, 52],
        'business' => [54, 48, 64, 48],
        'poetry' => [78, 60, 78, 60],
        'workbook' => [54, 48, 64, 48],
        'quoteopen' => [56, 50, 66, 50],
    ];

    private const FONT = ['classic' => 'serif', 'modern' => 'sans', 'study' => 'sans', 'devotional' => 'serif', 'bold' => 'sans', 'booklet' => 'serif', 'novel' => 'serif', 'memoir' => 'serif', 'business' => 'sans', 'poetry' => 'serif', 'workbook' => 'sans', 'quoteopen' => 'serif'];

    private const GAP = ['classic' => 0.55, 'modern' => 0.7, 'study' => 0.7, 'devotional' => 0.8, 'bold' => 0.7, 'booklet' => 0.4, 'novel' => 0.08, 'memoir' => 0.8, 'business' => 0.75, 'poetry' => 1.1, 'workbook' => 0.7, 'quoteopen' => 0.7];

    /** Text written as a Typst string, so nothing in it can be read as markup or code. */
    public static function str(?string $text): string
    {
        $t = str_replace(["\r\n", "\r"], "\n", (string) $text);
        $t = str_replace(['\\', '"', "\n", "\t"], ['\\\\', '\\"', '\\n', '\\t'], $t);

        return '"'.preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', $t).'"';
    }

    private static function pt(float $v): string
    {
        return rtrim(rtrim(number_format($v * self::K, 2, '.', ''), '0'), '.').'pt';
    }

    /** @return list<string> the paragraphs of a chapter body */
    public static function paragraphs(string $body, bool $keepLines = false): array
    {
        $out = [];
        foreach (preg_split('/\n\s*\n/', str_replace(["\r\n", "\r"], "\n", $body)) ?: [] as $p) {
            $p = trim($keepLines ? preg_replace('/[ \t]*\n[ \t]*/', "\n", $p) : preg_replace('/\s*\n\s*/', ' ', $p));
            if ($p !== '') {
                $out[] = $p;
            }
        }

        return $out;
    }

    /**
     * @param  string|null  $cover  file name of the front cover picture, next to the source
     * @param  string|null  $back  file name of the back cover picture
     * @param  array{title:string,subtitle:?string,author:?string,design:string,settings:array,chapters:list<array>}  $book
     */
    public static function source(array $book, ?string $cover, ?string $back): string
    {
        $design = array_key_exists($book['design'], self::PAD) ? $book['design'] : 'classic';
        $s = $book['settings'] ?? [];
        $accent = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($s['accent'] ?? '')) ? $s['accent'] : '#2f6f8f';
        $family = in_array($s['font'] ?? 'auto', ['serif', 'sans'], true) ? $s['font'] : self::FONT[$design];
        $size = (self::BODY[(int) ($s['size'] ?? 1)] ?? self::BODY[1]) * self::K;
        $pad = self::PAD[$design];
        $gap = self::GAP[$design];
        $paper = $design === 'devotional' ? '#faf8f3' : ($design === 'memoir' ? '#fbf9f4' : '#ffffff');
        $font = $family === 'sans' ? '("Inter", "Liberation Sans", "Fira Sans", "DejaVu Sans")' : '("Libertinus Serif", "New Computer Modern")';
        $justify = in_array($design, ['classic', 'booklet', 'novel'], true) ? 'true' : 'false';
        $fi = in_array($design, ['booklet', 'novel'], true) ? '1.2em' : '0pt';
        $sz = number_format($size, 2, '.', '').'pt';
        $notes = $design === 'study';

        $textW = 420 - $pad[1] - $pad[3];
        $rightPad = $notes ? $pad[1] + $textW * 0.36 : $pad[1];
        $m = sprintf('(top: %s, bottom: %s, left: %s, right: %s)', self::pt($pad[0]), self::pt($pad[2]), self::pt($pad[3]), self::pt($rightPad));

        $title = self::str($book['title']);
        $author = self::str($book['author'] ?? '');
        $subtitle = self::str($book['subtitle'] ?? '');

        $o = [];
        $o[] = "#set document(title: {$title}, author: {$author})";
        $o[] = "#let accent = rgb(\"{$accent}\")";
        $o[] = "#let paper = rgb(\"{$paper}\")";
        $o[] = "#let ink = rgb(\"#222222\")";
        $o[] = "#let grey = rgb(\"#7a7f87\")";
        $o[] = "#let bodysize = {$sz}";
        $o[] = "#let booktitle = {$title}";
        $o[] = "#let inbody = state(\"inbody\", false)";
        $o[] = "#set text(font: {$font}, size: bodysize, lang: \"en\", hyphenate: true, fill: ink)";
        $o[] = "#set par(justify: {$justify}, leading: 0.55em, spacing: ".number_format($size * 1.55 * $gap, 2, '.', '')."pt, first-line-indent: {$fi})";
        $o[] = '#set heading(numbering: none, outlined: true)';
        $o[] = '#let chn = counter("chn")';
        $o[] = '#let chnum(pad: false) = context { let n = chn.get().first(); if pad and n < 10 { "0" + str(n) } else { str(n) } }';
    
        $o[] = '#set page(width: 432pt, height: 648pt, margin: 0pt)';

        // The cover.
        if ($cover) {
            $o[] = '#page(margin: 0pt, fill: none, header: none, footer: none)[#image('.self::str($cover).', width: 100%, height: 100%)]';
        }

        // Everything after the cover shares the paper colour and margins.
        $o[] = "#set page(width: 432pt, height: 648pt, margin: {$m}, fill: paper, header: none, footer: none)";

        // Title page.
        $left = in_array($design, ['modern', 'study', 'bold', 'business', 'workbook', 'memoir'], true);
        $al = $left ? 'left' : 'center';
        $o[] = "#page(margin: (top: 150pt, x: 56pt))[";
        $o[] = "  #set align({$al})";
        $o[] = "  #text(size: 30pt, weight: ".($left ? '"semibold"' : '"regular"').", style: ".($design === 'devotional' ? '"italic"' : '"normal"').")[#booktitle]";
        $o[] = "  #v(14pt)";
        $o[] = "  #line(length: 40pt, stroke: ".($left ? '3pt' : '0.75pt')." + accent)";
        $o[] = '  #v(10pt)';
        $o[] = $book['subtitle'] ? "  #text(size: 13pt, fill: rgb(\"#555555\"))[#{$subtitle}]" : '';
        $o[] = $book['author'] ? "  #place(bottom + {$al}, dy: 140pt, text(size: 11pt, tracking: 0.16em, fill: rgb(\"#444444\"))[#upper({$author})])" : '';
        $o[] = ']';

        // Contents.
        $chapters = array_values(array_filter($book['chapters'] ?? [], fn ($c) => self::paragraphs((string) ($c['body'] ?? '')) !== []));
        if ($chapters !== []) {
            $o[] = '#page()[';
            $o[] = "  #align({$al})[#text(size: bodysize * 1.9)[".($design === 'devotional' ? '#emph[Contents]' : 'Contents').']]';
            $o[] = '  #v(4pt)';
            $o[] = "  #align({$al})[#line(length: 30pt, stroke: ".($design === 'modern' ? '3pt' : '0.75pt').' + accent)]';
            $o[] = '  #v(18pt)';
            $o[] = '  #set outline.entry(fill: repeat[#text(fill: grey)[.]])';
            $o[] = '  #outline(title: none)';
            $o[] = ']';
        }

        // Page furniture for the chapter pages.
        $header = match ($design) {
            'classic', 'novel' => 'align(center, text(size: 8.5pt, style: "italic", fill: grey)[#booktitle])',
            'modern' => 'text(size: 8.5pt, fill: grey)[#booktitle]',
            'booklet' => 'align(center, text(size: 8pt, tracking: 0.12em, fill: grey)[#upper(booktitle)])',
            default => 'none',
        };
        $footerAlign = in_array($design, ['modern', 'study', 'bold'], true) ? 'right' : 'center';
        $folioFill = $design === 'bold' ? 'accent' : 'grey';
        $folio = $design === 'devotional' ? '[— #counter(page).display() —]' : '[#counter(page).display()]';
        $bar = $design === 'bold' ? 'place(top + left, rect(width: 432pt, height: 7pt, fill: accent, stroke: none))' : 'none';
        $notesBg = $notes
            ? 'place(top + right, dx: -'.self::pt($pad[1]).', dy: '.self::pt($pad[0]).', block(width: '.self::pt($textW * 0.36 - 14).', {
        text(size: 8pt, tracking: 0.16em, fill: accent)[NOTES]
        v(6pt)
        for i in range(30) { line(length: 100%, stroke: 0.5pt + rgb("#dcdfe4")); v(17.4pt) }
      }))'
            : 'none';

        $o[] = '#set page(';
        $o[] = "  numbering: \"1\",";
        $o[] = '  header: context {';
        $o[] = '    let opening = query(heading.where(level: 1)).any(h => h.location().page() == here().page())';
        $o[] = "    if not opening { {$header} }";
        $o[] = '  },';
        $o[] = '  footer: context {';
        $o[] = '    if inbody.get() {';
        $o[] = "      align({$footerAlign}, text(size: 8.5pt, fill: {$folioFill}){$folio})";
        $o[] = '    }';
        $o[] = '  },';
        $o[] = "  background: context {";
        $o[] = '    if inbody.get() {';
        $o[] = '      let opening = query(heading.where(level: 1)).any(h => h.location().page() == here().page())';
        $o[] = "      if not opening { {$bar} }";
        $o[] = "      {$notesBg}";
        $o[] = '    }';
        $o[] = '  },';
        $o[] = ')';
        if ($design === 'booklet') {
            $o[] = '#set page(columns: 2)';
            $o[] = '#set columns(gutter: 20pt)';
        }

        $o[] = '#counter(page).update(1)';
        $o[] = '#inbody.update(true)';

        // The chapter opening, per design.
        $o[] = self::headingRule($design, $pad);

        foreach ($chapters as $i => $c) {
            $t = trim((string) ($c['title'] ?? '')) !== '' ? $c['title'] : 'Chapter '.($i + 1);
            $o[] = '#chn.update('.($i + 1).')';
            $o[] = '#heading(level: 1)['.'#'.self::str($t).']';
            foreach (self::paragraphs((string) preg_replace('/^(#{1,3}[ \t]+[^\n]*)\n(?=[^\n])/m', "$1\n\n", str_replace(["\r\n", "\r"], "\n", (string) $c['body'])), $design === 'poetry') as $k => $p) {
                $o[] = '';
                if ($design !== 'poetry' && preg_match('/^#{1,3}\s+(.+)$/u', $p, $sub)) {
                    // A subheading the writer put in: set as a bold heading, never with the marks.
                    $o[] = '#block(above: 1.3em, below: 0.5em, breakable: false)[#text(weight: "bold", size: 1.08em)[#'.self::str(trim($sub[1])).']]';
                    continue;
                }
                if (preg_match('/^_{3,}$/', $p)) {
                    // Lines to write on (a paragraph of underscores).
                    $o[] = '#block(above: 0.6em, below: 1.2em)[#for i in range(5) { line(length: 100%, stroke: 0.5pt + rgb("#cfd4d1")); v(1.9em) }]';
                    continue;
                }
                if ($design === 'poetry') {
                    $o[] = '#align(center)[' . implode(" \\\n", array_map(fn ($l) => '#' . self::str($l), explode("\n", $p))) . ']';
                    continue;
                }
                if ($design === 'quoteopen' && str_starts_with($p, '> ')) {
                    $o[] = '#block(above: 1.2em, below: 1.5em)[#text(size: 1.45em, style: "italic")[#text(size: 2.4em, fill: accent)[\u{201C}] #' . self::str(mb_substr($p, 2)) . ']]';
                    continue;
                }
                if (str_starts_with($p, '> ')) {
                    // A line the author marked to be quoted: set apart, with a bar in the accent colour.
                    $o[] = '#block(above: 1.1em, below: 1.1em, inset: (left: 14pt, y: 2pt), stroke: (left: 2pt + accent))[#text(style: "italic")[' . '#' . self::str(mb_substr($p, 2)) . ']]';
                    continue;
                }
                if ($k === 0 && in_array($design, ['classic', 'novel'], true) && mb_strlen($p) > 1) {
                    // A raised first letter in the accent colour (the preview draws the same).
                    $o[] = '#text(size: 1.7em, fill: accent)['.'#'.self::str(mb_substr($p, 0, 1)).']#'.self::str(mb_substr($p, 1));
                } else {
                    $o[] = '#'.self::str($p);
                }
            }
            $o[] = '';
        }

        // Back cover.
        if ($back) {
            $o[] = '#inbody.update(false)';
            $o[] = '#set page(columns: 1)';
            $o[] = '#page(margin: 0pt, fill: none, header: none, footer: none, background: none)[#image('.self::str($back).', width: 100%, height: 100%)]';
        }

        return implode("\n", array_filter($o, fn ($l) => $l !== null))."\n";
    }

    /** How a chapter opens, per design. Each starts a new page. */
    private static function headingRule(string $design, array $pad): string
    {
        $head = match ($design) {
            'classic' => <<<'T'
        align(center)[
          #text(size: bodysize * 0.75, tracking: 0.22em, fill: accent)[CHAPTER #chnum()]
          #v(bodysize * 0.7)
          #text(size: bodysize * 2, fill: rgb("#1c1c1c"))[#it.body]
          #v(bodysize * 0.8)
          #line(length: 28pt, stroke: 0.6pt + accent)
        ]
        v(bodysize * 1.6)
T,
            'modern' => <<<'T'
        text(size: bodysize * 0.8, fill: grey)[#chnum(pad: true)]
        v(bodysize * 0.3)
        text(size: bodysize * 2.1, weight: "semibold", fill: rgb("#1c1c1c"))[#it.body]
        v(bodysize * 0.7)
        line(length: 34pt, stroke: 3pt + accent)
        v(bodysize * 1.5)
T,
            'study' => <<<'T'
        text(size: bodysize * 0.75, tracking: 0.16em, fill: accent)[SESSION #chnum()]
        v(bodysize * 0.3)
        text(size: bodysize * 1.7, weight: "semibold", fill: rgb("#1c1c1c"))[#it.body]
        v(bodysize * 0.6)
        line(length: 100%, stroke: 0.5pt + rgb("#d6d9de"))
        v(bodysize * 1.3)
T,
            'devotional' => <<<'T'
        align(center)[
          #text(size: bodysize * 0.9, fill: accent)[Day #chnum()]
          #v(bodysize * 0.3)
          #text(size: bodysize * 1.8, style: "italic", fill: rgb("#2a2a2a"))[#it.body]
          #v(bodysize * 0.5)
          #text(fill: accent, tracking: 0.4em)[· · ·]
        ]
        v(bodysize * 1.5)
T,
            'bold' => '',
            'novel' => <<<'T'
        align(center)[
          #text(size: bodysize * 0.75, tracking: 0.22em, fill: accent)[CHAPTER #chnum()]
          #v(bodysize * 0.7)
          #text(size: bodysize * 2, fill: rgb("#1c1c1c"))[#it.body]
          #v(bodysize * 0.8)
          #line(length: 28pt, stroke: 0.6pt + accent)
        ]
        v(bodysize * 1.6)
T,
            'memoir' => <<<'T'
        text(size: bodysize * 4.6, fill: rgb("#e4dccb"))[#chnum()]
        v(bodysize * 0.2)
        text(size: bodysize * 1.9, style: "italic", fill: rgb("#1c1c1c"))[#it.body]
        v(bodysize * 1.5)
T,
            'business' => <<<'T'
        text(size: bodysize * 0.75, tracking: 0.16em, weight: "semibold", fill: accent)[CHAPTER #chnum()]
        v(bodysize * 0.3)
        text(size: bodysize * 2, weight: "bold", fill: rgb("#1c1c1c"))[#it.body]
        v(bodysize * 0.7)
        line(length: 34pt, stroke: 3pt + accent)
        v(bodysize * 1.5)
T,
            'poetry' => <<<'T'
        align(center)[
          #text(size: bodysize * 1.6, style: "italic", fill: rgb("#1c1c1c"))[#it.body]
          #v(bodysize * 0.6)
          #line(length: 18pt, stroke: 0.6pt + rgb("#999999"))
        ]
        v(bodysize * 1.8)
T,
            'workbook' => <<<'T'
        text(size: bodysize * 0.75, tracking: 0.16em, weight: "semibold", fill: accent)[EXERCISE #chnum()]
        v(bodysize * 0.3)
        text(size: bodysize * 1.8, weight: "bold", fill: rgb("#1c1c1c"))[#it.body]
        v(bodysize * 0.6)
        line(length: 100%, stroke: 0.5pt + rgb("#d6d9de"))
        v(bodysize * 1.3)
T,
            'quoteopen' => <<<'T'
        text(size: bodysize * 0.75, tracking: 0.2em, fill: accent)[CHAPTER #chnum()]
        v(bodysize * 0.3)
        text(size: bodysize * 2, fill: rgb("#1c1c1c"))[#it.body]
        v(bodysize * 0.6)
        line(length: 30pt, stroke: 1.5pt + accent)
        v(bodysize * 1.5)
T,
            'booklet' => <<<'T'
        align(center)[
          #text(size: bodysize * 1.5, fill: rgb("#1c1c1c"))[#it.body]
          #v(bodysize * 0.4)
          #line(length: 100%, stroke: 0.5pt + rgb("#cfcfcf"))
        ]
        v(bodysize * 0.9)
T,
        };

        if ($design === 'bold') {
            $band = 'move(dx: -'.self::pt($pad[3]).', dy: -'.self::pt($pad[0]).', block(width: 432pt, fill: accent, inset: (left: '.self::pt($pad[3]).', right: '.self::pt($pad[1]).', top: '.self::pt($pad[0] + 9).', bottom: 14pt), {
          text(size: bodysize * 0.75, tracking: 0.2em, fill: white)[PART #chnum()]
          v(bodysize * 0.3)
          text(size: bodysize * 1.9, weight: "semibold", fill: white)[#it.body]
        }))
        v(bodysize * 1.5 - '.self::pt($pad[0]).' + '.self::pt($pad[0]).')';

            return "#show heading.where(level: 1): it => {\n  pagebreak(weak: true)\n  {$band}\n}";
        }

        if ($design === 'booklet') {
            return "#show heading.where(level: 1): it => {\n  pagebreak(weak: true)\n  place(top, float: true, scope: \"parent\", clearance: 10pt, {\n{$head}\n  })\n}";
        }

        return "#show heading.where(level: 1): it => {\n  pagebreak(weak: true)\n  {\n{$head}\n  }\n}";
    }
}
