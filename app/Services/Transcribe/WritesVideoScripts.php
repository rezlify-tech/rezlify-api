<?php

namespace App\Services\Transcribe;

use App\Support\VideoKinds;

/** The part of the book writer that writes a short video's script: a few scenes, each with its words and what to show behind them. */
trait WritesVideoScripts
{
    /**
     * @param  array{kind: string, prompt: string, length: int}  $brief
     * @return array{refuse?: string, title: string, reference: string, scenes: list<array{text: string, search: string}>, end: string}
     */
    public function videoScript(array $brief): array
    {
        $kind = VideoKinds::ALL[$brief['kind']] ?? VideoKinds::ALL['tip'];
        $scenes = VideoKinds::LENGTHS[$brief['length']] ?? 6;

        $system = "You write the script of a short vertical video for social media (Reels, TikTok, WhatsApp Status).\n"
            .'Kind of video: '.$kind['label'].".\n"
            .'Write exactly '.$scenes." scenes. Each scene is one short caption that appears on screen for a few seconds: at most 14 words, in plain, clear English, no hashtags, no emoji, no quotation marks around it.\n"
            .'Every scene also has "search": two to four English words describing a concrete thing a camera can film or photograph behind the words, never an abstract idea.'."\n"
            .'Prefer real people doing something (for example "african woman baking bread", "man repairing car engine", "students studying together", "family praying at home"). When a person appears, begin the search with "african" unless the idea is clearly about another place or people. Show people at work, at home, at church or in the community, not posed stock-photo business meetings. Use objects or places only when no person fits.'."\n"
            .'Also give a short "title" (at most six words) and "end": a closing line of at most eight words, such as a call to action that uses only details from the idea.'."\n"
            .'Rules for this kind of video: '.$kind['rule']."\n"
            ."If the idea asks for sexual content, violence against people, hatred of a group, scams, or anything illegal or harmful, do not write it. Answer only {\"refuse\":\"one short, polite sentence saying why\"}.\n"
            .'Answer with JSON only, in exactly this shape: {"title":"...","reference":"","scenes":[{"text":"...","search":"..."}],"end":"..."} where "reference" is only used for Scripture videos and is otherwise an empty string.';

        $answer = $this->chat($system, "The idea:\n".trim($brief['prompt']), 1800);
        $data = preg_match('/\{.*\}/s', $answer, $m) ? json_decode($m[0], true) : null;
        if (! is_array($data)) {
            throw new TranscribeFailed('We could not write the video. Please try again.');
        }
        if (! empty($data['refuse'])) {
            return ['refuse' => mb_substr(trim((string) $data['refuse']), 0, 200), 'title' => '', 'reference' => '', 'scenes' => [], 'end' => ''];
        }

        $clean = fn ($s) => trim((string) preg_replace('/[*_#`]+/', '', (string) $s));
        $out = [];
        foreach ((array) ($data['scenes'] ?? []) as $s) {
            if (! is_array($s) || $clean($s['text'] ?? '') === '') {
                continue;
            }
            $out[] = ['text' => $clean($s['text']), 'search' => mb_substr($clean($s['search'] ?? ''), 0, 60)];
        }
        if (count($out) < 2) {
            throw new TranscribeFailed('We could not write the video. Please try again.');
        }

        return [
            'title' => mb_substr($clean($data['title'] ?? ''), 0, 80),
            'reference' => mb_substr($clean($data['reference'] ?? ''), 0, 60),
            'scenes' => array_slice($out, 0, $scenes + 1),
            'end' => mb_substr($clean($data['end'] ?? ''), 0, 90),
        ];
    }
}
