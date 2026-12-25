<?php

namespace App\Services\Payments;

use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\EventPayout;
use App\Support\AppSettings;
use Illuminate\Support\Facades\DB;

/** Pays organisers for tickets sold, one transfer per event, once the waiting time is over. */
class EventTicketPayouts
{
    public function __construct(private PaymentProvider $payments) {}

    /** The same switch website orders use: SITE_PAYOUT_PROVIDER=paystack. */
    private function viaPaystack(): bool
    {
        return config('rezlify.payments.site_payouts') === 'paystack';
    }

    public function releaseDue(): int
    {
        $this->settleProcessing();

        $due = fn () => EventOrder::query()->where('status', EventOrder::PAID)->whereNull('event_payout_id')
            ->where('organiser_amount', '>', 0)->where('release_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('refund_requested_at')->orWhereNotNull('refund_declined_at'));

        foreach ($due()->distinct()->pluck('event_page_id') as $eventId) {
            $event = EventPage::query()->find($eventId);
            if (! $event || $event->isStopped() || ! $this->eventAllows($event)) {
                continue;
            }

            // Gather the sales and tie them to one payout together, so none is ever paid twice.
            DB::transaction(function () use ($due, $event) {
                $orders = $due()->where('event_page_id', $event->id)->lockForUpdate()->get()
                    ->reject(fn (EventOrder $o) => $o->refundOpen($event));
                if ($orders->isEmpty()) {
                    return;
                }
                $payout = EventPayout::create([
                    'event_page_id' => $event->id,
                    'user_id' => $event->user_id,
                    'amount' => $orders->sum('organiser_amount'),
                    'status' => EventPayout::FAILED,
                    'failure_reason' => 'Waiting to be sent',
                ]);
                EventOrder::query()->whereIn('id', $orders->pluck('id'))->update(['event_payout_id' => $payout->id]);
            });
        }

        $count = 0;
        EventPayout::query()->where('status', EventPayout::FAILED)->with(['event', 'organiser.defaultPayoutAccount'])
            ->chunkById(100, function ($payouts) use (&$count) {
                foreach ($payouts as $payout) {
                    if (! $payout->event?->isStopped()) {
                        $this->send($payout);
                        $count++;
                    }
                }
            });

        return $count;
    }

    /** Moving an event to a later date also holds its money until then. */
    private function eventAllows(EventPage $event): bool
    {
        $end = $event->ends_at ?? $event->starts_at;

        return AppSettings::get('event_release_when') === 'after_sale' || $end === null
            || $end->copy()->addHours((int) AppSettings::get('event_release_hours'))->lte(now());
    }

    private function send(EventPayout $payout): void
    {
        // Ticket money only goes to someone whose ID our team has approved.
        if (! $payout->organiser?->identityVerification()->exists()) {
            $payout->forceFill(['failure_reason' => 'Waiting for the organiser’s ID to be approved'])->save();

            return;
        }

        $account = $payout->organiser?->defaultPayoutAccount;
        if (! $account) {
            // Waits here; once the organiser adds a bank account the next run pays it.
            $payout->forceFill(['failure_reason' => 'No bank account on file'])->save();

            return;
        }

        $reference = 'rzev-'.$payout->id.'-'.now()->format('ymdHis');
        $reason = 'Rezlify event tickets';
        // Claimed only if a refund hasn't changed the sum since it was read.
        $claimed = EventPayout::query()->whereKey($payout->id)->where('status', EventPayout::FAILED)->where('amount', $payout->amount)
            ->update(['payout_account_id' => $account->id, 'status' => EventPayout::PROCESSING, 'provider_reference' => $reference, 'failure_reason' => null]);
        if ($claimed !== 1) {
            return;
        }
        $payout->refresh();

        try {
            $result = $this->viaPaystack()
                ? app(PaystackTransfers::class)->send($account, $payout->amount, $reference, $reason)
                : $this->payments->transfer($account, $payout->amount, $reference, $reason);
        } catch (PaymentUnavailable $e) {
            // The money may or may not have left, so it is never resent blindly: it stays "processing" until confirmed.
            report($e);

            return;
        }

        if ($result->failed()) {
            $payout->forceFill(['status' => EventPayout::FAILED, 'failure_reason' => $result->message])->save();
        } elseif ($result->succeeded()) {
            $payout->forceFill(['status' => EventPayout::SUCCESSFUL, 'provider_reference' => $result->providerReference ?? $reference, 'sent_at' => now()])->save();
        }
    }

    private function settleProcessing(): void
    {
        if (! $this->viaPaystack()) {
            return;
        }

        EventPayout::query()->where('status', EventPayout::PROCESSING)->where('updated_at', '<=', now()->subMinutes(2))->limit(200)->get()
            ->each(function (EventPayout $payout) {
                $status = app(PaystackTransfers::class)->status((string) $payout->provider_reference);
                if ($status === 'successful') {
                    $payout->forceFill(['status' => EventPayout::SUCCESSFUL, 'sent_at' => now(), 'failure_reason' => null])->save();
                } elseif ($status === 'failed') {
                    $payout->forceFill(['status' => EventPayout::FAILED, 'failure_reason' => 'The bank transfer did not go through'])->save();
                }
            });
    }
}
