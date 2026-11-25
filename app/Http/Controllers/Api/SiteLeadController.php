<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteLead;
use App\Support\SiteContent;
use App\Support\BookingForms;
use App\Support\Emails;
use App\Support\ImageStore;
use App\Support\SiteNames;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Requests from a business website's request form.
 *   POST  /api/sites/{name}/requests      a customer asks for a quote (live websites only)
 *   GET   /api/me/site/requests?status=   the owner's requests, newest first, with counts
 *   PATCH /api/me/site/requests/{id}      { status } contacted, won, lost or spam (reading one marks it read)
 *
 * Requests made on a business website go straight to the business: payment for these jobs is
 * between them (Rezlify only holds money for jobs booked on rezlify.com).
 */
class SiteLeadController extends Controller
{
    /** Most requests one sender can send to the same website in a day (stops floods). */
    private const DAILY_PER_SENDER = 5;

    public function store(Request $request, string $name): JsonResponse
    {
        $site = Site::with('shop.user')->where('name', SiteNames::clean($name))->first();
        abort_unless($site && $site->isLive(), 404, 'This website isn\'t taking requests right now.');

        // With photos, the form comes as multipart: its fields in one JSON "payload", and photos[].
        if (is_string($request->input('payload'))) {
            $request->merge((array) json_decode($request->input('payload'), true));
        }
        // The trade's own questions: only the trades this business does.
        $trades = array_values(array_filter([$site->shop->trade, ...($site->shop->extra_trades ?? [])]));
        $trade = in_array($request->input('trade'), $trades, true) ? $request->input('trade') : null;
        $answers = is_array($request->input('answers')) ? $request->input('answers') : [];
        $tradeRules = [];
        if ($trade) {
            foreach (BookingForms::rules($trade, $answers) as $key => $rule) {
                $tradeRules[preg_replace('/^details/', 'answers', $key)] = $rule;
            }
        }

        $data = $request->validate([
            'service' => ['nullable', 'string', 'max:80'],
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required', 'string', 'max:20'],
            'area' => ['nullable', 'string', 'max:80'],
            'details' => ['nullable', 'string', 'max:1000'],
            // Order by item: what they counted from the price list, how it reaches the business, when.
            'items' => ['sometimes', 'array', 'max:'.SiteContent::PRICE_LIST_MAX['items']],
            'items.*.group' => ['nullable', 'string', 'max:40'],
            'items.*.name' => ['required', 'string', 'max:60'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:99'],
            'handover' => ['nullable', 'string', 'in:'.implode(',', SiteContent::HANDOVERS)],
            'date' => ['nullable', 'date', 'after_or_equal:today', 'before:+1 year'],
            // A hidden field people never see: bots fill it in.
            'website' => ['nullable', 'string', 'max:200'],
            'trade' => ['nullable', 'string', 'max:60'],
            'photos' => ['sometimes', 'array', 'max:'.SiteLead::MAX_PHOTOS],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            ...$tradeRules,
        ], [
            'photos.max' => 'You can add up to '.SiteLead::MAX_PHOTOS.' photos.',
            'photos.*.max' => 'Each photo must be 8MB or smaller.',
            'photos.*.image' => 'Photos must be pictures (JPG, PNG or WebP).',
        ], $trade ? collect(BookingForms::attributes($trade))->mapWithKeys(fn ($v, $k) => [preg_replace('/^details/', 'answers', $k) => $v])->all() : []);

        $phone = $this->phone($data['phone']);
        $ipHash = hash('sha256', (string) $request->ip().'|'.config('app.key'));

        // Bots: accept quietly, keep nothing.
        if (! empty($data['website'])) {
            return response()->json(['message' => 'Request sent.'], 201);
        }
        $today = SiteLead::where('site_id', $site->id)->where('created_at', '>=', now()->subDay())
            ->where(fn ($q) => $q->where('ip_hash', $ipHash)->orWhere('phone', $phone))->count();
        abort_if($today >= self::DAILY_PER_SENDER, 429, 'You\'ve sent a few requests already today. The business will get back to you.');

        // Priced from the live price list, never from the browser.
        $list = $site->published['priceList'] ?? null;
        $order = ! empty($data['items']) && ($list['on'] ?? false) ? SiteContent::priceItems($list, $data['items']) : null;
        abort_if($order !== null && ! $order['items'], 422, 'Those items are no longer on the price list. Refresh the page and try again.');

        $lead = new SiteLead([
            'service' => $this->clean($data['service'] ?? null),
            'name' => $this->clean($data['name']),
            'phone' => $phone,
            'area' => $this->clean($data['area'] ?? null),
            // Line breaks matter here (a list of rooms, an address): only trim.
            'details' => trim((string) ($data['details'] ?? '')) ?: null,
            'items' => $order['items'] ?? null,
            'estimate' => $order['estimate'] ?? null,
            'estimate_partial' => (bool) ($order['unpriced'] ?? false),
            'handover' => in_array($data['handover'] ?? null, $list['handover'] ?? [], true) ? $data['handover'] : null,
            'wanted_on' => ($list['dates'] ?? false) || $trade ? ($data['date'] ?? null) : null,
            'trade' => $trade,
            'answers' => $trade ? (BookingForms::answers($trade, $answers) ?: null) : null,
        ]);
        $lead->site_id = $site->id;
        $lead->shop_id = $site->shop_id;
        $lead->ip_hash = $ipHash;
        $lead->save();

        $photos = [];
        foreach (array_slice(array_values($request->file('photos', [])), 0, SiteLead::MAX_PHOTOS) as $file) {
            $photos[] = ImageStore::store($file, "site-leads/{$site->id}", 1600, 80)['path'];
        }
        if ($photos) {
            $lead->forceFill(['photos' => $photos])->save();
        }

        Emails::siteLeadReceived($lead->setRelation('site', $site));

        return response()->json(['message' => 'Request sent. '.$site->shop->name.' will get back to you soon.'], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $status = in_array($request->query('status'), SiteLead::STATUSES, true) ? $request->query('status') : 'open';

        $page = SiteLead::where('site_id', $site->id)
            ->when($status === 'open', fn ($q) => $q->whereIn('status', ['new', 'contacted']))
            ->when($status !== 'open', fn ($q) => $q->where('status', $status))
            ->latest()->latest('id')
            ->paginate(30);

        $counts = SiteLead::where('site_id', $site->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'data' => collect($page->items())->map(fn (SiteLead $l) => $this->present($l))->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'counts' => [
                    'open' => (int) (($counts['new'] ?? 0) + ($counts['contacted'] ?? 0)),
                    ...collect(SiteLead::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
                ],
                'unread' => SiteLead::where('site_id', $site->id)->whereNull('read_at')->where('status', '!=', 'spam')->count(),
            ],
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $lead = SiteLead::where('site_id', $site->id)->findOrFail($id);
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'in:'.implode(',', SiteLead::STATUSES)],
            'read' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['status']) && $data['status'] !== $lead->status) {
            $lead->status = $data['status'];
            $lead->status_changed_at = now();
        }
        if (array_key_exists('read', $data)) {
            $lead->read_at = $data['read'] ? ($lead->read_at ?? now()) : null;
        }
        $lead->save();

        return response()->json(['data' => $this->present($lead)]);
    }

    private function mySite(Request $request): Site
    {
        $shop = $request->user()->shop;
        abort_unless($shop, 404, 'Set up your business page first.');
        $site = $shop->site()->first();
        abort_unless($site, 404, 'Start your webpage first.');

        return $site;
    }

    private function present(SiteLead $l): array
    {
        return [
            'id' => $l->id,
            'service' => $l->service,
            'name' => $l->name,
            'phone' => $l->phone,
            'area' => $l->area,
            'details' => $l->details,
            'trade' => $l->trade ? (\App\Support\Trades::find($l->trade)['name'] ?? null) : null,
            'answers' => $l->answers ?? [],
            'photos' => array_map(fn ($p) => ImageStore::url($p), $l->photos ?? []),
            'items' => $l->items,
            'estimate' => $l->estimate,
            'estimatePartial' => $l->estimate_partial,
            'handover' => $l->handover,
            'handoverLabel' => $l->handover ? SiteLead::HANDOVER_LABELS[$l->handover] ?? null : null,
            'wantedOn' => $l->wanted_on?->toDateString(),
            'status' => $l->status,
            'read' => $l->read_at !== null,
            'createdAt' => $l->created_at?->toIso8601String(),
        ];
    }

    private function clean(?string $v): ?string
    {
        $v = trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');

        return $v === '' ? null : $v;
    }

    /** A Nigerian number, kept as 0803… */
    private function phone(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value);
        if (str_starts_with($digits, '234') && strlen($digits) === 13) {
            $digits = '0'.substr($digits, 3);
        }
        if (! preg_match('/^0[789][01]\d{8}$/', $digits)) {
            throw ValidationException::withMessages(['phone' => 'Enter a Nigerian phone number, e.g. 0803 123 4567.']);
        }

        return $digits;
    }
}
