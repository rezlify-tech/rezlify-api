#!/usr/bin/env python3
"""A website offers online payment only when its owner has a verified bank account and has not switched it off. Idempotent. Run from the API folder."""
import pathlib, sys

def sub(path, old, new, marker):
    p = pathlib.Path(path); s = p.read_text()
    if marker in s:
        print(f"ok   {path} ({marker[:50]!r} already there)"); return
    if s.count(old) != 1:
        sys.exit(f"STOP {path}: expected one match for {old[:80]!r}, found {s.count(old)}")
    p.write_text(s.replace(old, new)); print(f"edit {path}")

sub("app/Services/Payments/Paystack.php",
    "    private function http()",
    """    /** This website can take online payments: they are on for everyone, the owner has not switched them off, and there is a verified bank account to pay. */
    public static function siteCanTakePayments(\\App\\Models\\Site $site): bool
    {
        return self::customersCanPay()
            && $site->getAttribute('online_payments') !== false
            && $site->user?->defaultPayoutAccount !== null;
    }

    private function http()""",
    "function siteCanTakePayments")

C = "app/Http/Controllers/Api/SiteStorefrontController.php"
sub(C, "'email' => [Rule::requiredIf(Paystack::customersCanPay()),", "'email' => [Rule::requiredIf(Paystack::siteCanTakePayments($site)),", "requiredIf(Paystack::siteCanTakePayments($site))")
sub(C, "        if (Paystack::customersCanPay()) {\n            $order->startOnlinePayment();", "        if (Paystack::siteCanTakePayments($site)) {\n            $order->startOnlinePayment();", "if (Paystack::siteCanTakePayments($site)) {")
sub("app/Models/SiteBasket.php", "'online_payment' => \\App\\Services\\Payments\\Paystack::customersCanPay(),", "'online_payment' => $this->site ? \\App\\Services\\Payments\\Paystack::siteCanTakePayments($this->site) : false,", "siteCanTakePayments($this->site)")

sub("app/Models/Site.php", "            'delivery' => 'array',\n", "            'delivery' => 'array',\n            'online_payments' => 'boolean',\n", "'online_payments' => 'boolean'")
