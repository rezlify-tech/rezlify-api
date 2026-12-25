<?php

namespace App\Console\Commands;

use App\Models\EventOrder;
use App\Services\Payments\EventTicketPayments;
use App\Services\Payments\EventTicketPayouts;
use App\Services\Payments\PaymentUnavailable;
use App\Services\Payments\Paystack;
use Illuminate\Console\Command;

/** Ticket housekeeping, every five minutes: confirm or release unpaid seats, refund, and pay organisers. */
class RunEventTickets extends Command
{
    protected $signature = 'eventtickets:run';

    protected $description = 'Check unpaid ticket orders, send refunds and pay event organisers';

    public function handle(EventTicketPayments $payments, EventTicketPayouts $payouts, Paystack $paystack): int
    {
        if (Paystack::enabled()) {
            EventOrder::query()->where('status', EventOrder::PENDING)->where('created_at', '<=', now()->subMinutes(5))
                ->limit(200)->get()->each(fn (EventOrder $order) => $payments->sync($order));

            foreach (EventOrder::query()->where('status', EventOrder::REFUND_DUE)->limit(50)->get() as $order) {
                try {
                    $paystack->refund($order->reference, $order->refund_amount ?? $order->amount);
                    $order->update(['status' => EventOrder::REFUNDED, 'refunded_at' => now()]);
                } catch (PaymentUnavailable $e) {
                    report($e);
                }
            }
        }

        $payouts->releaseDue();

        return self::SUCCESS;
    }
}
