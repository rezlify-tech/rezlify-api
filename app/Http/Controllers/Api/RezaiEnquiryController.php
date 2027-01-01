<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HostedSite;
use App\Models\RezaiEnquiry;
use App\Models\RezaiProject;
use App\Support\ClientIp;
use App\Support\Emails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Forms on websites made with Rezlify AI. A visitor's browser posts the form here and is shown a short page.
 * No account is needed to send; only the website's owner can read.
 */
class RezaiEnquiryController extends Controller
{
    private const PER_SENDER_PER_DAY = 5;

    private const PER_SITE_PER_DAY = 100;

    private const EMAILS_PER_DAY = 20;

    /** Fields we never keep, whatever a form asks for. */
    private const NEVER = '/passw|\bpin\b|\bcvv\b|\bcvc\b|card.?(number|no\b|details)|\botp\b|\bbvn\b|\bnin\b|account.?(number|no\b)/i';

    public function store(Request $request, string $name): Response
    {
        $site = HostedSite::query()->where('name', $name)->first();
        if (! $site || $site->status() !== 'live') {
            return $this->page('Not sent', 'This website is not online, so your message was not sent.', 404);
        }
        $back = $site->url();
        // Bots fill the hidden field: thank them and keep nothing.
        if (filled($request->input('rz_hp'))) {
            return $this->page('Message sent', 'Thank you. Your message was sent.', 200, $back);
        }

        $fields = [];
        foreach ($request->post() as $key => $value) {
            if (in_array($key, ['rz_form', 'rz_hp'], true) || count($fields) >= 15) {
                continue;
            }
            // PHP turns spaces in a field's name into underscores.
            $label = Str::ucfirst(Str::limit(Str::squish(str_replace(['_', '-'], ' ', (string) $key)), 50, ''));
            $value = is_array($value) ? implode(', ', array_filter($value, 'is_string')) : (string) $value;
            $value = Str::limit(trim(mb_scrub($value)), 1000, '…');
            if ($label !== '' && $value !== '' && ! preg_match(self::NEVER, $label)) {
                $fields[] = [$label, $value];
            }
        }
        if ($fields === []) {
            return $this->page('Not sent', 'The form was empty. Go back and fill it in.', 422, $back);
        }

        $ipHash = hash('sha256', ClientIp::from($request).'|'.config('app.key'));
        $entry = Cache::lock('rezai:inbox:'.$site->id, 10)->block(5, function () use ($site, $request, $fields, $ipHash) {
            $today = RezaiEnquiry::query()->where('hosted_site_id', $site->id)->where('created_at', '>=', now()->subDay());
            if ((clone $today)->count() >= self::PER_SITE_PER_DAY || (clone $today)->where('ip_hash', $ipHash)->count() >= self::PER_SENDER_PER_DAY) {
                return null;
            }

            return RezaiEnquiry::create([
                'hosted_site_id' => $site->id,
                'form' => Str::limit(Str::squish(mb_scrub((string) $request->input('rz_form'))), 55, '') ?: 'Message',
                'fields' => $fields,
                'ip_hash' => $ipHash,
            ]);
        });
        if ($entry === null) {
            return $this->page('Not sent', 'Too many messages have been sent today. Please call or try again tomorrow.', 429, $back);
        }

        $count = RezaiEnquiry::query()->where('hosted_site_id', $site->id)->where('created_at', '>=', now()->subDay())->count();
        if ($count <= self::EMAILS_PER_DAY) {
            Emails::rezaiEnquiry($site->loadMissing('user'), $entry, $count === self::EMAILS_PER_DAY);
        }

        return $this->page('Message sent', 'Thank you. Your message was sent.', 200, $back);
    }

    /** The same form in the preview: nothing is kept. */
    public function preview(): Response
    {
        return $this->page('This is a preview', 'Nothing was sent. Once the website is published, what people type here reaches you. Press reload to go back.', 200);
    }

    public function index(Request $request, string $id): JsonResponse
    {
        $site = $this->site($request, $id);
        $list = $site ? RezaiEnquiry::query()->where('hosted_site_id', $site)->latest()->latest('id')->limit(100)->get() : collect();
        $data = $list->map(fn (RezaiEnquiry $e) => [
            'id' => $e->id,
            'form' => $e->form,
            'fields' => $e->fields,
            'is_new' => $e->read_at === null,
            'created_at' => $e->created_at?->toIso8601String(),
        ])->all();
        // Seen now.
        RezaiEnquiry::query()->whereIn('id', $list->pluck('id'))->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => $data]);
    }

    public function destroy(Request $request, string $id, string $entry): JsonResponse
    {
        RezaiEnquiry::query()->where('hosted_site_id', $this->site($request, $id))->findOrFail($entry)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    private function site(Request $request, string $id): ?string
    {
        return RezaiProject::query()->where('user_id', $request->user()->id)->findOrFail($id)->hosted_site_id;
    }

    private function page(string $title, string $words, int $status, ?string $back = null): Response
    {
        $link = $back ? '<p><a href="'.e($back).'">Back to the website</a></p>' : '';

        return response(
            '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.e($title).'</title>'
            .'<body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#fff;color:#14161a;font:16px/1.6 system-ui,sans-serif">'
            .'<main style="max-width:26rem;padding:2rem;text-align:center"><h1 style="font-size:1.5rem;margin:0 0 .5rem">'.e($title).'</h1><p>'.e($words).'</p>'.$link.'</main></body></html>',
            $status,
            [
                'Content-Type' => 'text/html; charset=utf-8',
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors https://*.rezlify.com http://localhost:3000",
                'X-Robots-Tag' => 'noindex',
            ],
        );
    }
}
