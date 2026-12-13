<?php

namespace App\Services\Transcribe;

use Illuminate\Support\Facades\Http;

/**
 * Turns a spoken teaching into a written book with Groq's free writing models, in three small steps so each one fits
 * the free tier: notes on each part, a chapter plan the author can change, then one chapter at a time.
 * The Bible words are never written by the model: it only says which passage, and our server puts in the King James text.
 */
class BookWriter
{
    /** Tests set this so a "wait and try again" does not really wait. */
    public static ?\Closure $sleeper = null;

    /** How much of the source each chapter keeps, by the author's choice. */
    public const LENGTHS = ['shorter' => 0.5, 'fuller' => 0.8];

    public static function enabled(): bool
    {
        return TextEditor::enabled();
    }

    /** Faithful notes on one part of the teaching. */
    public function notes(string $part): string
    {
        $system = "You read one part of a spoken sermon and make faithful notes for a book editor.\n"
            ."List, in plain text: the points the preacher makes (one short sentence each); the Bible passages the preacher reads or quotes (reference only); any story, testimony or personal illustration (two or three sentences, with the lesson the preacher draws from it); and any word that looks like a speech-recognition mistake.\n"
            ."Say only what the preacher said. Never add ideas, verses or explanations of your own. Keep it under 200 words.";

        return trim($this->chat($system, $part, 700));
    }

    /**
     * The chapter plan. $notes are the notes for each part, in order.
     *
     * @param  list<string>  $notes
     * @return array{title: string, subtitle: string, blurb: string, chapters: list<array{title: string, points: list<string>, sources: list<int>}>}
     */
    public function outline(array $notes): array
    {
        $parts = [];
        foreach ($notes as $i => $n) {
            $parts[] = 'Part '.($i + 1).":\n".$n;
        }
        $count = count($notes);

        $system = "You help turn a sermon into a book. You get notes on the parts of the sermon, in the order it was preached.\n"
            ."Plan the book's chapters. A chapter teaches one idea. Put chapters in the order that teaches best, which may differ from the order the preacher spoke in. Use between 3 and 12 chapters, fewer for a short sermon. Every part must belong to at least one chapter. Give each chapter a clear title, a list of the points it will make (only points from the notes), and the numbers of the parts it draws on.\n"
            ."Also write a title for the book, a short subtitle and a back-cover blurb of 2 or 3 sentences that is true to the sermon.\n"
            .'Answer with JSON only, in exactly this shape: {"title":"...","subtitle":"...","blurb":"...","chapters":[{"title":"...","points":["..."],"sources":[1,2]}]} where sources are part numbers between 1 and '.$count.'.';

        $answer = $this->chat($system, implode("\n\n", $parts), 2600);
        $data = preg_match('/\{.*\}/s', $answer, $m) ? json_decode($m[0], true) : null;
        if (! is_array($data)) {
            return $this->fallbackOutline($count);
        }

        $chapters = [];
        foreach ((array) ($data['chapters'] ?? []) as $c) {
            if (! is_array($c)) {
                continue;
            }
            $sources = array_values(array_unique(array_filter(array_map('intval', (array) ($c['sources'] ?? [])), fn ($n) => $n >= 1 && $n <= $count)));
            $points = array_values(array_filter(array_map(fn ($p) => trim((string) $p), (array) ($c['points'] ?? [])), fn ($p) => $p !== ''));
            if ($sources === []) {
                continue;
            }
            $chapters[] = ['title' => trim((string) ($c['title'] ?? '')), 'points' => array_slice($points, 0, 12), 'sources' => $sources];
        }
        if ($chapters === []) {
            return $this->fallbackOutline($count);
        }

        // A part nobody claimed goes into the chapter before it, so nothing the preacher said is dropped.
        $used = array_unique(array_merge(...array_column($chapters, 'sources')));
        foreach (range(1, $count) as $n) {
            if (! in_array($n, $used, true)) {
                $into = 0;
                foreach ($chapters as $k => $c) {
                    if (min($c['sources']) < $n) {
                        $into = $k;
                    }
                }
                $chapters[$into]['sources'][] = $n;
            }
        }

        return [
            'title' => trim((string) ($data['title'] ?? '')),
            'subtitle' => trim((string) ($data['subtitle'] ?? '')),
            'blurb' => trim((string) ($data['blurb'] ?? '')),
            'chapters' => $chapters,
        ];
    }

    /** One chapter, written from the parts of the sermon it draws on. */
    public function chapter(string $title, array $points, string $source, int $targetWords, bool $scripture): string
    {
        $system = "You turn the transcript of a spoken teaching into one chapter of a printed Christian book.\n"
            ."Write in the preacher's own voice, speaking to the reader as \"you\", in clear, warm, authoritative teaching prose. Do not write \"the preacher said\".\n"
            ."Keep every point, teaching and meaning the preacher gives. Never add teaching, examples, stories or facts the preacher did not give. Do not invent anything to fill gaps.\n"
            ."Remove the preacher's calls to the audience (\"Are you following me?\", \"Did you get it?\", \"Look at me\"), repeated statements, side conversations, and interruptions. Fix speech-recognition mistakes and broken sentences.\n"
            ."Rewrite the preacher's personal stories and illustrations as short narratives in their own paragraphs, keeping the facts and the lesson, without chatty detail. Leave out a story only when it has nothing to do with this chapter.\n"
            ."Open the chapter with a short introduction, divide it with short subheadings written as ### Heading, and end with a brief conclusion. Put a blank line between paragraphs. Do not write the chapter title.\n"
            ."If a word or short phrase looks like a speech-recognition mistake and you cannot fix it with confidence, keep it and wrap it in double square brackets, like [[this]].\n"
            .$this->scriptureRules($scripture)
            .'Write about '.$targetWords.' words. Output only the chapter text.';

        $pointList = $points === [] ? '' : "Points this chapter makes:\n- ".implode("\n- ", $points)."\n\n";

        return trim($this->chat($system, 'Chapter title: '.$title."\n\n".$pointList."Transcript to draw on:\n".$source, min(3800, (int) ($targetWords * 2.2) + 400)));
    }

    private function scriptureRules(bool $addMore): string
    {
        $base = "Wherever the preacher reads or quotes a Bible passage, put one marker on its own line, such as {{Genesis 13:6}} or {{John 3:16-17}} (book, chapter, verse). The Bible text is added later by our system, so NEVER write out any Bible verse yourself. Use the reference the preacher gives; if the preacher quotes a well-known verse without naming it and you are completely sure which one it is, use its marker. If you are not sure, add no marker. ";

        return $addMore
            ? $base."You may also add at most three supporting passages in this chapter that clearly teach the same point the preacher is making. Put each on its own line as a marker, after one sentence that says why it is there. Add one only when you are certain the reference is real and says what you claim.\n"
            : $base."Do not add any passage the preacher did not read or quote.\n";
    }

    /** No usable plan: one chapter for every two parts, named by number, so the author can still go on. */
    private function fallbackOutline(int $count): array
    {
        $chapters = [];
        for ($n = 1; $n <= $count; $n += 2) {
            $chapters[] = ['title' => 'Chapter '.(intdiv($n - 1, 2) + 1), 'points' => [], 'sources' => array_values(array_filter([$n, $n + 1], fn ($x) => $x <= $count))];
        }

        return ['title' => '', 'subtitle' => '', 'blurb' => '', 'chapters' => $chapters];
    }

    private function chat(string $system, string $user, int $maxTokens): string
    {
        $cfg = (array) config('transcribe.groq');
        $model = (string) $cfg['chat_model'];
        $body = [
            'model' => $model,
            'temperature' => 0.3,
            'max_completion_tokens' => $maxTokens,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
        ];
        if (str_starts_with($model, 'openai/gpt-oss')) {
            $body['reasoning_effort'] = 'low';
        }

        for ($try = 0;; $try++) {
            try {
                $res = Http::withToken((string) $cfg['key'])->timeout(180)->acceptJson()->post(rtrim((string) $cfg['base_url'], '/').'/chat/completions', $body);
            } catch (\Throwable $e) {
                report($e);
                throw new TranscribeFailed('We could not reach the writing service. Please try again in a moment.');
            }

            if ($res->status() === 429) {
                if ($try >= 6) {
                    throw new TranscribeFailed('The free writing service is busy right now. Please try again in about an hour.');
                }
                $wait = (int) ceil((float) $res->header('retry-after'));
                $this->wait($wait > 0 ? min($wait, 90) : 20);

                continue;
            }
            if ($res->failed()) {
                report(new \RuntimeException('Book writing failed with status '.$res->status().': '.mb_substr($res->body(), 0, 300)));
                throw new TranscribeFailed($res->status() === 401 ? 'The writing service is not set up correctly. Please tell support.' : 'The book could not be written. Please try again.');
            }

            return (string) $res->json('choices.0.message.content');
        }
    }

    private function wait(int $seconds): void
    {
        if (self::$sleeper) {
            (self::$sleeper)($seconds);

            return;
        }
        sleep($seconds);
    }
}
