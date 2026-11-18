<?php

namespace App\Support;

/**
 * Quick, free checks for the scams most common on Nigerian marketplaces. Runs on every
 * text message as it's sent. Returns a reason code, or null. The AI check (ScanMessageForScams)
 * looks at money-related messages and photos these patterns don't catch.
 */
class ScamPatterns
{
    /** Codes the website knows how to explain. */
    public const CODES = ['pay_first', 'outside_payment', 'third_party_account', 'upfront_fee', 'fake_payment_proof', 'off_platform_contact'];

    public static function check(string $text): ?string
    {
        $t = mb_strtolower($text);

        // "Pay into my brother's / manager's account"
        if (preg_match('/\b(my|our)\s+(brother|sister|cousin|wife|husband|manager|boss|mum|mom|dad|friend|uncle|aunty|aunt|partner|agent)\'?s?\s+(account|acct|acc|number|opay|palmpay|moniepoint)/', $t)) {
            return 'third_party_account';
        }

        // Delivery, customs, clearing, registration fees paid upfront
        if (preg_match('/\b(delivery|logistics|dispatch|waybill|customs|clearing|clearance|registration|processing|insurance)\s+(fee|charge|cost|money)\b/', $t)
            && preg_match('/\b(pay|send|transfer)\b/', $t)) {
            return 'upfront_fee';
        }

        // "I have paid, check your alert": payment proof that may be fake
        if (preg_match('/\b(i\s*(have|\'ve)?\s*(paid|transferred|sent\s+(the\s+|your\s+)?(money|payment|cash))|check\s+(your|ur)\s+(alert|account|bank)|payment\s+(receipt|proof|screenshot)|see\s+(the\s+)?(alert|receipt))\b/', $t)) {
            return 'fake_payment_proof';
        }

        // "Pay first / deposit before you see it"
        if (preg_match('/\b(pay|send|transfer|deposit)\b.{0,30}\b(first|before|upfront|up front|half|part\s*payment|commitment)\b/', $t)
            || preg_match('/\b(commitment|part)\s*(fee|payment)\b/', $t)) {
            return 'pay_first';
        }

        // Bank details: account numbers and the usual banks/apps
        $digits = preg_replace('/\D/', '', $text);
        if (preg_match('/\b(account\s*(no|number|num)|acct\s*no|bank\s*details|opay|palmpay|moniepoint|kuda|send\s*(money|it)\s*to|transfer\s*to\s*my|pay\s*(me\s*)?(direct|outside))\b/', $t)
            || preg_match('/(?<!\d)\d{10}(?!\d)/', $text) && ! preg_match('/(?<!\d)0[789][01]\d{8}(?!\d)/', $text)) {
            return 'outside_payment';
        }

        // Moving the chat elsewhere: WhatsApp, phone numbers, Telegram
        if (strlen($digits) >= 10 || preg_match('/\b(whatsapp|whatsap|watsapp|wa\.me|telegram|call\s+me\s+on|chat\s+me\s+on)\b/', $t)) {
            return 'off_platform_contact';
        }

        return null;
    }

    /** Worth a closer (AI) look: talks about money but the quick checks found nothing. */
    public static function mentionsMoney(string $text): bool
    {
        // Includes everyday Nigerian ways of talking about money ("drop small money", "owo", "kudi").
        return (bool) preg_match('/(₦|\bn\d|naira|\bpay|transfer|money|\bowo\b|\bkudi\b|\bego\b|deposit|account|alert|bank|fee|refund|cash|balance|opay|palmpay|moniepoint)/i', $text);
    }
}
