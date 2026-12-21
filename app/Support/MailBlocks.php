<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The building blocks of a promotional email. The schema below tells the admin editor which
 * fields each block has (so the editor draws its forms from it), and clean() makes sure only
 * these blocks, with only these fields, ever get saved or sent.
 */
class MailBlocks
{
    public const MAX_BLOCKS = 40;

    /**
     * kind: text | textarea | url | image | bool | select | items
     * Fields of kind "items" list their own sub-fields under "of".
     */
    public static function schema(): array
    {
        return [
            'heading' => ['label' => 'Heading', 'hint' => 'A big headline with an optional small label above it.', 'fields' => [
                ['key' => 'tag', 'label' => 'Small label (optional)', 'kind' => 'text', 'max' => 40],
                ['key' => 'text', 'label' => 'Headline', 'kind' => 'text', 'max' => 140],
            ]],
            'text' => ['label' => 'Text', 'hint' => 'A paragraph. Leave a blank line between paragraphs. Use {first_name} to greet each person by name.', 'fields' => [
                ['key' => 'text', 'label' => 'Text', 'kind' => 'textarea', 'max' => 2000],
                ['key' => 'strong', 'label' => 'Make it darker (for a greeting or sign-off)', 'kind' => 'bool'],
            ]],
            'button' => ['label' => 'Button', 'hint' => 'A round button that opens a page.', 'fields' => [
                ['key' => 'label', 'label' => 'Button text', 'kind' => 'text', 'max' => 40],
                ['key' => 'url', 'label' => 'Opens this page', 'kind' => 'url', 'max' => 300],
            ]],
            'image' => ['label' => 'Image or banner', 'hint' => 'A picture. Use "full width" at the top for a banner, or "inside" between paragraphs. About 1200 by 600 pixels works well.', 'fields' => [
                ['key' => 'url', 'label' => 'Picture', 'kind' => 'image', 'max' => 400],
                ['key' => 'alt', 'label' => 'Describe the picture (for people who cannot see it)', 'kind' => 'text', 'max' => 140],
                ['key' => 'link', 'label' => 'Opens this page when tapped (optional)', 'kind' => 'url', 'max' => 300],
                ['key' => 'caption', 'label' => 'Caption (optional)', 'kind' => 'text', 'max' => 140],
                ['key' => 'style', 'label' => 'Size', 'kind' => 'select', 'options' => ['full' => 'Full width', 'inset' => 'Inside the margins']],
            ]],
            'steps' => ['label' => 'Numbered steps', 'hint' => 'Up to six short steps, numbered for you.', 'fields' => [
                ['key' => 'items', 'label' => 'Steps', 'kind' => 'items', 'max' => 6, 'of' => [
                    ['key' => 'title', 'label' => 'Step', 'kind' => 'text', 'max' => 80],
                    ['key' => 'text', 'label' => 'A few words more', 'kind' => 'text', 'max' => 140],
                ]],
            ]],
            'list' => ['label' => 'List of updates', 'hint' => 'Rows with a title, a line of text and an optional link, good for a newsletter.', 'fields' => [
                ['key' => 'items', 'label' => 'Rows', 'kind' => 'items', 'max' => 8, 'of' => [
                    ['key' => 'title', 'label' => 'Title', 'kind' => 'text', 'max' => 80],
                    ['key' => 'text', 'label' => 'Text', 'kind' => 'text', 'max' => 140],
                    ['key' => 'link_label', 'label' => 'Link text (optional)', 'kind' => 'text', 'max' => 24],
                    ['key' => 'url', 'label' => 'Link page (optional)', 'kind' => 'url', 'max' => 300],
                ]],
            ]],
            'panel' => ['label' => 'Highlight box', 'hint' => 'A box with a small label and one line, such as a deadline.', 'fields' => [
                ['key' => 'label', 'label' => 'Small label', 'kind' => 'text', 'max' => 40],
                ['key' => 'value', 'label' => 'Main line', 'kind' => 'text', 'max' => 80],
            ]],
            'featured' => ['label' => 'Featured story', 'hint' => 'A boxed story with a title, text and a link.', 'fields' => [
                ['key' => 'tag', 'label' => 'Small label', 'kind' => 'text', 'max' => 40],
                ['key' => 'title', 'label' => 'Title', 'kind' => 'text', 'max' => 100],
                ['key' => 'text', 'label' => 'Text', 'kind' => 'textarea', 'max' => 400],
                ['key' => 'link_label', 'label' => 'Link text', 'kind' => 'text', 'max' => 24],
                ['key' => 'url', 'label' => 'Link page', 'kind' => 'url', 'max' => 300],
            ]],
            'book' => ['label' => 'Book preview', 'hint' => 'A small book cover with a list of chapters.', 'fields' => [
                ['key' => 'title', 'label' => 'Cover title', 'kind' => 'text', 'max' => 60],
                ['key' => 'author', 'label' => 'Cover line at the bottom', 'kind' => 'text', 'max' => 40],
                ['key' => 'chapters', 'label' => 'Chapters (one per line)', 'kind' => 'textarea', 'max' => 400],
            ]],
            'site' => ['label' => 'Website preview', 'hint' => 'A small preview of a Rezlify website.', 'fields' => [
                ['key' => 'address', 'label' => 'Website address', 'kind' => 'text', 'max' => 60],
                ['key' => 'name', 'label' => 'Site name', 'kind' => 'text', 'max' => 60],
                ['key' => 'tagline', 'label' => 'Short line under the name', 'kind' => 'text', 'max' => 80],
                ['key' => 'tiles', 'label' => 'Three boxes (one per line, as: Title | note)', 'kind' => 'textarea', 'max' => 300],
            ]],
            'divider' => ['label' => 'Divider line', 'hint' => 'A thin line to separate parts.', 'fields' => []],
            'signature' => ['label' => 'Sign-off', 'hint' => 'Your name and role, to end a personal note.', 'fields' => [
                ['key' => 'name', 'label' => 'Name', 'kind' => 'text', 'max' => 60],
                ['key' => 'role', 'label' => 'Role', 'kind' => 'text', 'max' => 60],
            ]],
        ];
    }

    /** Takes whatever the editor sent and returns only valid blocks with only valid fields. */
    public static function clean(mixed $blocks): array
    {
        $schema = self::schema();
        $out = [];

        foreach (array_slice(is_array($blocks) ? $blocks : [], 0, self::MAX_BLOCKS) as $block) {
            if (! is_array($block) || ! isset($schema[$block['type'] ?? ''])) {
                continue;
            }
            $type = $block['type'];
            $clean = ['type' => $type];

            foreach ($schema[$type]['fields'] as $field) {
                $clean[$field['key']] = self::field($field, $block[$field['key']] ?? null);
            }
            $out[] = $clean;
        }

        return $out;
    }

    private static function field(array $field, mixed $value): mixed
    {
        switch ($field['kind']) {
            case 'bool':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);
            case 'select':
                return array_key_exists((string) $value, $field['options']) ? (string) $value : array_key_first($field['options']);
            case 'url':
            case 'image':
                return self::url($value, $field['max'] ?? 300);
            case 'items':
                $items = [];
                foreach (array_slice(is_array($value) ? $value : [], 0, $field['max']) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $item = [];
                    foreach ($field['of'] as $sub) {
                        $item[$sub['key']] = self::field($sub, $row[$sub['key']] ?? null);
                    }
                    if (implode('', array_map('strval', $item)) !== '') {
                        $items[] = $item;
                    }
                }

                return $items;
            default:
                return self::text($value, $field['max'] ?? 200, $field['kind'] === 'textarea');
        }
    }

    public static function text(mixed $value, int $max, bool $multiline = false): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = strip_tags(str_replace("\r\n", "\n", $text));
        $text = $multiline ? trim(preg_replace("/[ \t]+\n/", "\n", $text)) : trim(preg_replace('/\s+/', ' ', $text));

        return Str::limit($text, $max, '');
    }

    /** Web addresses only: https, http, or a path on rezlify.com. Anything else is dropped. */
    public static function url(mixed $value, int $max = 300): string
    {
        $url = trim(is_scalar($value) ? (string) $value : '');
        if ($url === '' || strlen($url) > $max) {
            return '';
        }
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $url;
        }

        return preg_match('#^https?://[^\s<>"\']+$#i', $url) ? $url : '';
    }
}
