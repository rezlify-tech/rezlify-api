<?php

use App\Jobs\ScanMessageForScams;
use App\Models\Message;
use App\Support\ScamPatterns;

it('spots the common scams in words', function (string $text, ?string $code) {
    expect(ScamPatterns::check($text))->toBe($code);
})->with([
    ['Pay into my brother account, he will deliver', 'third_party_account'],
    ['You need to pay the delivery fee first before dispatch', 'upfront_fee'],
    ['I have paid, check your alert', 'fake_payment_proof'],
    ['Send half payment first then I bring it', 'pay_first'],
    ['My opay is 8123456789', 'outside_payment'],
    ['Chat me on whatsapp', 'off_platform_contact'],
    ['Is it still available? Can we meet at Shoprite tomorrow?', null],
    ['I sent you the pictures already', null],
    ['Last price is 45k', null],
]);

it('skips the AI when there is no key', function () {
    config(['rezlify.ai.provider' => 'gemini', 'rezlify.ai.gemini_key' => null]);
    $message = new Message(['type' => \App\Enums\MessageType::Text, 'body' => 'Send money now']);

    expect(ScanMessageForScams::worthChecking($message))->toBeFalse();
});
