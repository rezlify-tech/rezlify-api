#!/usr/bin/env python3
"""Lets each business choose who pays Paystack's card charge on online orders. Idempotent. Run from the API folder."""
import pathlib, sys

def load(p): return pathlib.Path(p).read_text()
def save(p, s): pathlib.Path(p).write_text(s)

def sub(path, old, new, marker):
    s = load(path)
    if marker in s:
        print(f"ok   {path} ({marker[:48]!r} already there)")
        return
    if s.count(old) != 1:
        sys.exit(f"STOP {path}: expected one match for {old[:80]!r}, found {s.count(old)}")
    save(path, s.replace(old, new)); print(f"edit {path}")

O = "app/Models/SiteOrder.php"
sub(O, "'rider_name', 'rider_phone'];", "'rider_name', 'rider_phone', 'online_fee'];", "'online_fee']")
sub(O, "return (int) $this->subtotal + ($this->delivery_fee_online ? (int) $this->delivery_fee : 0);",
       "return (int) $this->subtotal + ($this->delivery_fee_online ? (int) $this->delivery_fee : 0) + (int) $this->online_fee;",
       "+ (int) $this->online_fee;")
sub(O, "        $split = self::split((int) $this->subtotal, $providerFee);\n",
       "        // The customer paid the card charge on top: none of it comes out of the business's share.\n        // The business chose to pay it: it does, whatever the admin default. A business that never chose follows the admin setting.\n        $chose = $this->site?->card_fee_payer;\n        $split = self::split((int) $this->subtotal, (int) $this->online_fee > 0 ? 0 : $providerFee);\n        if ((int) $this->online_fee === 0 && $chose === 'business') {\n            $split['owner_amount'] = max(0, (int) $this->subtotal - $split['rezlify_fee'] - $providerFee);\n        }\n        $split['provider_fee'] = $providerFee;\n",
       "$chose = $this->site?->card_fee_payer;")
sub(O, "            'payment_status' => self::PENDING,\n            'payment_reference' => 'rzs_'",
       "            'payment_status' => self::PENDING,\n            'online_fee' => \\App\\Support\\CardFee::surchargeFor($this),\n            'payment_reference' => 'rzs_'",
       "'online_fee' => \\App\\Support\\CardFee::surchargeFor")

B = "app/Models/SiteBasket.php"
sub(B, "'online_payment' => \\App\\Services\\Payments\\Paystack::customersCanPay(),",
       "'online_payment' => \\App\\Services\\Payments\\Paystack::customersCanPay(), 'card_fee_payer' => $this->site ? \\App\\Support\\CardFee::payer($this->site) : 'business',",
       "'card_fee_payer'")

R = "routes/api.php"
sub(R, "    Route::put('/me/site/delivery', [\\App\\Http\\Controllers\\Api\\SiteOrderController::class, 'updateDelivery'])->middleware('throttle:30,60,put-me-site-delivery');\n",
       "    Route::put('/me/site/delivery', [\\App\\Http\\Controllers\\Api\\SiteOrderController::class, 'updateDelivery'])->middleware('throttle:30,60,put-me-site-delivery');\n    Route::get('/me/site/card-fee', [\\App\\Http\\Controllers\\Api\\SiteCardFeeController::class, 'show']);\n    Route::put('/me/site/card-fee', [\\App\\Http\\Controllers\\Api\\SiteCardFeeController::class, 'update'])->middleware('throttle:30,60,put-me-site-card-fee');\n",
       "SiteCardFeeController::class, 'show'")
