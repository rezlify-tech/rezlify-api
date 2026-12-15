<?php

namespace App\Support;

use App\Models\SermonBook;
use App\Services\Transcribe\BookWriter;
use App\Services\Transcribe\TranscribeFailed;
use Illuminate\Support\Str;

/** Helpers for a book that starts from the author's idea: reading what was asked for, and writing one chapter. */
class IdeaBook
{
    /** What the author asked for, or null when the book did not start from an idea. */
    public static function brief(SermonBook $book): ?array
    {
        $raw = $book->getAttributes()['ai_brief'] ?? null;
        $brief = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($brief) ? $brief : null;
    }

    /** Words wanted in each chapter. */
    public static function target(array $brief, string $length): int
    {
        $base = IdeaKinds::LENGTHS[$brief['length'] ?? 'standard']['words'] ?? 1000;
        if ((IdeaKinds::get((string) ($brief['kind'] ?? 'other'))['style']) === 'children') {
            $base *= 0.5;
        }
        if ($length === 'shorter') {
            $base *= 0.7;
        }

        return (int) max(150, min(1400, round($base / 10) * 10));
    }

    /**
     * Writes chapter $i of the plan and returns it as the book keeps it.
     *
     * @param  list<array<string, mixed>>  $plan
     * @param  list<array<string, mixed>>  $done  the chapters already written
     * @return array{id: string, title: string, body: string}
     */
    public static function chapter(BookWriter $writer, array $brief, array $plan, int $i, array $done, string $length): array
    {
        $target = self::target($brief, $length);
        $before = $i > 0 && isset($done[$i - 1]) ? self::tail((string) ($done[$i - 1]['body'] ?? ''), 180) : '';

        $text = $writer->ideaChapter($brief, $plan, $i, $before, $target);
        $words = SpokenCleanup::wordCount($text);

        // A reply that came back as a summary: ask once for the full chapter, and keep it only if it is longer.
        if ($words < $target * 0.6) {
            $longer = $writer->ideaChapter($brief, $plan, $i, $before, $target, $text);
            if (SpokenCleanup::wordCount($longer) > $words) {
                $text = $longer;
                $words = SpokenCleanup::wordCount($text);
            }
        }
        if ($text === '' || $words < $target * 0.25) {
            throw new TranscribeFailed('A chapter came back almost empty. Please try again.');
        }

        $text = self::plain($text);

        // Devotionals name their Bible passages; the words come from our King James text, never from the model.
        if ((IdeaKinds::get((string) ($brief['kind'] ?? 'other'))['style']) === 'devotional') {
            $text = BookText::clean($text);
            $text = trim((string) Bible::expand($text)['text']);
        }

        $title = trim((string) ($plan[$i]['title'] ?? ''));

        return [
            'id' => Str::lower(Str::random(8)),
            'title' => $title !== '' ? Str::limit($title, 90, '') : 'Chapter '.($i + 1),
            'body' => $text,
        ];
    }

    /** The editor shows markdown marks as they are, so the model's bold, italics and top-level headings are removed. */
    public static function plain(string $text): string
    {
        $text = preg_replace('/\*\*(.+?)\*\*/s', '$1', $text) ?? $text;
        $text = preg_replace('/(?<![\*\w])\*(?!\s)([^\*\n]+?)\*(?![\*\w])/', '$1', $text) ?? $text;
        $text = preg_replace('/^#{1,2}\s+/m', '### ', $text) ?? $text;
        $text = preg_replace('/^[ \t]*[-•][ \t]+(.+)$/m', "$1\n", $text) ?? $text;

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }

    /** The last words of a chapter, so the next one carries on from it. */
    private static function tail(string $body, int $words): string
    {
        $plain = trim(preg_replace('/\{\{[^}]*\}\}|^>\s*/m', '', $body) ?? $body);
        $parts = preg_split('/\s+/u', $plain) ?: [];

        return count($parts) <= $words ? $plain : implode(' ', array_slice($parts, -$words));
    }
}
