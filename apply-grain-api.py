#!/usr/bin/env python3
"""Adds the film grain setting, and hides the four old church designs from new websites. Safe to run twice. Run from the rezlify-api folder."""
import re, sys
from pathlib import Path

def edit(path, pairs):
    p = Path(path)
    s = p.read_text()
    changed = False
    for guard, old, new in pairs:
        if guard in s:
            continue
        if s.count(old) != 1:
            print(f"FAILED: {path}: expected one place for: {old[:80]!r} (found {s.count(old)})")
            sys.exit(1)
        s = s.replace(old, new, 1)
        changed = True
    if changed:
        p.write_text(s)
    print(("changed " if changed else "already done ") + path)

edit("app/Models/Site.php", [
    ("        'grain',\n", "        'mode',\n        'colors',\n        'title',\n", "        'mode',\n        'grain',\n        'colors',\n        'title',\n"),
    ("'grain' => $this->grain,", "            'id' => $this->id,\n            'template_key' => $this->template_key,\n            'mode' => $this->mode,\n", "            'id' => $this->id,\n            'template_key' => $this->template_key,\n            'mode' => $this->mode,\n            'grain' => $this->grain,\n"),
    ("...($this->grain ?", "    public function snapshot(): array\n    {\n        return [\n            'template_key' => $this->template_key,\n            'mode' => $this->mode,\n", "    public function snapshot(): array\n    {\n        return [\n            'template_key' => $this->template_key,\n            'mode' => $this->mode,\n            ...($this->grain ? ['grain' => $this->grain] : []),\n"),
])

edit("app/Http/Controllers/Api/SiteBuilderController.php", [
    ("'grain' => ['sometimes'", "            'mode' => ['sometimes', Rule::in(['light', 'dark'])],\n            'colors' => ['sometimes', 'nullable', 'array'],\n", "            'mode' => ['sometimes', Rule::in(['light', 'dark'])],\n            'grain' => ['sometimes', 'nullable', Rule::in(['off', 'subtle', 'film'])],\n            'colors' => ['sometimes', 'nullable', 'array'],\n"),
])

# The old church designs stay in the code, so nothing breaks, but new websites can no longer start from or switch to them.
p = Path("app/Support/SiteTemplates.php")
s = p.read_text()
changed = False
for key, name in (("anchor", "Anchor"), ("grace", "Grace"), ("shiloh", "Shiloh"), ("haven", "Haven")):
    head = f"        '{key}' => [\n            'name' => '{name}',\n"
    if head + "            'hidden' => true,\n" in s:
        continue
    if s.count(head) != 1:
        print(f"FAILED: app/Support/SiteTemplates.php: could not find the {key} design")
        sys.exit(1)
    s = s.replace(head, head + "            'hidden' => true,\n", 1)
    changed = True
for guard, old, new in (
    ("self::keys(), 'blank'", "return [...array_keys(self::DESIGNS), 'blank'];", "return [...self::keys(), 'blank'];"),
    ("! ($design['hidden'] ?? false)));", "        return array_keys(self::DESIGNS);\n", "        return array_keys(array_filter(self::DESIGNS, fn (array $design) => ! ($design['hidden'] ?? false)));\n"),
    ("if ($design['hidden'] ?? false) {", "        foreach (self::DESIGNS as $key => $design) {\n            $designs[] =", "        foreach (self::DESIGNS as $key => $design) {\n            if ($design['hidden'] ?? false) {\n                continue;\n            }\n            $designs[] ="),
):
    if guard in s:
        continue
    if s.count(old) != 1:
        print(f"FAILED: app/Support/SiteTemplates.php: expected one place for: {old[:70]!r}")
        sys.exit(1)
    s = s.replace(old, new, 1)
    changed = True
if changed:
    p.write_text(s)
print(("changed " if changed else "already done ") + "app/Support/SiteTemplates.php")
