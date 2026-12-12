#!/usr/bin/env python3
"""Pays businesses through Paystack Transfers, and lets staff switch customer online payments on or off.
Idempotent: safe to run twice. Run from the API folder."""
import pathlib, sys

def load(p): return pathlib.Path(p).read_text()
def save(p, s): pathlib.Path(p).write_text(s)

def sub(path, old, new, marker, count=1):
    s = load(path)
    if marker in s:
        print(f"ok   {path} ({marker[:48]!r} already there)")
        return
    if s.count(old) != count:
        sys.exit(f"STOP {path}: expected {count} match(es) for {old[:80]!r}, found {s.count(old)}")
    save(path, s.replace(old, new)); print(f"edit {path}")

# 1. Which route sends the money: the old provider (VFD) or Paystack.
sub("config/rezlify.php",
    "        'provider' => env('PAYMENT_PROVIDER', 'fake'),\n",
    "        'provider' => env('PAYMENT_PROVIDER', 'fake'),\n        // How businesses are paid for website orders: \"provider\" (the one above) or \"paystack\" (Paystack Transfers).\n        'site_payouts' => env('SITE_PAYOUT_PROVIDER', 'provider'),\n",
    "'site_payouts'")

# 2. Paying a business, and finishing transfers that were still on their way.
P = "app/Services/Payments/SiteOrderPayouts.php"
sub(P, "    public function releaseDue(): int\n    {\n        $count = 0;\n",
    "    public function releaseDue(): int\n    {\n        $this->settleProcessing();\n\n        $count = 0;\n", "$this->settleProcessing();")
sub(P, "$result = $this->payments->transfer($account, $amount, $reference, \"Rezlify website order {$order->code}\");",
    "$result = $this->viaPaystack()\n                ? app(PaystackTransfers::class)->send($account, $amount, $reference, \"Rezlify website order {$order->code}\")\n                : $this->payments->transfer($account, $amount, $reference, \"Rezlify website order {$order->code}\");",
    "app(PaystackTransfers::class)->send(")
s = load(P)
if "function settleReference" not in s:
    idx = s.rstrip().rfind("}")
    add = '''
    /** Businesses are paid through Paystack Transfers when SITE_PAYOUT_PROVIDER=paystack. */
    private function viaPaystack(): bool
    {
        return config('rezlify.payments.site_payouts') === 'paystack';
    }

    /** Transfers Paystack was still working on: ask it, and finish them. Runs with every payout run. */
    public function settleProcessing(): void
    {
        if (! $this->viaPaystack()) {
            return;
        }

        SiteOrderPayout::query()
            ->where('status', SiteOrderPayout::PROCESSING)
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->limit(200)
            ->get()
            ->each(fn (SiteOrderPayout $payout) => $this->settleReference((string) $payout->provider_reference));
    }

    /**
     * Paystack says a transfer finished (webhook) or we are checking one: ask Paystack, never trust the notice.
     * Returns the status the payout now has, or null when there is no such payout or Paystack could not be asked.
     */
    public function settleReference(string $reference): ?string
    {
        $payout = $reference !== '' ? SiteOrderPayout::query()->where('provider_reference', $reference)->first() : null;
        if (! $payout || $payout->status === SiteOrderPayout::SUCCESSFUL) {
            return $payout?->status;
        }

        $status = app(PaystackTransfers::class)->status($reference);
        if ($status === 'successful') {
            $payout->forceFill(['status' => SiteOrderPayout::SUCCESSFUL, 'sent_at' => now(), 'failure_reason' => null])->save();
        } elseif ($status === 'failed') {
            // Failed for good: the next payout run sends it again with a new reference.
            $payout->forceFill(['status' => SiteOrderPayout::FAILED, 'failure_reason' => 'The bank transfer did not go through'])->save();
        }

        return $status === null ? null : $payout->status;
    }
'''
    save(P, s[:idx] + add.lstrip("\n").join(["", ""]) if False else s[:idx].rstrip("\n") + "\n" + add + "}\n")
    print(f"edit {P} (methods)")
else:
    print(f"ok   {P} (methods already there)")

# 3. Paystack tells us a transfer finished.
W = "app/Http/Controllers/Api/SitePaymentController.php"
sub(W, "\\App\\Services\\Payments\\SitePublishPayments $publishing): JsonResponse",
    "\\App\\Services\\Payments\\SitePublishPayments $publishing, \\App\\Services\\Payments\\SiteOrderPayouts $payouts): JsonResponse",
    "SiteOrderPayouts $payouts")
sub(W, "        // Always answer 200 for a genuine notice",
    "        // A payout to a business finished (or failed): ask Paystack, then update it.\n        if (in_array($request->input('event'), ['transfer.success', 'transfer.failed', 'transfer.reversed'], true)) {\n            $payouts->settleReference((string) $request->input('data.reference'));\n        }\n\n        // Always answer 200 for a genuine notice",
    "$payouts->settleReference(")

# 4. Customers paying online on a business website: a switch for staff.
K = "app/Services/Payments/Paystack.php"
sub(K, "    private function http()\n",
    "    /** Customers may pay online on business websites: a key is set and staff have not switched it off. */\n    public static function customersCanPay(): bool\n    {\n        return self::enabled() && \\App\\Support\\AppSettings::get('site_online_payments') !== 'off';\n    }\n\n    private function http()\n",
    "function customersCanPay")
S = "app/Support/AppSettings.php"
sub(S, "            'site_order_fee_percent' => [\n",
    "            'site_online_payments' => [\n                'group' => 'Website orders',\n                'label' => 'Customers can pay online on business websites',\n                'hint' => 'On: customers pay by card or bank on Paystack and the business is paid after the order is done. Off: orders are settled directly with the business. Rezlify\\'s own charges (publishing, gallery packs) are not affected.',\n                'type' => 'choice',\n                'options' => [\n                    'on' => 'On',\n                    'off' => 'Off (settle with the business)',\n                ],\n                'default' => 'on',\n            ],\n            'site_order_fee_percent' => [\n",
    "'site_online_payments' => [")
for f in ("app/Http/Controllers/Api/SiteStorefrontController.php", "app/Models/SiteBasket.php"):
    s = load(f)
    if "Paystack::enabled()" in s:
        save(f, s.replace("Paystack::enabled()", "Paystack::customersCanPay()")); print(f"edit {f}")
    else:
        print(f"ok   {f} (already switched)")
