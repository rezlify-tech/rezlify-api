<?php

namespace App\Services\Transcribe;

use App\Support\IdeaKinds;

/**
 * The part of the book writer that works from an idea instead of a sermon: it plans the chapters, then writes them one at a time.
 * Used inside BookWriter, so it shares its providers (Gemini, Groq, Mistral) and its waiting and retrying.
 */
trait WritesFromIdea
{
    /**
     * The chapter plan for a book that starts from the author's idea.
     *
     * @param  array<string, mixed>  $brief
     * @return array{refuse?: string, title: string, subtitle: string, blurb: string, cast: string, chapters: list<array{title: string, points: list<string>}>}
     */
    public function ideaOutline(array $brief): array
    {
        $kind = IdeaKinds::get((string) ($brief['kind'] ?? 'other'));
        $wanted = IdeaKinds::LENGTHS[$brief['length'] ?? 'standard']['chapters'] ?? 8;

        $system = "You plan a book for a book-publishing tool. The author gives an idea and you plan its chapters.\n"
            .'Kind of book: '.$kind['label'].'. '.$kind['focus']."\n"
            .'Readers: '.($this->ideaAudience($brief)).'. Tone: '.($brief['tone'] ?? 'warm').".\n"
            .'Plan '.$wanted.' chapters (never fewer than '.max(3, $wanted - 1).' or more than '.min(14, $wanted + 1).'). Each chapter has one clear job, and the order is the one that tells or teaches the idea best. '.$this->ideaPlanRule($kind['style'])."\n"
            .($kind['care'] !== '' ? 'Rules for this subject: '.$kind['care']."\n" : '')
            ."Give each chapter a clear title and three to six points it will cover.\n"
            .'Also write a title for the book'.(trim((string) ($brief['title'] ?? '')) !== '' ? " (use the author's own title: ".trim((string) $brief['title']).')' : '').", a short subtitle, and a back-cover blurb of two or three sentences that is true to the plan.\n"
            .($kind['style'] === 'story' || $kind['style'] === 'children'
                ? "Also write \"cast\": the main characters (name, age and one line about each), the place and time, and how the story ends, in under 150 words. The chapters must keep to it.\n"
                : "Set \"cast\" to an empty string.\n")
            ."If the idea asks for sexual content, for instructions to make weapons or drugs, to hack, steal or defraud, for hatred of a group of people, or for anything else illegal or harmful, do not plan it. Answer only {\"refuse\":\"one short, polite sentence saying why\"}.\n"
            ."Ordinary subjects are fine: health, money, faith, relationships, business, politics, history, grief and hard times in a story. Refuse only when the idea clearly asks for one of the harmful things above. If you are unsure, plan the book.\n"
            .'Answer with JSON only, in exactly this shape: {"title":"...","subtitle":"...","blurb":"...","cast":"...","chapters":[{"title":"...","points":["..."]}]}';

        $answer = $this->chat($system, "The author's idea:\n".trim((string) ($brief['idea'] ?? '')), 3200);
        $data = preg_match('/\{.*\}/s', $answer, $m) ? json_decode($m[0], true) : null;
        if (! is_array($data)) {
            throw new TranscribeFailed('We could not plan the book. Please try again.');
        }
        if (! empty($data['refuse'])) {
            // A refusal is often a false alarm, so the idea is looked at once more before the author is told no.
            $again = $this->chat($system."\nYour first answer refused this idea. Read it again as an ordinary author's idea. Refuse only if it clearly asks for the harmful things listed above; otherwise plan the book.", "The author's idea:\n".trim((string) ($brief['idea'] ?? '')), 3200);
            $second = preg_match('/\{.*\}/s', $again, $m2) ? json_decode($m2[0], true) : null;
            if (is_array($second) && empty($second['refuse'])) {
                $data = $second;
            }
        }
        if (! empty($data['refuse'])) {
            return ['refuse' => $this->ideaRefusal((string) $data['refuse']), 'title' => '', 'subtitle' => '', 'blurb' => '', 'cast' => '', 'chapters' => []];
        }

        $chapters = [];
        foreach ((array) ($data['chapters'] ?? []) as $c) {
            if (! is_array($c) || trim((string) ($c['title'] ?? '')) === '') {
                continue;
            }
            $points = array_values(array_filter(array_map(fn ($p) => trim((string) $p), (array) ($c['points'] ?? [])), fn ($p) => $p !== ''));
            $chapters[] = ['title' => trim((string) $c['title']), 'points' => array_slice($points, 0, 8)];
        }
        if (count($chapters) < 2) {
            throw new TranscribeFailed('We could not plan the book. Please try again.');
        }

        return [
            'title' => trim((string) ($data['title'] ?? '')),
            'subtitle' => trim((string) ($data['subtitle'] ?? '')),
            'blurb' => trim((string) ($data['blurb'] ?? '')),
            'cast' => trim((string) ($data['cast'] ?? '')),
            'chapters' => array_slice($chapters, 0, 14),
        ];
    }

    /**
     * One chapter. $plan is the whole chapter plan, $index the chapter being written, $before the end of the chapter written before it.
     * With $draft it writes a too-short chapter again in full.
     *
     * @param  array<string, mixed>  $brief
     * @param  list<array{title: string, points?: list<string>}>  $plan
     */
    public function ideaChapter(array $brief, array $plan, int $index, string $before, int $target, ?string $draft = null): string
    {
        $kind = IdeaKinds::get((string) ($brief['kind'] ?? 'other'));
        $style = $kind['style'];
        $last = $index === count($plan) - 1;
        $chapter = $plan[$index];

        $titles = [];
        foreach ($plan as $n => $c) {
            $titles[] = ($n + 1).'. '.($c['title'] ?? '').($n === $index ? '   <- write this one' : '');
        }

        $system = 'You are the author of a printed book. You are writing one chapter of it.'."\n"
            .'Kind of book: '.$kind['label'].'. '.$kind['focus']."\n"
            .'Readers: '.$this->ideaAudience($brief).'. Tone: '.($brief['tone'] ?? 'warm').". Write in clear English.\n"
            .$this->ideaStyleRule($style, $last)."\n"
            .'Length: this chapter must be about '.$target." words. Write it in full: never a summary, an outline or a list of short points.\n"
            .($kind['care'] !== '' ? 'Rules for this subject: '.$kind['care']."\n" : '')
            ."Accuracy: never invent facts, names, studies, laws, prices or quotations to sound convincing. If you are not sure of something, leave it out or say plainly that the reader should check it.\n"
            ."Formatting: plain paragraphs only. Do not write the chapter title. Use a subheading only when the chapter is long, written as ### Heading on its own line. No bullet lists, no numbered lists, no tables and no asterisks or other markdown. Where a safety warning or an important note must stand out, write it as its own paragraph beginning with \"> \" (at most two in the chapter).\n"
            .($style === 'devotional' ? $this->scriptureRules(false) : '')
            .'Do not repeat what the other chapters cover. Output only the chapter text.';

        $user = "The author's idea:\n".trim((string) ($brief['idea'] ?? ''))."\n\n"
            .(trim((string) ($brief['cast'] ?? '')) !== '' ? "Characters, setting and ending (keep to these):\n".$brief['cast']."\n\n" : '')
            ."All the chapters:\n".implode("\n", $titles)."\n\n"
            .'Chapter '.($index + 1).': '.($chapter['title'] ?? '')."\n"
            .(($chapter['points'] ?? []) === [] ? '' : "Points this chapter covers:\n- ".implode("\n- ", $chapter['points'])."\n\n")
            .(trim($before) !== '' ? "The end of the chapter before this one (carry on smoothly from it, without repeating it):\n".trim($before)."\n\n" : '')
            .($draft !== null ? "This draft of the chapter is too short. Write it again in full at about ".$target." words, keeping everything good in it:\n".$draft."\n" : '');

        return trim($this->chat($system, $user, min(5000, (int) ($target * 2.2) + 900)));
    }

    /** The reason the author sees. A bare "I can't help with that" tells them nothing, so it becomes something they can act on. */
    private function ideaRefusal(string $reason): string
    {
        $reason = trim($reason);
        $stock = $reason === '' || (mb_strlen($reason) < 90 && preg_match("/^(i.?m|i am) sorry|can.?t help|cannot help|unable to (help|assist)|can.?t assist|cannot assist/iu", $reason) === 1);

        return $stock
            ? 'The AI could not plan that idea. If it is an ordinary subject, try describing it in other words, and say who the book is for and what readers will learn.'
            : mb_substr($reason, 0, 200);
    }

    private function ideaAudience(array $brief): string
    {
        $a = trim((string) ($brief['audience'] ?? ''));

        return $a !== '' ? $a : 'general readers';
    }

    private function ideaPlanRule(string $style): string
    {
        return match ($style) {
            'story' => 'Plan it as a story: a beginning that shows the people and their world, a problem that grows, a turning point, and an ending that settles it.',
            'children' => 'Plan it as a short story for children: a simple problem, a few small adventures and a happy, gentle ending with a clear lesson.',
            'memoir' => "Plan it in the order of the author's life, or by the main periods or lessons of it, using only what the author told you.",
            'devotional' => 'Each chapter is one reading or teaching with a Bible passage to build on, a reflection and a way to live it out.',
            'guide' => 'Plan it as a practical guide: start with the basics and what the reader needs, then take the reader through the steps in order, and end with common mistakes and what to do next.',
            default => 'Plan it so each chapter builds on the one before: start with the basic ideas, then go deeper, with examples, and end with how to use what was learned.',
        };
    }

    private function ideaStyleRule(string $style, bool $last): string
    {
        $end = $last ? ' This is the last chapter: bring the book to a satisfying close.' : '';

        return match ($style) {
            'story' => 'Write a story chapter in scenes, with action, dialogue and what the characters see, hear and feel. Show, do not explain. Keep the characters, names and facts exactly as in the notes and earlier chapters. End the chapter so the reader wants to go on.'.$end,
            'children' => "Write for children: short sentences, simple words, gentle humour and a lot of things happening. Keep it warm and safe, with nothing frightening or unkind. Keep characters and names the same in every chapter.".$end,
            'memoir' => 'Write in the first person, as the author. Tell it as a story with feeling and honest detail, but only from the facts the author gave.'.$end,
            'devotional' => 'Write in the first person plural or to "you", warm and encouraging. Begin with a short opening thought, build on one Bible passage, give a reflection and a way to apply it, and end with a short prayer of one or two sentences.'.$end,
            'guide' => 'Write a practical chapter that the reader can follow. Explain why before how. Put steps in order, each in its own short paragraph beginning "Step 1:", "Step 2:" and so on, with a plain sentence about what to watch for. Finish with what to do next.'.$end,
            default => 'Write a clear teaching chapter. Open with why the subject matters, explain the ideas in the order that is easiest to understand, with everyday examples, and finish with one short paragraph on the key idea to remember.'.$end,
        };
    }
}
