#!/usr/bin/env python3
"""Lets a website keep its own words (or hide) for the small "Made with Rezlify" badge, stored with the footer. Safe to run twice. Run from the API folder."""
import pathlib, sys

def load(p): return pathlib.Path(p).read_text()
def save(p, s): pathlib.Path(p).write_text(s)

def sub(path, old, new, marker):
    s = load(path)
    if marker in s:
        print(f"ok   {path} ({marker[:40]!r} already there)")
        return
    if s.count(old) != 1:
        sys.exit(f"STOP {path}: expected one match for {old[:80]!r}, found {s.count(old)}")
    save(path, s.replace(old, new)); print(f"edit {path}")

def after_line(path, needle, add, marker):
    s = load(path)
    if marker in s:
        print(f"ok   {path} ({marker[:40]!r} already there)")
        return
    lines = s.split("\n")
    hits = [i for i, l in enumerate(lines) if needle in l]
    if len(hits) != 1:
        sys.exit(f"STOP {path}: expected one line containing {needle[:70]!r}, found {len(hits)}")
    lines.insert(hits[0] + 1, add)
    save(path, "\n".join(lines)); print(f"edit {path}")

F = "app/Support/SiteFooter.php"
sub(F, "        return $out === [] ? null : $out;",
"""        // The small badge at the bottom of the website: "Made with Rezlify" unless the owner changes the words or hides it.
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

        return $out === [] ? null : $out;""", "$out['badge']")

C = "app/Http/Controllers/Api/SiteBuilderController.php"
after_line(C, "'footer.links.*.url' =>",
"            'footer.badge' => ['nullable', 'array'],\n            'footer.badge.hide' => ['nullable', 'boolean'],\n            'footer.badge.text' => ['nullable', 'string', 'max:40'],\n            'footer.badge.url' => ['nullable', 'string', 'max:300', 'regex:/^https?:\\/\\/\\S+$/i'],",
"'footer.badge.url' =>")
after_line(C, "'footer.links.*.url.regex' =>", "            'footer.badge.url.regex' => 'The badge link starts with https://',", "'footer.badge.url.regex'")
