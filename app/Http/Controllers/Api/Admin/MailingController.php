<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\MailCampaign;
use App\Models\Setting;
use App\Support\MailAudience;
use App\Support\MailBlocks;
use App\Support\MailImages;
use App\Support\MailRenderer;
use App\Support\MailSender;
use App\Support\MailTemplates;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Promotional emails: write them from a template, preview, test, send, and see how they went. */
class MailingController extends Controller
{
    public function meta(Request $request): JsonResponse
    {
        return response()->json([
            'templates' => collect(MailTemplates::all())->map(fn ($t, $key) => ['key' => $key, 'label' => $t['label'], 'hint' => $t['hint']])->values(),
            'blocks' => MailBlocks::schema(),
            'segments' => MailAudience::overview($request->user()),
            'dailyCap' => MailSender::dailyCap(),
            'sentToday' => MailSender::sentToday(),
            'tags' => [['tag' => '{first_name}', 'hint' => "The person's first name"]],
        ]);
    }

    public function index(): JsonResponse
    {
        $rows = MailCampaign::query()->latest('id')->limit(100)->get()->map(fn ($c) => $this->summary($c));

        return response()->json(['campaigns' => $rows]);
    }

    public function show(int $id): JsonResponse
    {
        $c = MailCampaign::query()->findOrFail($id);
        $failed = $c->recipients()->where('status', 'failed')->orderBy('id')->limit(20)->get(['email', 'error']);

        return response()->json(['campaign' => $this->full($c), 'failed' => $failed]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['template' => ['required', Rule::in(array_keys(MailTemplates::all()))], 'name' => ['nullable', 'string', 'max:120']]);
        $t = MailTemplates::find($data['template']);

        $c = MailCampaign::query()->create([
            'name' => ($data['name'] ?? '') ?: $t['label'].' – '.CarbonImmutable::now('Africa/Lagos')->format('j M'),
            'subject' => $t['subject'],
            'preheader' => $t['preheader'],
            'template' => $data['template'],
            'audience' => 'me',
            'options' => $t['options'],
            'blocks' => $t['blocks'],
            'status' => 'draft',
            'created_by' => (string) $request->user()->getKey(),
        ]);

        return response()->json(['campaign' => $this->full($c)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $c = MailCampaign::query()->findOrFail($id);
        abort_unless($c->isEditable(), 422, 'This email has been sent, so it cannot be changed. Duplicate it to send a new one.');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'from_name' => ['nullable', 'string', 'max:60'],
            'subject' => ['required', 'string', 'max:150'],
            'preheader' => ['nullable', 'string', 'max:150'],
            'audience' => ['required', Rule::in(array_keys(MailAudience::segments()))],
            'options' => ['nullable', 'array'],
            'blocks' => ['nullable', 'array'],
        ]);

        $c->update([
            'name' => MailBlocks::text($data['name'], 120),
            'subject' => MailBlocks::text($data['subject'], 150),
            'preheader' => MailBlocks::text($data['preheader'] ?? '', 150) ?: null,
            'audience' => $data['audience'],
            'from_name' => MailBlocks::text($data['from_name'] ?? '', 60) ?: null,
            'options' => ['header' => (bool) ($data['options']['header'] ?? true), 'plain' => (bool) ($data['options']['plain'] ?? false)],
            'blocks' => MailBlocks::clean($data['blocks'] ?? []),
        ]);

        return response()->json(['campaign' => $this->full($c->fresh())]);
    }

    /** The email as people will see it, for the editor's preview (works on unsaved changes). */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['nullable', 'string', 'max:150'],
            'preheader' => ['nullable', 'string', 'max:150'],
            'options' => ['nullable', 'array'],
            'blocks' => ['nullable', 'array'],
            'mode' => ['nullable', Rule::in(['light', 'dark'])],
        ]);

        $html = (new MailRenderer)->render([
            'subject' => $data['subject'] ?? '',
            'preheader' => $data['preheader'] ?? '',
            'options' => ['header' => (bool) ($data['options']['header'] ?? true), 'plain' => (bool) ($data['options']['plain'] ?? false)],
            'blocks' => $data['blocks'] ?? [],
        ], [
            'first_name' => MailRenderer::firstName($request->user()->name),
            'mode' => $data['mode'] ?? 'light',
        ]);

        return response()->json(['html' => $html]);
    }

    public function test(Request $request, int $id): JsonResponse
    {
        $c = MailCampaign::query()->findOrFail($id);
        $data = $request->validate(['email' => ['nullable', 'email', 'max:190']]);
        $me = $request->user();

        try {
            (new MailSender)->sendTest($c, $data['email'] ?? $me->email, $me);
        } catch (\Throwable $e) {
            report($e);
            abort(502, 'The test email could not be sent. Check the email settings on the server.');
        }

        return response()->json(['sentTo' => $data['email'] ?? $me->email]);
    }

    public function send(Request $request, int $id): JsonResponse
    {
        $c = MailCampaign::query()->findOrFail($id);
        abort_unless($c->isEditable(), 422, 'This email was already sent.');
        $data = $request->validate([
            'when' => ['required', Rule::in(['now', 'later'])],
            'send_at' => ['required_if:when,later', 'nullable', 'date_format:Y-m-d\TH:i'],
        ]);

        abort_if(trim((string) $c->subject) === '', 422, 'Add a subject first.');
        abort_if(MailBlocks::clean($c->blocks) === [], 422, 'The email is empty. Add some content first.');
        abort_if($c->audience === 'authors' && ! MailAudience::bookTable(), 422, 'Book authors cannot be found on this server yet.');

        if ($data['when'] === 'later') {
            $at = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $data['send_at'], 'Africa/Lagos')->utc();
            abort_if($at->isPast(), 422, 'Pick a time in the future.');
            $c->update(['status' => 'scheduled', 'send_at' => $at]);
        } else {
            abort_if((new MailSender)->start($c) === 0, 422, 'Nobody is in that group yet, so there is nobody to send to.');
        }

        return response()->json(['campaign' => $this->full($c->fresh())]);
    }

    public function unschedule(int $id): JsonResponse
    {
        $c = MailCampaign::query()->where('status', 'scheduled')->findOrFail($id);
        $c->update(['status' => 'draft', 'send_at' => null]);

        return response()->json(['campaign' => $this->full($c->fresh())]);
    }

    public function cancel(int $id): JsonResponse
    {
        $c = MailCampaign::query()->where('status', 'sending')->findOrFail($id);
        $c->recipients()->where('status', 'queued')->update(['status' => 'skipped', 'error' => 'Stopped before it was sent']);
        $c->update(['status' => 'cancelled', 'finished_at' => now()]);

        return response()->json(['campaign' => $this->full($c->fresh())]);
    }

    public function duplicate(Request $request, int $id): JsonResponse
    {
        $c = MailCampaign::query()->findOrFail($id);
        $copy = MailCampaign::query()->create([
            'name' => mb_substr($c->name.' (copy)', 0, 120),
            'subject' => $c->subject, 'preheader' => $c->preheader, 'from_name' => $c->from_name, 'template' => $c->template,
            'audience' => 'me', 'options' => $c->options, 'blocks' => $c->blocks,
            'status' => 'draft', 'created_by' => (string) $request->user()->getKey(),
        ]);

        return response()->json(['campaign' => $this->full($copy)], 201);
    }

    public function destroy(int $id): JsonResponse
    {
        $c = MailCampaign::query()->findOrFail($id);
        abort_unless(in_array($c->status, ['draft', 'scheduled', 'cancelled'], true), 422, 'A sent email stays in the history.');
        $c->delete();

        return response()->json(['ok' => true]);
    }

    public function image(Request $request): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120']]);

        return response()->json(MailImages::store($request->file('image')), 201);
    }

    public function settings(Request $request): JsonResponse
    {
        $data = $request->validate(['daily_cap' => ['required', 'integer', 'min:0', 'max:5000']]);
        Setting::set('mailing_daily_cap', $data['daily_cap']);

        return response()->json(['dailyCap' => MailSender::dailyCap(), 'sentToday' => MailSender::sentToday()]);
    }

    private function summary(MailCampaign $c): array
    {
        return [
            'id' => $c->id, 'name' => $c->name, 'subject' => $c->subject, 'template' => $c->template,
            'audience' => $c->audience, 'status' => $c->status,
            'sendAt' => $c->send_at?->toIso8601String(), 'startedAt' => $c->started_at?->toIso8601String(),
            'finishedAt' => $c->finished_at?->toIso8601String(), 'updatedAt' => $c->updated_at?->toIso8601String(),
            'counts' => $c->counts(),
        ];
    }

    private function full(MailCampaign $c): array
    {
        return $this->summary($c) + [
            'preheader' => $c->preheader,
            'fromName' => $c->from_name,
            'options' => ['header' => (bool) ($c->options['header'] ?? true), 'plain' => (bool) ($c->options['plain'] ?? false)],
            'blocks' => $c->blocks ?? [],
            'editable' => $c->isEditable(),
        ];
    }
}
