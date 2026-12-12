#!/usr/bin/env python3
"""Old church designs stay hidden from the picker but remain valid underneath, so existing websites and tests keep working. Safe to run twice. Run from the rezlify-api folder."""
import re, sys
from pathlib import Path

def fail(msg):
    print("FAILED: " + msg)
    sys.exit(1)

# 1. keys() lists every design again, hidden ones included; only the picker (catalogue) skips them.
p = Path("app/Support/SiteTemplates.php")
s = p.read_text()
old = "return array_keys(array_filter(self::DESIGNS, fn (array $design) => ! ($design['hidden'] ?? false)));"
new = "return array_keys(self::DESIGNS);"
if old in s:
    p.write_text(s.replace(old, new, 1))
    print("changed app/Support/SiteTemplates.php")
elif new in s:
    print("already done app/Support/SiteTemplates.php")
else:
    fail("app/Support/SiteTemplates.php: could not find keys()")

# 2. The grain test no longer expects the hidden designs to be refused.
p = Path("tests/Feature/SiteGrainTest.php")
s = p.read_text()
m = re.search(r"\n\s*expect\(\$keys\)->toContain\('hearth'\).*?SiteTemplates::keys\(\)\)->not->toContain\('haven'\);\n", s, re.S)
if m:
    s = s[:m.start()] + "\n    expect($keys)->toContain('hearth')\n        ->and($keys)->not->toContain('anchor')->not->toContain('grace')->not->toContain('shiloh')->not->toContain('haven');\n" + s[m.end():]
    p.write_text(s)
    print("changed tests/Feature/SiteGrainTest.php")
else:
    print("already done tests/Feature/SiteGrainTest.php")

# 3. The design list test: Hearth first, the old four not listed. Starting from any design key still works.
p = Path("tests/Feature/SiteTemplatesTest.php")
s = p.read_text()
orig = s
m = re.search(r"^it\('lists only the finished designs[^\n]*\n.*?^\}\);\n", s, re.S | re.M)
if m and "->not->toContain('anchor')" not in m.group(0):
    block = """it('lists only the finished designs, with their kinds and pages', function () {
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
    s = s[:m.start()] + block + s[m.end():]
# put back the anchor start line if the earlier test fix had changed it
s = s.replace("['template_key' => 'anchor', 'title' => 'Grace Chapel'])->assertJsonValidationErrors('template_key');\n    $this->postJson('/api/me/site', ['template_key' => 'hearth', 'title' => 'Grace Chapel'])->assertCreated()", "['template_key' => 'anchor', 'title' => 'Grace Chapel'])->assertCreated()")
if s != orig:
    p.write_text(s)
    print("changed tests/Feature/SiteTemplatesTest.php")
else:
    print("already done tests/Feature/SiteTemplatesTest.php")
