#!/usr/bin/env python3
"""Adds the favicon_path field to the Site model and the owner's settings. Safe to run twice. Run from the API folder."""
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
sub(M, "        'logo_path',\n        'contact',", "        'logo_path',\n        'favicon_path',\n        'contact',", "'favicon_path',\n        'contact'")
sub(M, "            'logo_path' => $this->logo_path,\n            'contact' => $this->contact ?? [],\n            'footer' => $this->footer,", "            'logo_path' => $this->logo_path,\n            'favicon_path' => $this->favicon_path,\n            'contact' => $this->contact ?? [],\n            'footer' => $this->footer,", "'favicon_path' => $this->favicon_path,\n            'contact' => $this->contact ?? [],\n            'footer'")
sub(M, "            'logo_path' => $this->logo_path,\n            'contact' => $this->contact ?? [],\n            ...($this->footer", "            'logo_path' => $this->logo_path,\n            'favicon_path' => $this->favicon_path,\n            'contact' => $this->contact ?? [],\n            ...($this->footer", "'favicon_path' => $this->favicon_path,\n            'contact' => $this->contact ?? [],\n            ...(")

C = "app/Http/Controllers/Api/SiteBuilderController.php"
sub(C, "            'logo_path' => ['sometimes', 'nullable', 'string', 'max:255'],\n", "            'logo_path' => ['sometimes', 'nullable', 'string', 'max:255'],\n            'favicon_path' => ['sometimes', 'nullable', 'string', 'max:255'],\n", "'favicon_path' => ['sometimes'")
sub(C, "{ mode?, colors?, title?, tagline?, logo_path?, contact?, name? }", "{ mode?, colors?, title?, tagline?, logo_path?, favicon_path?, contact?, name? }", "logo_path?, favicon_path?")
