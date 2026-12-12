#!/usr/bin/env python3
"""Photo albums on the website: shows a client gallery on the owner's website when they switch it on. Safe to run twice. Run from the rezlify-api folder."""
import re, sys
from pathlib import Path

def fail(msg):
    print("FAILED: " + msg)
    sys.exit(1)

def edit(path, steps):
    p = Path(path)
    if not p.exists():
        fail(f"{path} is missing")
    s = p.read_text()
    changed = False
    for guard, fn in steps:
        if guard in s:
            continue
        new = fn(s)
        if new is None:
            fail(f"{path}: could not find the place for {guard!r}")
        s, changed = new, True
    if changed:
        p.write_text(s)
    print(("changed " if changed else "already done ") + path)

def once(old, new):
    def f(s):
        return s.replace(old, new, 1) if s.count(old) == 1 else None
    return f

# The gallery may be linked to a website.
def fillable(s):
    m = re.search(r"protected \$fillable = \[", s)
    return None if not m else s[:m.end()] + "'showcase_site_id', " + s[m.end():]

def present_owner(s):
    old = "'is_active' => $this->is_active,"
    return s.replace(old, old + "\n            'showcase_site_id' => $this->showcase_site_id,", 1) if s.count(old) == 1 else None

edit("app/Models/SiteGallery.php", [("'showcase_site_id'", fillable), ("$this->showcase_site_id", present_owner)])

# The owner's side: the site they pick must be theirs.
def check(s):
    old = "        // The photographer picks a day; the link works through the end of it."
    new = """        if (! empty($data['showcase_site_id']) && ! Site::query()->whereKey($data['showcase_site_id'])->where('user_id', $request->user()->id)->exists()) {
            throw ValidationException::withMessages(['showcase_site_id' => 'Pick one of your own websites.']);
        }

"""
    return s.replace(old, new + old, 1) if s.count(old) == 1 else None

edit("app/Http/Controllers/Api/SiteGalleryController.php", [
    ("use App\\Models\\Site;\n", once("use App\\Models\\SiteGallery;\n", "use App\\Models\\Site;\nuse App\\Models\\SiteGallery;\n")),
    ("'showcase_site_id' => [", once("            'allow_favourites' => ['sometimes', 'boolean'],\n", "            'allow_favourites' => ['sometimes', 'boolean'],\n            'showcase_site_id' => ['sometimes', 'nullable', 'string', 'size:26'],\n")),
    ("whereKey($data['showcase_site_id'])", check),
])

# The public list, and the new section type.
edit("routes/api.php", [("SiteAlbumController", once("    Route::get('/sites/{name}/products', ", "    Route::get('/sites/{name}/albums', [\\App\\Http\\Controllers\\Api\\SiteAlbumController::class, 'index'])->where('name', '[a-z0-9-]{3,30}')->middleware('throttle:120,1,get-site-albums');\n    Route::get('/sites/{name}/products', "))])
edit("app/Support/SiteSectionTypes.php", [("'albums'", once("'sale', 'books',\n    ];", "'sale', 'books', 'albums',\n    ];"))])
if Path("app/Services/Ai/SiteWriter.php").exists():
    edit("app/Services/Ai/SiteWriter.php", [("'books', 'albums']", once("'ministries', 'books'];", "'ministries', 'books', 'albums'];"))])

# Hearth starts with a Photos section for albums in place of the loose pictures.
def starter(s):
    a = s.find("private static function forHearth()")
    b = s.find("private static function forGrace()", a)
    if a < 0 or b < 0:
        return None
    body = s[a:b]
    old = "$photos = ['gallery', 'grid', ['title' => 'Photos', 'intro' => 'Moments from our services and events.', 'photos' => []], $anim];"
    new = "$photos = ['albums', 'cards', ['title' => 'Photos', 'intro' => 'Moments from our services and events.'], $anim];"
    if body.count(old) != 1:
        return None
    return s[:a] + body.replace(old, new, 1) + s[b:]

edit("app/Support/SiteStarter.php", [("$photos = ['albums'", starter)])
