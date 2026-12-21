<?php

namespace App\Support;

/** The instructions the AI gets when it writes or reworks one chapter. Kept apart so they can be tested without the AI. */
class ChapterPrompt
{
    public const MODES = ['write', 'improve', 'shorten', 'clearer', 'scripture'];

    public static function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    public static function system(string $mode, int $targetWords): string
    {
        $job = match ($mode) {
            'write' => 'Write the whole chapter in full, about '.$targetWords." words. Never a summary, an outline or a list of points. Cover what the author's notes ask for. Do not repeat what the other chapters cover, and make it follow on from the end of the chapter before it.\n",
            'improve' => "Improve the writing of the text you are given: fix spelling, grammar and punctuation, smooth awkward sentences and join choppy ones. Keep every idea, example, story, name and number, keep the order, and keep the author's own words wherever they already work. Keep the length within 10% of the original. Do not add ideas.\n",
            'shorten' => "Make the text about 65% of its length. Cut repetition and side points. Keep every main idea, story and example that matters, and the author's own words where you can.\n",
            'clearer' => "Make the text clearer and easier to read: shorter sentences, plain words, and a brief explanation of any hard term. Keep every idea, the order and the author's voice. Keep the length within 15% of the original.\n",
            'scripture' => "Return the text exactly as given, and add between one and three Scripture markers where a Bible passage genuinely supports the point being made. Put each marker on its own line, right after the paragraph it supports. Use only references you are completely sure of. Do not change any other word.\n",
            default => '',
        };

        return "You are helping an author with one chapter of their printed book. Write in clear English, in the author's own voice, person (I, we or you) and tone.\n"
            .$job
            ."Formatting: plain paragraphs, with a blank line between them. A subheading only when the chapter is long, written as ## Heading on its own line. A line that starts with \"> \" is a quote and a line of three underscores (___) is writing lines for the reader: keep any that are in the text exactly as they are. No bullet lists, no numbered lists, no tables, no bold or italic marks.\n"
            ."Bible verses: never write out any Bible verse yourself. To use Scripture, write only a marker such as {{John 3:16}} or {{Psalm 23:1-3}} on its own line (book, chapter, verse). Our system adds the verse text. Never change a quote that starts with \"> \".\n"
            ."Accuracy: never invent facts, names, studies, laws, prices or quotations. If you are not sure of something, leave it out.\n"
            ."If the request asks for sexual content, for instructions to make weapons or drugs, to hack, steal or defraud, for hatred of a group of people, or for anything else illegal or harmful, answer with the single word REFUSE. Ordinary subjects are fine: faith, politics, history, money, health, grief, and hard times in a story.\n"
            .'Output only the chapter text: no title, no introduction, no note about what you did.';
    }

    /**
     * @param  array{book_title?: string|null, outline?: list<string>, position?: int|null, title?: string|null, notes?: string|null, body?: string|null, before?: string|null, after?: string|null}  $in
     */
    public static function user(string $mode, array $in): string
    {
        $out = '';
        if (trim((string) ($in['book_title'] ?? '')) !== '') {
            $out .= 'Book: '.trim((string) $in['book_title'])."\n";
        }
        $outline = array_values((array) ($in['outline'] ?? []));
        if ($outline !== []) {
            $pos = (int) ($in['position'] ?? 0);
            $lines = [];
            foreach ($outline as $i => $t) {
                $lines[] = ($i + 1).'. '.trim((string) $t).($i + 1 === $pos ? '   <- this chapter' : '');
            }
            $out .= "All the chapters:\n".implode("\n", $lines)."\n\n";
        }
        if (trim((string) ($in['before'] ?? '')) !== '') {
            $out .= "The end of the chapter before it (for the flow only, do not repeat it):\n".trim((string) $in['before'])."\n\n";
        }
        if (trim((string) ($in['after'] ?? '')) !== '') {
            $out .= "The start of the chapter after it (for the flow only, do not repeat it):\n".trim((string) $in['after'])."\n\n";
        }
        $out .= 'Chapter title: '.(trim((string) ($in['title'] ?? '')) ?: '(none yet)')."\n";
        if ($mode === 'write') {
            $out .= "\nThe author's notes for this chapter:\n".(trim((string) ($in['notes'] ?? '')) ?: '(none: write it from the title and the rest of the book)');
        } else {
            $out .= "\nThe text:\n".trim((string) ($in['body'] ?? ''));
        }

        return $out;
    }
}
