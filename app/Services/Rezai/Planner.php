<?php

namespace App\Services\Rezai;

/** "Plan first": says what will be built, in words the owner can approve or change, before anything is written. */
class Planner
{
    /**
     * @param  string  $asked  everything they have asked for so far
     * @param  string|null  $previous  the plan they are asking to change
     * @param  list<string>  $pages  the pages of the website now, when it already exists
     * @param  list<array{role: string, path: string}>  $pictures
     */
    public static function write(string $asked, ?string $previous, array $pages, array $pictures): string
    {
        $prompt = $pages === [] ? "A new website.\n\n" : 'A change to an existing website. Its pages: '.implode(', ', $pages).".\n\n";
        if ($previous !== null) {
            $prompt .= "The plan you gave before:\n{$previous}\n\nThe last \"Also:\" line below is what they want different. Give the whole plan again with it.\n\n";
        }
        $prompt .= "What the person asks for:\n\n".$asked;

        $images = [];
        $photos = 0;
        foreach ($pictures as $picture) {
            if ($words = Documents::forModel($picture)) {
                $images[] = $words;

                continue;
            }
            if ($picture['role'] !== 'look') {
                $photos++;

                continue;
            }
            $images[] = [
                'label' => 'A screenshot of a design they like. Plan to follow its arrangement, decorations, type and colours closely, with none of its words, logos or photos.',
                'mime' => str_ends_with($picture['path'], '.png') ? 'image/png' : 'image/jpeg',
                'data' => base64_encode((string) file_get_contents($picture['path'])),
            ];
        }
        if ($photos) {
            $prompt .= "\n\nThey added {$photos} of their own photos, which go on the website.";
        }

        $answer = Llm::write((string) config('rezai.model'), (string) file_get_contents(resource_path('rezai/plan.md')), $prompt, null, config('rezai.thinking_changes'), $images);
        $text = trim(str_replace(["\r\n", '**', '`', '#'], ["\n", '', '', ''], $answer['text']));

        if (preg_match('/^=== REFUSE: (.+?) ===/s', $text, $no)) {
            throw new RezaiProblem(trim($no[1]));
        }
        if ($text === '') {
            throw new RezaiProblem('No plan came back. Please try again.');
        }

        return mb_strimwidth($text, 0, 1500, '…');
    }
}
