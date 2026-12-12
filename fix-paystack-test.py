#!/usr/bin/env python3
"""SitePaystackTest: the shop owner now needs a verified bank account before customers can pay online. Idempotent. Run from the API folder."""
import pathlib, re, sys

path = pathlib.Path("tests/Feature/SitePaystackTest.php")
s = path.read_text()
changed = False

# 1. every test starts with the owner holding a verified bank account
anchor = re.search(r"^    \$this->rice = \$this->site->products\(\)->create\(.*\n", s, re.M)
if "bankAccount($this->owner);\n});" in s.split("function payBasket")[0]:
    print("ok   beforeEach already gives the owner a bank account")
else:
    if not anchor or s.count(anchor.group(0)) != 1:
        sys.exit("STOP: could not find the end of the beforeEach (the $this->rice line)")
    s = s.replace(anchor.group(0), anchor.group(0) + "    // Online payment is only offered when there is a verified account to pay into.\n    bankAccount($this->owner);\n")
    changed = True
    print("edit beforeEach")

# 2. bankAccount() must not create a second default account when the owner already has one
m = re.search(r"function bankAccount\(([^)]*)\)\s*(?::\s*([^\s{]+))?\s*\{\n", s)
if not m:
    sys.exit("STOP: could not find function bankAccount")
if "defaultPayoutAccount()->exists()" in s[m.end():m.end() + 200]:
    print("ok   bankAccount already reuses the account")
else:
    pm = re.search(r"\$(\w+)", m.group(1))
    ret = m.group(2)
    if not pm or ret not in (None, "void", "PayoutAccount", "?PayoutAccount", "\\App\\Models\\PayoutAccount"):
        sys.exit(f"STOP: bankAccount has a shape I did not expect: {m.group(0)!r}")
    p = pm.group(1)
    giveback = "return;" if ret == "void" else f"return ${p}->defaultPayoutAccount;"
    guard = f"    if (${p}->defaultPayoutAccount()->exists()) {{\n        {giveback}\n    }}\n"
    s = s[:m.end()] + guard + s[m.end():]
    changed = True
    print("edit bankAccount")

# 3. the test about waiting for a bank account: the owner removes the account after the customer has paid
old = "    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);\n    doneOrder($this);\n    $this->travel(25)->hours();\n\n    $this->artisan('siteorders:payout');\n    expect(SiteOrderPayout::first()->status)->toBe('failed')->and(SiteOrderPayout::first()->failure_reason)->toBe('No bank account on file');"
new = old.replace("    doneOrder($this);\n", "    doneOrder($this);\n    PayoutAccount::query()->delete(); // the owner removed the account after the customer paid\n")
if "removed the account after the customer paid" in s:
    print("ok   waits-for-a-bank-account test already updated")
else:
    if s.count(old) != 1:
        sys.exit("STOP: could not find the 'waits for a bank account' test body")
    s = s.replace(old, new)
    changed = True
    print("edit waits-for-a-bank-account test")

if changed:
    path.write_text(s)
