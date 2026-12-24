<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\TicketStatus;
use App\Exceptions\ApiException;
use App\Models\Account;
use App\Models\Order;
use App\Models\Refund;
use App\Models\Ticket;
use App\Services\Payments\PaymentService;
use App\Support\Audit;
use App\Support\Money;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Spec §15.5: request → approve/execute. Refunded tickets become void immediately. */
final class RefundService
{
    public function __construct(
        private readonly TicketStateMachine $machine,
        private readonly PaymentService $payments,
        private readonly Notifier $notifier,
    ) {}

    public function request(Order $order, array $ticketIds, string $reason, Account $by): Refund
    {
        // The order row is locked so two requests at the same moment cannot both claim the same tickets.
        return DB::transaction(function () use ($order, $ticketIds, $reason, $by) {
            Order::query()->withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->first();

            return $this->createRequest($order, $ticketIds, $reason, $by);
        });
    }

    private function createRequest(Order $order, array $ticketIds, string $reason, Account $by): Refund
    {
        if (! in_array($order->status, [OrderStatus::Paid, OrderStatus::PartiallyRefunded], true)) {
            throw new ApiException('NOT_REFUNDABLE', 'Only paid orders can be refunded.', 422);
        }
        $open = $order->refunds()->whereIn('status', ['requested', 'approved', 'processed'])->get();
        // A ticket already in an open or processed refund cannot be refunded twice.
        $alreadyAsked = $open->pluck('ticket_ids')->flatten()->filter()->all();
        $tickets = Ticket::query()->withoutGlobalScopes()->where('order_id', $order->id)
            ->when($ticketIds, fn ($q) => $q->whereIn('id', $ticketIds))
            ->whereNotIn('id', $alreadyAsked ?: ['-'])
            ->where('status', TicketStatus::Active->value)->get();
        if ($tickets->isEmpty()) {
            throw new ApiException('NOTHING_TO_REFUND', 'No refundable (unused, active) tickets selected.', 422);
        }
        $subtotal = (int) $order->subtotal_paisa;
        // Partial refund: ticket prices with the order's promo discount spread pro rata (what was really paid).
        $amount = $subtotal > 0 ? intdiv((int) $tickets->sum('sale_amount_paisa') * max(0, $subtotal - (int) $order->discount_paisa), $subtotal) : 0;
        if ($open->isEmpty() && $tickets->count() === $order->tickets()->withoutGlobalScopes()->count()) {
            $amount = (int) $order->total_paisa; // full refund includes the service fee
        }
        // Never more than what is left of the order total.
        $amount = min($amount, max(0, (int) $order->total_paisa - (int) $open->sum('amount_paisa')));
        $refund = $order->refunds()->create([
            'ticket_ids' => $tickets->pluck('id')->all(), 'amount_paisa' => $amount, 'reason' => $reason,
            'status' => 'requested', 'requested_by' => $by->id,
        ]);
        Audit::record('refund.request', $refund, null, ['order' => $order->code, 'amount_paisa' => $amount, 'tickets' => $tickets->count()]);

        return $refund;
    }

    /** Finance / super admin. $manualReference for refunds paid outside the gateway. */
    public function execute(Refund $refund, Account $by, ?string $manualReference = null): Refund
    {
        // One refund of an order at a time: a double click or two admins must not pay it twice.
        $lock = Cache::lock('refund:order:'.$refund->order_id, 120);
        if (! $lock->get()) {
            throw new ApiException('REFUND_BUSY', 'A refund for this order is being processed right now. Check it again in a minute.', 409);
        }
        try {
            return $this->pay($refund->refresh(), $by, $manualReference);
        } finally {
            $lock->release();
        }
    }

    public function reject(Refund $refund, Account $by): Refund
    {
        $done = Refund::query()->whereKey($refund->id)->whereIn('status', ['requested', 'approved'])
            ->update(['status' => 'rejected', 'approved_by' => $by->id, 'updated_at' => now()]);
        if (! $done) {
            throw new ApiException('REFUND_STATE', 'This refund was already handled.', 409);
        }
        Audit::record('refund.reject', $refund);

        return $refund->refresh();
    }

    private function pay(Refund $refund, Account $by, ?string $manualReference): Refund
    {
        if ($refund->status !== 'requested' && $refund->status !== 'approved') {
            throw new ApiException('REFUND_STATE', 'This refund was already handled.', 409);
        }
        $order = Order::query()->withoutGlobalScopes()->findOrFail($refund->order_id);
        $payment = $order->payments()->where('status', 'validated')->latest('id')->first();
        $amount = (int) $refund->amount_paisa;
        // Checked before anything changes: money taken outside bKash can only go back by hand.
        if ($amount > 0 && ! $manualReference && $payment?->gateway !== 'bkash') {
            throw new ApiException('MANUAL_REFERENCE_REQUIRED', 'This order was not paid through bKash. Return the money yourself, then enter the reference here.', 422);
        }

        // Void first: a ticket being refunded must not be able to enter.
        DB::transaction(function () use ($refund, $by, $order) {
            $this->machine->void(Ticket::query()->withoutGlobalScopes()->whereIn('id', $refund->ticket_ids), 'Refunded', $by->id);
            $remaining = Ticket::query()->withoutGlobalScopes()->where('order_id', $order->id)->whereIn('status', ['active', 'used'])->count();
            $order->forceFill(['status' => $remaining === 0 ? OrderStatus::Refunded : OrderStatus::PartiallyRefunded])->save();
        });

        $ref = $manualReference ?: ($amount > 0 ? $this->payments->gateway('bkash')->refund($payment, $amount, $refund->reason) : 'free-ticket');
        $refund->forceFill(['status' => 'processed', 'approved_by' => $by->id, 'gateway_refund_ref' => $ref, 'processed_at' => now()])->save();
        Audit::record('refund.execute', $refund, null, ['order' => $order->code, 'ref' => $ref, 'manual' => (bool) $manualReference]);

        if ($amount > 0) {
            $data = ['code' => $order->code, 'amount' => Money::format($amount)];
            if ($phone = Phone::e164($order->buyer_phone)) {
                $this->notifier->queue('sms', $phone, 'refund_processed', $data, $order->locale);
            }
            if ($order->buyer_email) {
                $this->notifier->queue('email', $order->buyer_email, 'refund_processed', $data, $order->locale);
            }
        }

        return $refund->refresh();
    }
}
