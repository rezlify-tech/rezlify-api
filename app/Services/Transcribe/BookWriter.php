<?php

namespace App\Services\Transcribe;

use Illuminate\Support\Facades\Http;

/**
 * Turns a spoken teaching into a written book with Gemini (the key already in .env for photo search) or, when there is no Gemini key, Groq's free writing models, in three small steps so each one fits
 * the free tier: notes on each part, a chapter plan the author can change, then one chapter at a time.
 * The Bible words are never written by the model: it only says which passage, and our server puts in the King James text.
 */
class BookWriter
{
    use WritesFromIdea;
    use WritesVideoScripts;

    /** Tests set this so a "wait and try again" does not really wait. */
    public static ?\Closure $sleeper = null;

    /** Set when Gemini gave up because it was busy or out of free requests, so Groq may take over for that request. */
    private bool $geminiBusy = false;

    private bool $forceGroq = false;

    /** How much of the source each chapter keeps, by the author's choice. */
    public const LENGTHS = ['shorter' => 0.4, 'fuller' => 0.65];

    public static function enabled(): bool
    {
        return in_array(self::provider(), ['gemini', 'mistral'], true) ? true : TextEditor::enabled();
    }

    /** Gemini when its key is set (unless BOOK_WRITER=groq); otherwise Groq. */
    public static function provider(): string
    {
        $want = (string) config('bookwriter.provider', 'auto');

        if ($want === 'mistral' && filled(config('bookwriter.mistral_key'))) {
            return 'mistral';
        }

        return $want !== 'groq' && $want !== 'mistral' && filled(config('rezlify.ai.gemini_key')) ? 'gemini' : 'groq';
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

    /**
     * One chapter, written from the parts of the sermon it draws on.
     * On the free Groq plan one request may only be so big, so a chapter built from a lot of the talk is written in sections
     * (each from its own slice of the transcript) and joined.
     */
    public function chapter(string $title, array $points, string $source, int $targetWords, bool $scripture): string
    {
        $slices = $this->slices($source);
        if (count($slices) < 2) {
            return $this->chapterPiece($title, $points, $source, $targetWords, $scripture);
        }

        $total = max(1, strlen($source));
        $texts = [];
        foreach ($slices as $i => $slice) {
            $position = $i === 0 ? 'first' : ($i === count($slices) - 1 ? 'last' : 'middle');
            $share = (int) max(120, round($targetWords * strlen($slice) / $total));
            $text = $this->chapterPiece($title, $points, $slice, $share, $scripture, $position);
            if ($text !== '') {
                $texts[] = $text;
            }
        }

        return trim(implode("\n\n", $texts));
    }

    /** Splits a long transcript into slices that each fit one Groq request, at paragraph or sentence ends. */
    private function slices(string $source): array
    {
        if (self::provider() !== 'groq') {
            return [$source];
        }
        $cap = max(3000, (int) round(((int) config('bookwriter.groq_request_tokens', 7400) - 4400) * 2.6));
        $length = strlen($source);
        if ($length <= $cap) {
            return [$source];
        }

        $count = (int) ceil($length / $cap);
        $limit = (int) ceil($length / $count) + 400;

        $units = [];
        foreach (preg_split('/\n{2,}/', $source) ?: [] as $block) {
            $block = trim($block);
            if ($block === '') {
                continue;
            }
            if (strlen($block) <= $limit) {
                $units[] = $block;

                continue;
            }
            foreach (preg_split('/(?<=[.!?])\s+/', $block) ?: [] as $sentence) {
                while (strlen($sentence) > $limit) {
                    $cut = mb_strcut($sentence, 0, $limit);
                    $units[] = $cut;
                    $sentence = substr($sentence, strlen($cut));
                }
                if (trim($sentence) !== '') {
                    $units[] = trim($sentence);
                }
            }
        }

        $slices = [];
        $current = '';
        foreach ($units as $unit) {
            if ($current !== '' && strlen($current) + strlen($unit) + 2 > $limit) {
                $slices[] = $current;
                $current = '';
            }
            $current .= ($current === '' ? '' : "\n\n").$unit;
        }
        if ($current !== '') {
            $slices[] = $current;
        }

        return $slices === [] ? [$source] : $slices;
    }

    /** Whether a request of this size (what we send plus the longest reply) fits the free Groq plan's limit. Other writers have no such limit. */
    private function fitsGroq(int $inputChars, int $outputTokens): bool
    {
        if (self::provider() !== 'groq') {
            return true;
        }

        return (int) ceil($inputChars / 2.6) + $outputTokens <= (int) config('bookwriter.groq_request_tokens', 7400);
    }

    /** The rules that make the chapter read as a written book, and tell a section where it sits in the chapter. */
    private function writtenRules(string $position): string
    {
        $rules = "Written, not spoken: the transcript is speech, but the chapter is a printed book. Do not copy the speaker's sentences or his rhythm. Retell the teaching in polished written prose, with complete, well-formed sentences and clear links between paragraphs. Leave out songs, chants, call-and-response, greetings, announcements, jokes aimed at the audience, filler words and every repeated line. Where the preacher says one idea several times, write it once, well, in its best place. The chapter must read as if an author wrote it at a desk, never like a speech or a transcript.\n";

        if ($position === 'first') {
            $rules .= "This is the first part of the chapter and more parts follow. Open with a short introduction, write only what the transcript below gives, and do not write a closing paragraph. Cover only the points that appear in this transcript.\n";
        } elseif ($position === 'middle') {
            $rules .= "This continues a chapter that earlier parts have begun. Do not write an introduction or a closing paragraph and do not repeat anything an earlier part would have said: carry straight on from the transcript below. Cover only the points that appear in this transcript.\n";
        } elseif ($position === 'last') {
            $rules .= "This is the last part of the chapter. Do not write an introduction: carry straight on from the transcript below and finish with a short closing paragraph. Cover only the points that appear in this transcript.\n";
        }

        return $rules;
    }

    /** One request's worth of a chapter. */
    private function chapterPiece(string $title, array $points, string $source, int $targetWords, bool $scripture, string $position = 'only'): string
    {
        $system = "You are the author of a printed Christian teaching book. You are writing one chapter of it from the transcript of a sermon.\n"
            ."Voice: the preacher's own, speaking to the reader as \"you\", in warm, clear, authoritative teaching prose. Never write \"the preacher said\".\n"
            ."Length: this chapter must be about ".$targetWords." words. That is long, so write it in full. Open with an introduction of two or three paragraphs. Under each subheading (written as ### Heading) write several full paragraphs of three to five sentences, never a single sentence or a list of short points. Do not write bullet lists. Finish with a short closing paragraph. Never write a summary of the chapter, and never begin a paragraph with \"In summary\".\n"
            ."Faithfulness: keep every point, teaching, example and story the preacher gives, and develop each one fully in your own sentences, using the preacher's own meaning. Never add teaching, examples, stories or facts the preacher did not give. Do not state facts about Bible people that the preacher did not say (for example who was whose brother or son); if you are not sure, stay with the preacher's words. Never give reasons, motives, conflicts or causes that the preacher did not give (for example, do not say why people separated, argued or were blessed unless he said so).\n"
            ."Clean-up: remove the preacher's calls to the audience (\"Are you following me?\", \"Did you get it?\", \"Look at me\"), repeated statements, side conversations and interruptions. Fix broken sentences.\n"
            ."Speech recognition makes mistakes. A name or word that appears once and does not fit (for example a person's name where the preacher is clearly saying \"a man\") is a mistake: never turn it into a character. Write what the preacher most likely meant, or if you cannot tell, keep the word and wrap it in double square brackets, like [[this]].\n"
            ."Stories: rewrite the preacher's personal stories and illustrations as short narratives in their own paragraphs, keeping the facts and the lesson, without chatty detail. Leave one out only if it has nothing to do with this chapter.\n"
            ."Do not write the chapter title.\n"
            .$this->writtenRules($position)
            .$this->scriptureRules($scripture)
            ."Output only the chapter text.";

        $pointList = $points === [] ? '' : "Points this chapter makes:\n- ".implode("\n- ", $points)."\n\n";

        return trim($this->chat($system, 'Chapter title: '.$title."\n\n".$pointList."Transcript to draw on:\n".$source, min(5000, (int) ($targetWords * 2.2) + 900)));
    }

    /** A chapter that came back too short, written again in full from the same transcript. */
    public function expand(string $title, string $draft, string $source, int $targetWords): string
    {
        // Too big for one free-plan request: keep the chapter as it is rather than fail the whole book.
        if (! $this->fitsGroq(strlen($draft) + strlen($source) + 3000, (int) ($targetWords * 1.5) + 300)) {
            return '';
        }

        $system = "You are the author of a printed Christian teaching book. The draft of one chapter below is too short and reads like a summary.\n"
            ."Rewrite it in full at about ".$targetWords." words. Keep everything in the draft, including its subheadings (### Heading), its {{Bible markers}} and any [[doubtful words]]. Add the preacher's points, illustrations, stories and explanations from the transcript that the draft left out, and develop each point in several full paragraphs of three to five sentences, in the preacher's voice, speaking to the reader as \"you\". Never give reasons, motives, conflicts or causes that the preacher did not give (for example, do not say why people separated, argued or were blessed unless he said so).\n"
            ."Add nothing that is not in the transcript: no new teaching, examples or facts. Do not write lists or a summary. Do not write the chapter title. Output only the chapter text.";

        return trim($this->chat($system, 'Chapter title: '.$title."\n\nDraft to expand:\n".$draft."\n\nTranscript:\n".$source, min(5000, (int) ($targetWords * 2.2) + 900)));
    }

    /** A chapter that talks about "the preacher", written again as the teacher speaking to the reader. */
    public function ownVoice(string $text, int $targetWords): string
    {
        // The reply is as long as the chapter: if both will not fit one free-plan request, keep the chapter as it is.
        if (! $this->fitsGroq(strlen($text) + 1500, (int) ceil(strlen($text) / 3))) {
            return '';
        }

        $system = "Below is one chapter of a printed Christian teaching book. It wrongly speaks about \"the preacher\", \"the speaker\" or \"the pastor\" as if someone else were teaching.\n"
            ."Rewrite it so that nobody is called that. The author is the one teaching: write the same content directly to the reader as the teacher, with \"you\" for the reader and \"I\" or \"my\" where the text tells of the preacher's own experience.\n"
            ."Keep all the content, its length, its subheadings (### Heading), its {{Bible markers}} and any [[doubtful words]]. Change nothing else and do not shorten it. Do not add anything. Output only the chapter text.";

        return trim($this->chat($system, $text, min(5000, (int) ($targetWords * 2.2) + 900)));
    }

    private function scriptureRules(bool $addMore): string
    {
        $base = "Wherever the preacher reads or quotes a Bible passage, put one marker on its own line, such as {{Genesis 13:6}} or {{John 3:16-17}} (book, chapter, verse). The Bible text is added later by our system, so NEVER write out any Bible verse yourself. Use the reference the preacher gives; if the preacher quotes a well-known verse without naming it and you are completely sure which one it is, use its marker. If you are not sure, add no marker. ";

        return $addMore
            ? $base."You may also add at most three supporting passages in this chapter that clearly teach the same point the preacher is making. Each must be short, at most four verses, and sit in the text right after the paragraph it supports, introduced by one sentence that says why it is there. That one sentence may only say what the verse itself says. Do not build any teaching, claim or explanation on an added passage that the preacher did not give, and never treat a garbled or doubtful phrase of the preacher's as a pointer to a verse. Never gather supporting passages together in a section of their own. Add one only when you are certain the reference is real and says what you claim.\n"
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
        if (self::provider() === 'mistral') {
            return $this->chatMistral($system, $user, $maxTokens);
        }
        if (self::provider() === 'gemini' && ! $this->forceGroq) {
            $this->geminiBusy = false;
            try {
                return $this->chatGemini($system, $user, $maxTokens);
            } catch (TranscribeFailed $e) {
                // Gemini was too busy or out of free requests: let Groq write this one request.
                if (! $this->geminiBusy || blank(config('transcribe.groq.key'))) {
                    throw $e;
                }
                $this->forceGroq = true;
                try {
                    return $this->chat($system, $user, $maxTokens);
                } finally {
                    $this->forceGroq = false;
                }
            }
        }

        $cfg = (array) config('transcribe.groq');
        $model = (string) $cfg['chat_model'];
        // The free plan counts what we send plus the longest reply we allow, against a limit for each minute.
        $room = (int) config('bookwriter.groq_request_tokens', 7400) - (int) ceil((strlen($system) + strlen($user)) / 2.6);
        $maxTokens = max(700, min($maxTokens, $room));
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
                if ($try >= 10) {
                    report(new \RuntimeException('Groq stayed busy for the book writer: '.mb_substr($res->body(), 0, 300)));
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

    private function chatGemini(string $system, string $user, int $maxTokens): string
    {
        $model = (string) config('bookwriter.gemini_model', 'gemini-3-flash-preview');
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
            // Thinking tokens count against the limit, so leave room for them.
            'generationConfig' => ['temperature' => 0.3, 'maxOutputTokens' => $maxTokens + 4000, 'thinkingConfig' => ['thinkingLevel' => 'low']],
        ];
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent';
        $retries = 0;

        while (true) {
            try {
                $res = Http::withHeaders(['x-goog-api-key' => (string) config('rezlify.ai.gemini_key')])->timeout(180)->acceptJson()->post($url, $body);
            } catch (\Throwable $e) {
                report($e);
                throw new TranscribeFailed('We could not reach the writing service. Please try again in a moment.');
            }

            // The free plan's daily allowance is used up: waiting will not help, so say so at once.
            if ($res->status() === 429 && stripos($res->body(), 'perday') !== false) {
                report(new \RuntimeException('Gemini daily limit reached for the book writer: '.mb_substr($res->body(), 0, 300)));
                $this->geminiBusy = true;
                throw new TranscribeFailed('The writing service has reached its daily limit. Please try again tomorrow.');
            }

            // Busy or over the limit: wait the time Google suggests, then try again.
            if (in_array($res->status(), [429, 500, 503], true)) {
                if (++$retries > 8) {
                    report(new \RuntimeException('Gemini stayed busy for the book writer: status '.$res->status().' '.mb_substr($res->body(), 0, 300)));
                    $this->geminiBusy = true;
                    throw new TranscribeFailed('The writing service is busy right now. Please try again in a little while.');
                }
                $delay = 20;
                foreach ((array) $res->json('error.details', []) as $detail) {
                    if (isset($detail['retryDelay']) && (float) $detail['retryDelay'] > 0) {
                        $delay = (int) ceil((float) $detail['retryDelay']);
                    }
                }
                $this->wait(min($delay, 90));

                continue;
            }

            // Some models do not take the thinking setting: try once more without it.
            if ($res->status() === 400 && isset($body['generationConfig']['thinkingConfig'])) {
                unset($body['generationConfig']['thinkingConfig']);

                continue;
            }

            if ($res->failed()) {
                report(new \RuntimeException('Book writing (Gemini) failed with status '.$res->status().': '.mb_substr($res->body(), 0, 300)));
                throw new TranscribeFailed(in_array($res->status(), [401, 403], true) ? 'The writing service is not set up correctly. Please tell support.' : 'The book could not be written. Please try again.');
            }

            $text = '';
            foreach ((array) $res->json('candidates.0.content.parts', []) as $part) {
                if (isset($part['text']) && empty($part['thought'])) {
                    $text .= $part['text'];
                }
            }

            return $text;
        }
    }

    /** Mistral's chat API (the same shape as Groq's). Its free plan allows far more than a book needs. */
    private function chatMistral(string $system, string $user, int $maxTokens): string
    {
        $body = [
            'model' => (string) config('bookwriter.mistral_model', 'mistral-small-latest'),
            'temperature' => 0.3,
            'max_tokens' => $maxTokens,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
        ];

        for ($try = 0;; $try++) {
            try {
                $res = Http::withToken((string) config('bookwriter.mistral_key'))->timeout(180)->acceptJson()->post('https://api.mistral.ai/v1/chat/completions', $body);
            } catch (\Throwable $e) {
                report($e);
                throw new TranscribeFailed('We could not reach the writing service. Please try again in a moment.');
            }

            if (in_array($res->status(), [429, 500, 502, 503, 504], true)) {
                if ($try >= 8) {
                    report(new \RuntimeException('Mistral stayed busy for the book writer: status '.$res->status().' '.mb_substr($res->body(), 0, 300)));
                    throw new TranscribeFailed('The writing service is busy right now. Please try again in a little while.');
                }
                $wait = (int) ceil((float) $res->header('retry-after'));
                $this->wait($wait > 0 ? min($wait, 60) : 10);

                continue;
            }
            if ($res->failed()) {
                report(new \RuntimeException('Book writing (Mistral) failed with status '.$res->status().': '.mb_substr($res->body(), 0, 300)));
                throw new TranscribeFailed(in_array($res->status(), [401, 403], true) ? 'The writing service is not set up correctly. Please tell support.' : 'The book could not be written. Please try again.');
            }

            $content = $res->json('choices.0.message.content');
            if (is_array($content)) {
                $content = implode('', array_map(fn ($c) => is_array($c) ? (string) ($c['text'] ?? '') : (string) $c, $content));
            }

            return (string) $content;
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

    /**
     * One chapter, written from the author's notes or reworked. $in holds what the screen sends (titles, notes, the text,
     * the end of the chapter before). Bible verses never come from the AI: it only names the passage and our system adds it.
     *
     * @param  array<string, mixed>  $in
     */
    public function chapterHelp(string $mode, array $in): string
    {
        $target = (int) ($in['target'] ?? 700);
        $words = \App\Support\ChapterPrompt::words((string) ($in['body'] ?? ''));
        $max = $mode === 'write' ? min(4000, (int) ceil($target * 1.6) + 300) : min(8000, (int) ceil($words * 1.6) + 400);

        $answer = $this->chat(\App\Support\ChapterPrompt::system($mode, $target), \App\Support\ChapterPrompt::user($mode, $in), $max);

        return trim((string) preg_replace('/^```[a-z]*\s*|\s*```$/i', '', trim($answer)));
    }
}
