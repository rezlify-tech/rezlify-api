#!/usr/bin/env python3
"""Updates SiteTemplatesTest for the hidden church designs. Safe to run twice. Run from the rezlify-api folder."""
import re, sys
from pathlib import Path

p = Path("tests/Feature/SiteTemplatesTest.php")
s = p.read_text()
orig = s

def block(start):
    m = re.search(r"^it\('" + re.escape(start) + r"[^\n]*\n.*?^\}\);\n", s, re.S | re.M)
    return m

# The designs now hidden can no longer be started, so their start tests go. Hearth's own are in SiteHearthDesignTest.
for name in ("starts a Grace church website", "starts a Shiloh church website", "starts a Haven church website"):
    m = block(name)
    if m:
        s = s[:m.start()] + s[m.end():]

m = block("lists only the finished designs")
if m:
    new = """it('lists only the finished designs, with their kinds and pages', function () {
    $response = $this->getJson('/api/site-templates')
        ->assertOk()
        ->assertJsonPath('data.categories.0', 'Church')
        ->assertJsonPath('data.templates.0.key', 'hearth')
        ->assertJsonPath('data.templates.0.mode', 'dark')
        ->assertJsonCount(7, 'data.templates.0.pages')
        ->assertJsonPath('data.templates.0.pages.0.key', 'home');

    $keys = collect($response->json('data.templates'))->pluck('key');
    expect($keys)->toContain('studio')->toContain('feast')->toContain('muse')->toContain('volt')
        ->not->toContain('anchor')->not->toContain('grace')->not->toContain('shiloh')->not->toContain('haven');
});
"""
    s = s[:m.start()] + new + s[m.end():]

s = s.replace("['template_key' => 'anchor', 'title' => 'Grace Chapel'])->assertCreated()", "['template_key' => 'anchor', 'title' => 'Grace Chapel'])->assertJsonValidationErrors('template_key');\n    $this->postJson('/api/me/site', ['template_key' => 'hearth', 'title' => 'Grace Chapel'])->assertCreated()")

if s == orig:
    print("already done tests/Feature/SiteTemplatesTest.php")
else:
    if "'hearth', 'title' => 'Grace Chapel'" not in s or "starts a Grace church" in s or "lists only the finished designs, with their kinds and pages', function () {\n    $response" not in s:
        print("FAILED: could not update every part of SiteTemplatesTest.php, nothing was written")
        sys.exit(1)
    p.write_text(s)
    print("changed tests/Feature/SiteTemplatesTest.php")
