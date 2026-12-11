#!/usr/bin/env python3
"""Adds the logo_spec field (the recipe of a logo made in the builder) to the Site model and the owner's settings. Safe to run twice. Run from the API folder."""
import pathlib, sys

def load(p): return pathlib.Path(p).read_text()
def save(p, s): pathlib.Path(p).write_text(s)

def sub(path, old, new, marker):
    s = load(path)
    if marker in s:
        print(f"ok   {path} ({marker[:34]!r} already there)")
        return
    if s.count(old) != 1:
        sys.exit(f"STOP {path}: expected one match for {old[:70]!r}, found {s.count(old)}")
    save(path, s.replace(old, new)); print(f"edit {path}")

M = "app/Models/Site.php"
sub(M, "        'logo_path',\n", "        'logo_path',\n        'logo_spec',\n", "'logo_spec',\n")
sub(M, "            'contact' => 'array',\n", "            'contact' => 'array',\n            'logo_spec' => 'array',\n", "'logo_spec' => 'array'")
s = load(M)
if "'logo_spec' => $this->logo_spec" in s:
    print("ok   present() already has logo_spec")
else:
    old = "            'logo_path' => $this->logo_path,\n            'favicon_path' => $this->favicon_path,\n            'contact' => $this->contact ?? [],\n            'footer' => $this->footer,"
    if s.count(old) != 1:
        sys.exit(f"STOP {M}: present() block not found once ({s.count(old)}). Is the favicon change installed?")
    save(M, s.replace(old, old.replace("            'favicon_path'", "            'logo_spec' => $this->logo_spec,\n            'favicon_path'"))); print(f"edit {M} present()")

C = "app/Http/Controllers/Api/SiteBuilderController.php"
sub(C, "            'logo_path' => ['sometimes', 'nullable', 'string', 'max:255'],\n", "            'logo_path' => ['sometimes', 'nullable', 'string', 'max:255'],\n            'logo_spec' => ['sometimes', 'nullable', 'array', 'max:40'],\n            'logo_spec.*' => ['nullable', 'max:120'],\n", "'logo_spec' => ['sometimes'")
sub(C, "logo_path?, favicon_path?", "logo_path?, logo_spec?, favicon_path?", "logo_path?, logo_spec?")
