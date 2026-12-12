#!/usr/bin/env python3
"""SitePaystackTest 'shows the owner what is waiting': it starts with no bank account, the order is paid online with one, then it is gone. Idempotent."""
import pathlib, sys

path = pathlib.Path("tests/Feature/SitePaystackTest.php")
s = path.read_text()
if "The owner starts with no bank account" in s:
    print("ok   already updated"); sys.exit(0)

old = "    Sanctum::actingAs($this->owner);\n    $this->getJson('/api/me/site/earnings')->assertOk()->assertJsonPath('data.has_bank_account', false)->assertJsonPath('data.waiting', 0);\n\n    $order = doneOrder($this);\n"
new = ("    // The owner starts with no bank account; one is needed for the customer to pay online, and it is gone again afterwards.\n"
       "    PayoutAccount::query()->delete();\n"
       "    Sanctum::actingAs($this->owner);\n"
       "    $this->getJson('/api/me/site/earnings')->assertOk()->assertJsonPath('data.has_bank_account', false)->assertJsonPath('data.waiting', 0);\n\n"
       "    bankAccount($this->owner);\n"
       "    $order = doneOrder($this);\n"
       "    PayoutAccount::query()->delete();\n")
if s.count(old) != 1:
    sys.exit("STOP: could not find the start of the 'shows the owner what is waiting' test")
path.write_text(s.replace(old, new)); print("edit shows-the-owner-what-is-waiting test")
