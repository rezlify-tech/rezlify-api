<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The link at the bottom of every promotional email. It is signed, so it only works for the
 * person it was made for. Opening it shows a button (so mail scanners that open links do not
 * unsubscribe anyone by accident); the button, or a mail app's one-tap unsubscribe, does it.
 */
class UnsubscribeController extends Controller
{
    public function __invoke(Request $request, string $user): Response
    {
        $u = User::query()->find($user);
        if (! $u) {
            return $this->page('This link is not valid', 'We could not find that account.', null);
        }

        if ($request->isMethod('post')) {
            if ($request->input('action') === 'resubscribe') {
                $u->forceFill(['marketing_unsubscribed_at' => null])->save();

                return $this->page('You are subscribed again', 'You will get our news and offers again.', null);
            }
            $u->forceFill(['marketing_unsubscribed_at' => $u->marketing_unsubscribed_at ?? now()])->save();

            return $this->page(
                'You are unsubscribed',
                'You will not get promotional emails from Rezlify any more. You will still get emails about your account, such as sign-in codes and receipts.',
                ['resubscribe', 'Changed your mind? Subscribe again']
            );
        }

        if ($u->marketing_unsubscribed_at) {
            return $this->page('You are already unsubscribed', 'You do not get promotional emails from Rezlify.', ['resubscribe', 'Subscribe again']);
        }

        return $this->page('Unsubscribe from promotional emails?', 'You will still get emails about your account, such as sign-in codes and receipts.', ['unsubscribe', 'Unsubscribe me']);
    }

    /** @param array{0: string, 1: string}|null $button */
    private function page(string $title, string $text, ?array $button): Response
    {
        $form = $button
            ? '<form method="post" action="'.e(request()->fullUrl()).'"><input type="hidden" name="action" value="'.e($button[0]).'">'
                .'<button type="submit">'.e($button[1]).'</button></form>'
            : '';

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="robots" content="noindex"><title>'.e($title).'</title><style>'
            .'body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;background:#f3f4f4;color:#0a0a0a;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px}'
            .'.c{background:#fff;border:1px solid #e4e6e6;border-radius:16px;max-width:420px;width:100%;padding:28px}'
            .'h1{font-size:20px;font-weight:500;margin:0 0 10px;letter-spacing:-.3px}p{margin:0 0 20px;color:#4d4d4d;line-height:1.6;font-size:14px}'
            .'button{background:#054f31;color:#fff;border:0;border-radius:999px;padding:11px 20px;font-size:14px;font-weight:500;cursor:pointer}'
            .'@media (prefers-color-scheme:dark){body{background:#000;color:#f2f2f2}.c{background:#0d0d0d;border-color:#1f1f1f}p{color:#a3a3a3}button{background:#22d3a0;color:#04130d}}'
            .'</style></head><body><div class="c"><h1>'.e($title).'</h1><p>'.e($text).'</p>'.$form.'</div></body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
