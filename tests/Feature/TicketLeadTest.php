<?php

use App\Jobs\BulkStatusJob;
use App\Models\AuditLog;
use App\Models\FraudFlag;
use App\Models\Ticket;
use App\Models\TicketLead;
use App\Models\VerifyView;
use App\Services\ActivationService;
use App\Services\TicketOperations;
use App\Support\ManualCode;
use App\Support\TicketToken;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    [$this->org, $this->owner] = $this->organization();
    $this->event = $this->event($this->org);
    [$this->seller, $this->sellerToken, $this->device] = $this->staff($this->org, $this->event, 'seller');
    $this->memberId = fn ($user, $org = null) => DB::table('organization_members')->where('organization_id', ($org ?? $this->org)->id)->where('user_id', $user->id)->value('id');
    $this->bulk = fn (array $body, string $do = 'apply', $as = null) => $this->panel($as ?? $this->owner, $this->org->id)->postJson("/api/v1/organizer/events/{$this->event->id}/bulk/{$do}", $body);
    $this->one = fn (Ticket $t, string $action = 'activate', array $more = []) => ($this->bulk)(['action' => $action, 'serial_from' => $t->serial, 'serial_to' => $t->serial] + $more);
    /** Open a ticket page, or send a phone number from it, as one browser. */
    $this->page = fn (string $token, ?string $device = null, string $path = 'verify') => $this->withHeader('X-TK-Device', $device ?? '')->getJson("/api/v1/public/{$path}/{$token}");
    $this->give = fn (string $token, string $phone, ?string $device = null, string $path = 'verify') => $this->withHeader('X-TK-Device', $device ?? '')->postJson("/api/v1/public/{$path}/{$token}/phone", ['phone' => $phone]);
    $this->a = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $this->b = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
});

// ---- Bulk activation for a sales person --------------------------------------------------------

it('activates tickets as the chosen sales person\'s sales, without touching any QR', function () {
    $before = Ticket::query()->withoutGlobalScopes()->orderBy('id')->get()->map(fn ($t) => [$this->tokenFor($t), $this->tokenFor($t, TicketToken::FORMAT_VERIFY), ManualCode::for($t->id, $t->token_version)])->all();
    $first = $this->offlineTicket($this->event);
    $body = ['action' => 'activate', 'seller_id' => ($this->memberId)($this->seller), 'serial_from' => $first->serial, 'serial_to' => $first->serial + 2];

    ($this->bulk)($body, 'preview')->assertOk()->assertJsonPath('data.will_change', 3)->assertJsonPath('data.seller', $this->seller->name);
    ($this->bulk)($body)->assertOk()->assertJsonPath('data.changed', 3);

    $t = $first->fresh();
    expect($t->status->value)->toBe('active')->and($t->sold_by_user_id)->toBe($this->seller->id)->and($t->sale_amount_paisa)->toBe(100000)
        ->and($t->sold_at)->not->toBeNull()->and($t->activated_by)->toBe($this->owner->id)->and($t->holder_phone_hash)->toBeNull();
    $this->bearer($this->sellerToken)->getJson('/api/v1/seller/my-sales')->assertOk()->assertJsonPath('count', 3)->assertJsonPath('amount.paisa', 300000);
    $this->panel($this->owner, $this->org->id)->getJson("/api/v1/organizer/events/{$this->event->id}/reports")
        ->assertJsonPath('by_seller.0.name', $this->seller->name)->assertJsonPath('offline.collected.paisa', 300000);
    expect(AuditLog::query()->where('action', 'like', '%bulk%')->latest('id')->first()->after['seller'])->toBe($this->seller->name);

    $after = Ticket::query()->withoutGlobalScopes()->orderBy('id')->get()->map(fn ($t) => [$this->tokenFor($t), $this->tokenFor($t, TicketToken::FORMAT_VERIFY), ManualCode::for($t->id, $t->token_version)])->all();
    expect($after)->toBe($before);
});

it('keeps today\'s behaviour when the organizer is chosen', function () {
    $t = $this->offlineTicket($this->event);
    ($this->one)($t)->assertOk()->assertJsonPath('data.changed', 1)->assertJsonPath('data.seller', null);
    expect($t->fresh()->status->value)->toBe('active')->and($t->fresh()->sold_by_user_id)->toBeNull()->and($t->fresh()->sold_at)->toBeNull();
});

it('takes back only the chosen sales person\'s tickets', function () {
    [$mine, $others] = [$this->offlineTicket($this->event), $this->offlineTicket($this->event, 1)];
    $id = ($this->memberId)($this->seller);
    ($this->one)($mine, 'activate', ['seller_id' => $id]);
    ($this->one)($others);
    ($this->bulk)(['action' => 'deactivate', 'seller_id' => $id])->assertOk()->assertJsonPath('data.changed', 1);
    expect($mine->fresh()->status->value)->toBe('inactive')->and($mine->fresh()->sold_by_user_id)->toBeNull()->and($mine->fresh()->sold_at)->toBeNull()
        ->and($others->fresh()->status->value)->toBe('active');
    $this->bearer($this->sellerToken)->getJson('/api/v1/seller/my-sales')->assertJsonPath('count', 0);
});

it('keeps a known customer through a mistaken deactivation, and drops them when sold again', function () {
    $t = $this->offlineTicket($this->event);
    app(ActivationService::class)->activate($this->seller, $this->device, $t->id, ['buyer_phone' => '01712345678', 'sale_method' => 'cash'], null);
    ($this->one)($t, 'deactivate');
    ($this->one)($t);
    expect($t->fresh()->holder_phone_masked)->toBe('017*****678')->and($t->fresh()->sold_by_user_id)->toBe($this->seller->id);
    ($this->one)($t, 'deactivate');
    ($this->one)($t, 'activate', ['seller_id' => ($this->memberId)($this->owner)]);
    expect($t->fresh()->holder_phone_hash)->toBeNull()->and($t->fresh()->holder_phone_masked)->toBeNull()->and($t->fresh()->sold_by_user_id)->toBe($this->owner->id);
});

it('makes an invitation free for the sales person too', function () {
    $type = $this->event->ticketTypes()->first();
    $this->event->forceFill(['settings' => ['price_display' => [$type->id => 'invitation']]])->save();
    $t = $this->offlineTicket($this->event);
    ($this->one)($t, 'activate', ['seller_id' => ($this->memberId)($this->seller)])->assertOk();
    expect($t->fresh()->sale_amount_paisa)->toBe(0)->and($t->fresh()->payment_status)->toBe('complimentary');
});

it('refuses gate staff, people who left and people of another organizer', function () {
    [$gate] = $this->staff($this->org, $this->event, 'gate_staff', $this->gate($this->event));
    [$otherOrg, $stranger] = $this->organization();
    $left = $this->user();
    $this->member($this->org, $left, 'seller')->forceFill(['is_active' => false])->save();
    foreach ([($this->memberId)($gate), ($this->memberId)($stranger, $otherOrg), ($this->memberId)($left), 999999] as $id) {
        $this->assertError(($this->bulk)(['action' => 'activate', 'seller_id' => $id]), 422, 'SELLER_NOT_FOUND');
    }
    expect(Ticket::query()->withoutGlobalScopes()->where('status', 'active')->where('channel', 'offline')->count())->toBe(0);
});

it('lets platform admins do the same, also for a large queued change', function (string $role) {
    $admin = $this->admin($role);
    $t = $this->offlineTicket($this->event);
    $id = ($this->memberId)($this->seller);
    ($this->bulk)(['action' => 'activate', 'seller_id' => $id, 'serial_from' => $t->serial, 'serial_to' => $t->serial], 'apply', $admin)->assertOk()->assertJsonPath('data.changed', 1);
    (new BulkStatusJob($this->event->id, ['seller_id' => $id], 'activate', $admin->id))->handle(app(TicketOperations::class));
    expect(Ticket::query()->withoutGlobalScopes()->where('sold_by_user_id', $this->seller->id)->where('status', 'active')->count())->toBe(10);
})->with(['super_admin', 'manager']);

// ---- The phone question on the ticket page -----------------------------------------------------

it('asks once per device for a ticket activated without a number', function () {
    $t = $this->offlineTicket($this->event);
    ($this->one)($t, 'activate', ['seller_id' => ($this->memberId)($this->seller)]);
    $tk = $this->tokenFor($t);

    $r = ($this->page)($tk)->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.asks_phone', true)->assertJsonPath('data.sold_via', null);
    expect($r->getContent())->not->toContain($this->seller->name);
    ($this->give)($tk, '01712345678', $this->a)->assertOk()->assertJsonPath('data.asks_phone', false)->assertJsonPath('data.sold_via.name', $this->seller->name);
    ($this->page)($tk, $this->a)->assertJsonPath('data.asks_phone', false)->assertJsonPath('data.sold_via.name', $this->seller->name);
    ($this->page)($this->tokenFor($t, TicketToken::FORMAT_VERIFY), $this->a, 'verify-v')->assertJsonPath('data.asks_phone', false);
    ($this->page)($tk, $this->b)->assertJsonPath('data.asks_phone', true);
    ($this->page)($tk)->assertJsonPath('data.asks_phone', true);
    expect(VerifyView::query()->where('ticket_id', $t->id)->count())->toBe(5); // giving a number is not a scan
});

it('never asks when the customer is known, the ticket is not active, or it was bought online', function () {
    $sold = $this->offlineTicket($this->event);
    app(ActivationService::class)->activate($this->seller, $this->device, $sold->id, ['buyer_phone' => '01712345678', 'sale_method' => 'cash'], null);
    $inactive = $this->offlineTicket($this->event, 1);
    $used = $this->setStatus($this->offlineTicket($this->event, 2), 'used', ['used_at' => now()]);
    $online = $this->setStatus($this->onlineTicket($this->event), 'active');
    foreach ([$sold, $inactive, $used, $online] as $t) {
        ($this->page)($this->tokenFor($t))->assertJsonPath('data.asks_phone', false);
        ($this->give)($this->tokenFor($t), '01811111111', $this->a)->assertOk();
    }
    expect(TicketLead::query()->count())->toBe(0);
});

it('asks when the seller used their own number', function () {
    $t = $this->offlineTicket($this->event);
    app(ActivationService::class)->activate($this->seller, $this->device, $t->id, ['buyer_phone' => $this->seller->phone, 'sale_method' => 'cash'], null);
    ($this->page)($this->tokenFor($t))->assertJsonPath('data.asks_phone', true);
});

it('keeps the history and never changes the ticket or its entry', function () {
    $t = $this->offlineTicket($this->event);
    ($this->one)($t);
    $before = DB::table('tickets')->where('id', $t->id)->first();
    $tk = $this->tokenFor($t);
    ($this->give)($tk, '01712345678', $this->a);
    ($this->give)($tk, '+880 1712-345678', $this->a); // same phone, same device: one row
    ($this->give)($tk, '01898765432', $this->b);
    expect(DB::table('tickets')->where('id', $t->id)->first())->toEqual($before)->and(TicketLead::query()->count())->toBe(2);
    $raw = json_encode(DB::table('fraud_flags')->get());
    expect($raw)->not->toContain('1712345678')->not->toContain($this->a);

    $url = "/api/v1/organizer/events/{$this->event->id}/leads";
    $this->panel($this->owner, $this->org->id)->getJson($url)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.phones', 2)
        ->assertJsonPath('data.0.history.0.phone', '017*****678')->assertJsonPath('data.0.history.0.device', 1)
        ->assertJsonPath('data.0.history.1.phone', '018*****432')->assertJsonPath('data.0.history.1.device', 2);
    $this->getJson($url.'?q=01898765432')->assertJsonPath('meta.total', 1);
    $this->getJson($url.'?q='.$t->serial)->assertJsonPath('meta.total', 1);
    $this->getJson($url.'?q=01555555555')->assertJsonPath('meta.total', 0);
    // Not an alert, and part of the ticket's own timeline.
    expect(FraudFlag::query()->whereNull('resolved_at')->count())->toBe(0);
    expect(collect($this->getJson("/api/v1/organizer/events/{$this->event->id}/tickets/{$t->id}")->json('data.timeline'))->where('type', 'customer_number'))->toHaveCount(2);

    // The gate lets it in like any other active ticket.
    [, $gateToken] = $this->staff($this->org, $this->event, 'gate_staff', $gate = $this->gate($this->event));
    $session = $this->bearer($gateToken)->postJson('/api/v1/gate/scan', ['token' => $tk, 'gate_id' => $gate->id])->assertOk()->assertJsonPath('result', 'valid_pending')->json('scan_session_id');
    $this->postJson('/api/v1/gate/approve', ['scan_session_id' => $session])->assertOk()->assertJsonPath('result', 'approved');
});

it('shows full numbers only to the owner or an admin after a password check, and logs it', function () {
    $t = $this->offlineTicket($this->event);
    ($this->one)($t);
    ($this->give)($this->tokenFor($t), '01712345678', $this->a);
    $url = "/api/v1/organizer/events/{$this->event->id}/leads";
    $manager = $this->user([], true);
    $this->member($this->org, $manager, 'manager');

    $this->panel($manager, $this->org->id)->getJson($url)->assertOk();
    $this->getJson($url.'?full_phones=1')->assertStatus(403);
    $this->getJson($url.'/export?full_phones=1')->assertStatus(403);
    $this->panel($this->owner, $this->org->id, false)->getJson($url.'?full_phones=1')->assertStatus(423);
    foreach ([$this->owner, $this->admin(), $this->admin('manager')] as $who) {
        $this->panel($who, $this->org->id)->getJson($url.'?full_phones=1')->assertOk()->assertJsonPath('data.0.history.0.phone', '01712345678');
        expect($this->get($url.'/export?full_phones=1')->assertOk()->streamedContent())->toContain('01712345678');
    }
    expect($this->get($url.'/export')->streamedContent())->toContain('017*****678')->not->toContain('01712345678');
    expect(AuditLog::query()->where('action', 'leads.view')->count())->toBe(3);
    $this->panel($this->admin())->getJson('/api/v1/admin/leads')->assertOk()->assertJsonPath('data.0.event_id', $this->event->id)->assertJsonPath('data.0.phones', 1);
    $this->panel($this->owner, $this->org->id)->getJson('/api/v1/admin/leads')->assertStatus(403);
});

it('refuses a wrong number and answers a wrong ticket with the generic 404', function () {
    $t = $this->offlineTicket($this->event);
    ($this->one)($t);
    $tk = $this->tokenFor($t);
    $this->assertError(($this->give)($tk, '12345', $this->a), 422, 'INVALID_PHONE');
    ($this->give)('nonsense', '01712345678', $this->a)->assertStatus(404)->assertJsonPath('error.code', 'TICKET_INVALID');
    ($this->give)($tk, '01712345678', $this->a, 'verify-v')->assertStatus(404); // wrong QR kind for this address
    Ticket::query()->withoutGlobalScopes()->whereKey($t->id)->increment('token_version');
    ($this->give)($tk, '01712345678', $this->a)->assertStatus(404);
    expect(TicketLead::query()->count())->toBe(0);
});
