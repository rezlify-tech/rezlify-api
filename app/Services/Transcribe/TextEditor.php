<?php

namespace App\Services\Transcribe;

use Illuminate\Support\Facades\Http;

/** Tidies a spoken sermon with Groq's free writing models. Behind one class, so another service can replace it later. */
class TextEditor
{
    /** Tests set this so a "wait and try again" does not really wait. */
    public static ?\Closure $sleeper = null;

    public static function enabled(): bool
    {
        return SpeechToText::enabled();
    }

    /** One piece of the sermon, tidied. Doubtful words come back wrapped in [[double brackets]]. */
    public function tidy(string $text, bool $full, bool $scripture = false, bool $quotes = false): string
    {
        $system = "You tidy the spoken words of a talk (a sermon, speech, lecture or interview) so they can be printed in a book.\n"
            ."Keep the speaker's own words, voice, order and meaning. Write as the speaker would, in the first person where they speak so. Never add ideas, never summarise, never explain, never answer questions in the text.\n"
            ."Remove spoken fillers (okay, huh, eh, you know), repeated words, stutters and false starts. Join broken sentences. Fix punctuation, capital letters and spelling.\n"
            .($full
                ? "Also remove the speaker's calls to the audience, such as \"Are you following me?\", \"Did you get it?\", \"Look at me\", and \"Praise God\" when used as filler. Keep real questions that make a point.\n"
                : "Keep the speaker's questions and calls to the audience.\n")
            ."Do not change Bible references, names or numbers.\n"
            ."If a word or short phrase looks like a speech-recognition mistake and you cannot fix it with confidence, keep it and wrap it in double square brackets, like [[this]].\n"
            .($scripture ? $this->scriptureRules() : '')
            .($quotes ? $this->quoteRules() : '')
            .'Put a blank line between paragraphs, every 3 to 6 sentences or when the thought changes. Output only the tidied text.';

        return trim($this->chat($system, $text, 2800));
    }

    /** Asks for the lines worth quoting. They are copied word for word, and our system checks that before it keeps one. */
    private function quoteRules(): string
    {
        return "After the paragraph that holds it, you may mark up to two sentences from THIS piece that a reader would want to quote: short, memorable, able to stand alone. Write each one exactly as it stands in your tidied text, between <<< and >>>, on its own line, for example <<<Grace is not earned, it is given.>>>. Never invent or change a quote. If nothing is worth quoting, mark nothing.\n";
    }

    /**
     * Extra rules when the book is also to be shaped around the Scripture the preacher opens. The Bible words themselves are
     * never written by the model: it only says which passage, and our server puts in the King James text.
     */
    private function scriptureRules(): string
    {
        return "The speaker may ask people to open a Bible passage, then read or quote it. Wherever that happens, replace the reading itself with one marker on its own line, such as {{Genesis 1:1}} or {{John 3:16-17}} (book, chapter, verse). The Bible text is added later by our system, so NEVER write out any Bible verse yourself. Use the reference the speaker gives. If the speaker quotes a well-known verse without naming it and you are completely sure which one it is, use its marker too. If you are not sure of the reference, add no marker and keep the speaker's words. Use a marker only when the speaker reads or quotes the passage, not for a passing mention.\n"
            ."Around the passage, you may tighten and rephrase the speaker's comments so they read clearly in the light of what that passage says: remove rambling, repetition and side talk, and say each point once, plainly, in the speaker's voice. Keep every point, example, story, name and application the speaker makes, and what they mean by it. Do not add teaching of your own and do not explain the passage beyond what the speaker said.\n";
    }

    /**
     * Where the chapters start. $paragraphs are the tidied paragraphs in order.
     *
     * @param  list<string>  $paragraphs
     * @return array{title: string, blurb: string, chapters: list<array{start: int, title: string}>}
     */
    public function outline(array $paragraphs): array
    {
        $lines = [];
        foreach ($paragraphs as $i => $p) {
            $words = preg_split('/\s+/u', trim($p)) ?: [];
            $lines[] = ($i + 1).'. '.implode(' ', array_slice($words, 0, 22));
        }

        $system = "You help turn a talk or sermon into a book. You get the sermon as numbered paragraphs (only the opening words of each).\n"
            ."Choose where the chapters start, so each chapter is one part of the sermon (a passage, a point, a story). Use between 3 and 12 chapters, fewer for a short sermon. Give each chapter a short title in the speaker's own words where you can.\n"
            ."Also write a short title for the whole book, and a back-cover blurb of 2 or 3 sentences that is true to the sermon.\n"
            .'Answer with JSON only, in exactly this shape: {"title":"...","blurb":"...","chapters":[{"start":1,"title":"..."}]} where start is the paragraph number the chapter begins at, and the first chapter starts at 1.';

        $answer = $this->chat($system, implode("\n", $lines), 1800);
        if (! preg_match('/\{.*\}/s', $answer, $m)) {
            return ['title' => '', 'blurb' => '', 'chapters' => []];
        }
        $data = json_decode($m[0], true);
        if (! is_array($data)) {
            return ['title' => '', 'blurb' => '', 'chapters' => []];
        }

        $chapters = [];
        foreach ((array) ($data['chapters'] ?? []) as $c) {
            if (is_array($c) && isset($c['start']) && is_numeric($c['start'])) {
                $chapters[] = ['start' => (int) $c['start'], 'title' => trim((string) ($c['title'] ?? ''))];
            }
        }

        return ['title' => trim((string) ($data['title'] ?? '')), 'blurb' => trim((string) ($data['blurb'] ?? '')), 'chapters' => $chapters];
    }

    /**
     * Where the chapters of a finished book start. $lines maps a paragraph number to its opening words. Only start
     * numbers and titles come back: the author's words are cut at those places by our system, never rewritten.
     *
     * @param  array<int, string>  $lines
     * @return list<array{start: int, title: string}>
     */
    public function chapterStarts(array $lines): array
    {
        $text = [];
        foreach ($lines as $n => $line) {
            $text[] = $n.'. '.$line;
        }

        $system = "You help an author whose book is already written. You get its paragraphs as numbered lines (only the opening words of each; on a long book some paragraphs are left out).\n"
            ."Choose where the chapters start. Where a line is clearly a chapter heading (for example \"Chapter 3\", \"1. Grace\" or a short title line), start a chapter at it. Otherwise choose natural breaks where the subject changes. Use between 2 and 40 chapters, fewer for a short text. Never split in the middle of a thought.\n"
            ."Give each chapter a short title; use the author's own heading words when there is a heading.\n"
            .'Answer with JSON only, in exactly this shape: {"chapters":[{"start":1,"title":"..."}]} where start is the paragraph number the chapter begins at, using only numbers you were given.';

        $answer = $this->chat($system, implode("\n", $text), 1800);
        if (! preg_match('/\{.*\}/s', $answer, $m)) {
            return [];
        }
        $data = json_decode($m[0], true);
        $chapters = [];
        foreach ((array) (is_array($data) ? ($data['chapters'] ?? []) : []) as $c) {
            if (is_array($c) && isset($c['start']) && is_numeric($c['start'])) {
                $chapters[] = ['start' => (int) $c['start'], 'title' => trim((string) ($c['title'] ?? ''))];
            }
        }

        return $chapters;
    }

    private function chat(string $system, string $user, int $maxTokens): string
    {
        $cfg = (array) config('transcribe.groq');
        $model = (string) $cfg['chat_model'];
        $body = [
            'model' => $model,
            'temperature' => 0.2,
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

            // The free tier limits how much text it handles per minute: wait as told, a few times, then give up kindly.
            if ($res->status() === 429) {
                if ($try >= 6) {
                    throw new TranscribeFailed('The free writing service is busy right now. Please try again in about an hour.');
                }
                $wait = (int) ceil((float) $res->header('retry-after'));
                $this->wait($wait > 0 ? min($wait, 90) : 20);

                continue;
            }
            if ($res->failed()) {
                report(new \RuntimeException('Tidy failed with status '.$res->status().': '.mb_substr($res->body(), 0, 300)));
                throw new TranscribeFailed($res->status() === 401 ? 'The writing service is not set up correctly. Please tell support.' : 'The text could not be tidied. Please try again.');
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
