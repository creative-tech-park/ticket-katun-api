<?php

use App\Jobs\ExecuteRefund;
use App\Models\Category;
use App\Models\NotificationOutbox;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Ticket;
use App\Services\RefundService;
use App\Services\SettlementService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** A paid order with its tickets and a validated payment. */
function paidOrder($test, $event, string $code, array $o = [], string $gateway = 'bkash', int $qty = 1): Order
{
    $order = Order::query()->create(array_merge([
        'code' => $code, 'event_id' => $event->id, 'buyer_name' => 'B', 'buyer_phone' => '01712345678', 'buyer_phone_hash' => 'h', 'buyer_phone_masked' => '017*****678',
        'status' => 'paid', 'subtotal_paisa' => 100000 * $qty, 'buyer_fee_paisa' => 5000, 'total_paisa' => 100000 * $qty + 5000, 'platform_fee_paisa' => 5000,
        'gateway_fee_paisa' => 0, 'organizer_net_paisa' => 100000 * $qty, 'paid_at' => now(), 'gateway' => $gateway,
    ], $o));
    Payment::create(['order_id' => $order->id, 'gateway' => $gateway, 'tran_id' => $code.'-1', 'val_id' => 'CH0011'.$code, 'gateway_txn_id' => 'TRX'.$code, 'amount_paisa' => $order->total_paisa, 'status' => 'validated']);
    Ticket::query()->withoutGlobalScopes()->where('event_id', $event->id)->where('channel', 'online')->where('status', 'available')->orderBy('serial')->take($qty)->get()
        ->each(fn ($t) => $test->setStatus($t, 'active', ['order_id' => $order->id, 'sale_amount_paisa' => (int) ($order->subtotal_paisa / $qty), 'sold_at' => now()]));

    return $order;
}

function fakeRefunds(): void
{
    Http::fake([
        '*/checkout/token/grant' => Http::response(['id_token' => 'IDT']),
        '*/checkout/payment/refund' => fn ($r) => Http::response(['transactionStatus' => 'Completed', 'refundTrxID' => 'RF-'.$r['trxID']]),
    ]);
}

beforeEach(function () {
    [$this->org, $this->owner] = $this->organization();
    $this->event = $this->event($this->org, [[100000, 20, 5]]);
    $this->finance = $this->admin();
});

it('does not charge the organizer for a late payment that went straight back to the customer', function () {
    paidOrder($this, $this->event, 'GOOD22');
    // Paid after the hold, tickets gone: refunded at once, never issued (paid_at stays empty).
    $late = paidOrder($this, $this->event, 'LATE22', ['status' => 'refunded', 'paid_at' => null, 'organizer_net_paisa' => 0], 'bkash', 1);
    $late->refunds()->create(['ticket_ids' => [], 'amount_paisa' => $late->total_paisa, 'reason' => 'Late', 'status' => 'processed', 'processed_at' => now()]);

    $s = app(SettlementService::class)->generate($this->event->fresh(), true);
    expect($s->gross_online_paisa)->toBe(100000)->and($s->refunds_paisa)->toBe(0)->and($s->net_payable_paisa)->toBe(100000);
    $this->panel($this->owner, $this->org->id)->getJson("/api/v1/organizer/events/{$this->event->id}/reports")->assertOk()
        ->assertJsonPath('online.net.paisa', 100000)->assertJsonPath('online.refunds.paisa', 0);
});

it('pays a settlement once only', function () {
    paidOrder($this, $this->event, 'SETT22');
    $s = app(SettlementService::class)->generate($this->event->fresh(), true);
    $as = $this->panel($this->finance);
    $as->postJson("/api/v1/admin/settlements/{$s->id}/approve")->assertOk();
    $as->postJson("/api/v1/admin/settlements/{$s->id}/paid", ['reference' => 'A'])->assertOk();
    $this->assertError($as->postJson("/api/v1/admin/settlements/{$s->id}/approve"), 422, 'NOT_DRAFT');
    $as->postJson("/api/v1/admin/settlements/{$s->id}/paid", ['reference' => 'B'])->assertStatus(422);
    expect($s->fresh()->payout_reference)->toBe('A');
});

it('sends a refund to bKash once, however often it is pressed, and cannot reject it afterwards', function () {
    fakeRefunds();
    $order = paidOrder($this, $this->event, 'ONCE22');
    $svc = app(RefundService::class);
    $refund = $svc->request($order, [], 'Cannot attend', $this->finance);

    $lock = Cache::lock('refund:order:'.$order->id, 60);
    $lock->get(); // another admin is in the middle of it
    expect(fn () => $svc->execute($refund, $this->finance))->toThrow('being processed');
    $lock->release();

    $svc->execute($refund, $this->finance);
    expect(fn () => $svc->execute($refund->fresh(), $this->finance))->toThrow('already handled')
        ->and(fn () => $svc->reject($refund->fresh(), $this->finance))->toThrow('already handled');
    Http::assertSentCount(2); // token + one refund
    expect($refund->fresh()->status)->toBe('processed')->and($order->fresh()->status->value)->toBe('refunded');
});

it('refunds free tickets without a gateway and asks for a reference when money was taken by hand', function () {
    Http::fake();
    $svc = app(RefundService::class);
    $free = paidOrder($this, $this->event, 'FREE22', ['subtotal_paisa' => 0, 'buyer_fee_paisa' => 0, 'total_paisa' => 0, 'platform_fee_paisa' => 0, 'organizer_net_paisa' => 0], 'complimentary');
    expect($svc->execute($svc->request($free, [], 'Cannot attend', $this->finance), $this->finance)->status)->toBe('processed');

    $cash = paidOrder($this, $this->event, 'CASH22', [], 'manual');
    $r = $svc->request($cash, [], 'Cannot attend', $this->finance);
    expect(fn () => $svc->execute($r, $this->finance))->toThrow('not paid through bKash')
        ->and(Ticket::query()->withoutGlobalScopes()->where('order_id', $cash->id)->value('status')->value)->toBe('active'); // nothing changed yet
    expect($svc->execute($r->fresh(), $this->finance, 'CASH-BACK-1')->gateway_refund_ref)->toBe('CASH-BACK-1');
    Http::assertNothingSent();
});

it('refunds every order of a cancelled event, one background job per order', function () {
    fakeRefunds();
    Queue::fake([ExecuteRefund::class]);
    foreach (['EVA222', 'EVB222', 'EVC222'] as $c) {
        paidOrder($this, $this->event, $c, [], 'bkash', 2);
    }
    $admin = $this->finance;
    $this->panel($admin)->postJson('/api/v1/auth/confirm-password', ['password' => 'Password123!']);
    $this->postJson("/api/v1/admin/events/{$this->event->id}/cancel", ['reason' => 'Venue flooded, no other date'])
        ->assertOk()->assertJsonPath('data.orders', 3)->assertJsonPath('data.refunds_queued', 3);
    // Entry is closed at once, before any money moves.
    expect(Ticket::query()->withoutGlobalScopes()->where('event_id', $this->event->id)->whereIn('status', ['active', 'available', 'inactive'])->count())->toBe(0)
        ->and(NotificationOutbox::query()->where('template', 'event_cancelled')->count())->toBe(3);

    Queue::pushed(ExecuteRefund::class)->each(fn ($job) => app()->call([$job, 'handle']));
    expect(Order::query()->withoutGlobalScopes()->where('event_id', $this->event->id)->where('status', 'refunded')->count())->toBe(3);
    // A job that runs again does nothing.
    Queue::pushed(ExecuteRefund::class)->each(fn ($job) => app()->call([$job, 'handle']));
    Http::assertSentCount(4); // token + 3 refunds

    $this->assertError($this->panel($this->owner, $this->org->id)->postJson("/api/v1/organizer/events/{$this->event->id}/generate"), 422, 'EVENT_CLOSED');
});

it('does not pretend to cancel an order whose money is under review', function () {
    $order = paidOrder($this, $this->event, 'REVW22', ['status' => 'needs_review', 'paid_at' => null]);
    $this->assertError($this->panel($this->finance)->postJson("/api/v1/admin/orders/{$order->id}/cancel"), 422, 'ORDER_STATE');
    expect($order->fresh()->status->value)->toBe('needs_review');
});

it('explains a duplicate or unusable web address in the CMS', function () {
    $as = $this->panel($this->finance);
    $row = ['name_en' => 'Jazz', 'name_bn' => 'জ্যাজ'];
    $id = $as->postJson('/api/v1/admin/cms/categories', $row + ['slug' => 'jazz-nights'])->assertCreated()->json('data.id');
    $this->assertError($as->postJson('/api/v1/admin/cms/categories', $row + ['slug' => 'Jazz Nights']), 422, 'SLUG_TAKEN');
    $this->assertError($as->postJson('/api/v1/admin/cms/categories', $row + ['slug' => '!!!']), 422, 'INVALID_SLUG');
    $as->putJson("/api/v1/admin/cms/categories/{$id}", $row + ['slug' => 'jazz-nights'])->assertOk();
});

it('keeps an event page working after its category is deleted', function () {
    Category::query()->whereKey($this->event->category_id)->delete();
    $this->getJson('/api/v1/public/events/'.$this->event->slug)->assertOk();
    $this->getJson('/api/v1/public/events')->assertOk();
});
