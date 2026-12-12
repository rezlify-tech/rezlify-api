<?php

namespace App\Support;

/**
 * Cleans what the owner sends for the footer into what is stored. Nothing is stored when it matches the design's own
 * footer, so a site that never touched it is unchanged (and not flagged as having unpublished changes).
 */
class SiteFooter
{
    public const PARTS = ['tagline', 'menu', 'social', 'contact'];

    public const MAX_LINKS = 6;

    /** @return array<string, mixed>|null */
    public static function clean(?array $input): ?array
    {
        if (! $input) {
            return null;
        }

        $out = [];

        if (filled($input['bg'] ?? null)) {
            $out['bg'] = strtoupper((string) $input['bg']);
        }
        if (filled(trim((string) ($input['tagline'] ?? '')))) {
            $out['tagline'] = trim((string) $input['tagline']);
        }
        if (filled(trim((string) ($input['copyright'] ?? '')))) {
            $out['copyright'] = trim((string) $input['copyright']);
        }

        // The usual four columns are the default and are never stored.
        if (in_array($input['layout'] ?? null, ['centered', 'big'], true)) {
            $out['layout'] = $input['layout'];
        }

        // Only what is switched off is kept; everything shows unless the owner says otherwise.
        $hidden = [];
        foreach (self::PARTS as $part) {
            if (array_key_exists($part, $input['show'] ?? []) && ! filter_var($input['show'][$part], FILTER_VALIDATE_BOOLEAN)) {
                $hidden[$part] = false;
            }
        }
        if ($hidden !== []) {
            $out['show'] = $hidden;
        }

        $links = [];
        foreach ($input['links'] ?? [] as $link) {
            $label = trim((string) ($link['label'] ?? ''));
            $url = trim((string) ($link['url'] ?? ''));
            if ($label !== '' && $url !== '') {
                $links[] = ['label' => $label, 'url' => $url];
            }
        }
        if ($links !== []) {
            $out['links'] = array_slice($links, 0, self::MAX_LINKS);
        }

        // The small badge at the bottom of the website: "Made with Rezlify" unless the owner changes the words or hides it.
        $badge = $input['badge'] ?? null;
        if (is_array($badge)) {
            if (filter_var($badge['hide'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $out['badge'] = ['hide' => true];
            } else {
                $words = trim((string) ($badge['text'] ?? ''));
                $link = trim((string) ($badge['url'] ?? ''));
                $kept = array_filter(['text' => $words !== '' ? $words : null, 'url' => $link !== '' ? $link : null]);
                if ($kept !== []) {
                    $out['badge'] = $kept;
                }
            }
        }

        return $out === [] ? null : $out;
    }
}
