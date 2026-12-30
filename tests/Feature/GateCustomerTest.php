<?php

use App\Models\AuditLog;
use App\Models\ScanSession;
use App\Models\Ticket;
use App\Models\TicketLead;
use App\Services\ActivationService;
use App\Services\TicketLeads;
use App\Services\TicketOperations;
use App\Support\ManualCode;
use App\Support\TicketToken;
use Illuminate\Support\Facades\DB;

/** Phone numbers at the gate: checking the customer's, adding a missing one, numbers from the ticket page. */
beforeEach(function () {
    [$this->org, $this->owner] = $this->organization();
    $this->event = $this->event($this->org);
    $this->gate = $this->gate($this->event);
    [$this->seller, , $this->sellerDevice] = $this->staff($this->org, $this->event, 'seller');
    [$this->staffUser, $this->token, $this->device] = $this->staff($this->org, $this->event, 'gate_staff');
    $this->scan = fn (Ticket $t, ?string $token = null) => $this->bearer($token ?? $this->token)->postJson('/api/v1/gate/scan', ['token' => $this->tokenFor($t), 'gate_id' => $this->gate->id])->assertOk();
    $this->check = fn (string $proof, string $phone, ?string $token = null) => $this->bearer($token ?? $this->token)->postJson('/api/v1/gate/phone-check', ['phone_check' => $proof, 'phone' => $phone]);
    $this->add = fn (string $proof, string $phone, ?string $token = null) => $this->bearer($token ?? $this->token)->postJson('/api/v1/gate/customer', ['phone_check' => $proof, 'phone' => $phone]);
    $this->approve = fn (string $session, ?string $token = null) => $this->bearer($token ?? $this->token)->postJson('/api/v1/gate/approve', ['scan_session_id' => $session]);
    /** Activated in bulk without a customer number, as the organizer or as the sales person. */
    $this->bulk = function (int $skip = 0, bool $seller = true): Ticket {
        $t = $this->offlineTicket($this->event, $skip);
        $scope = ['serial_from' => $t->serial, 'serial_to' => $t->serial];
        if ($seller) {
            $scope['seller_id'] = DB::table('organization_members')->where('user_id', $this->seller->id)->value('id');
        }
        app(TicketOperations::class)->bulk($this->event, $scope, 'activate', $this->owner);

        return $t->fresh();
    };
    $this->sold = function (string $phone = '01712345678', int $skip = 0): Ticket {
        $t = $this->offlineTicket($this->event, $skip);
        app(ActivationService::class)->activate($this->seller, $this->sellerDevice, $t->id, ['buyer_phone' => $phone, 'sale_method' => 'cash'], null);

        return $t->fresh();
    };
    $this->lead = fn (Ticket $t, string $phone, string $device = 'd1') => app(TicketLeads::class)->store($t, $phone, $device, '10.0.0.1');
});

// ---- 1. The full number ------------------------------------------------------------------------

it('checks the full 11 digit number of a known customer, and entry never depends on it', function () {
    $t = ($this->sold)();
    $r = ($this->scan)($t)->assertJsonPath('result', 'valid_pending')->assertJsonPath('customer.known', true)->assertJsonPath('customer.numbers', ['017*****678']);
    expect($r->getContent())->not->toContain('12345678');
    $proof = $r->json('customer.proof');

    ($this->check)($proof, '01712345678')->assertOk()->assertJsonPath('match', true)->assertJsonPath('number', '017*****678');
    ($this->check)($proof, '+880 1712-345678')->assertJsonPath('match', true);
    $wrong = ($this->check)($proof, '01799999678')->assertOk()->assertExactJson(['match' => false]);
    expect($wrong->getContent())->not->toContain('017');
    // A number that cannot exist is a typing mistake, not one of the 5 tries.
    for ($i = 0; $i < 6; $i++) {
        $this->assertError(($this->check)($proof, '0171234'), 422, 'INVALID_PHONE');
    }
    ($this->check)($proof, '01712345678')->assertJsonPath('match', true);
    ($this->check)($proof, '01712345679')->assertJsonPath('match', false);
    $this->assertError(($this->check)($proof, '01712345678'), 429, 'PHONE_CHECK_LOCKED');
    // A known customer is never replaced from the gate.
    $this->assertError(($this->add)($proof, '01898765432'), 409, 'CUSTOMER_KNOWN');

    ($this->approve)($r->json('scan_session_id'))->assertJsonPath('result', 'approved');
    expect($t->fresh()->holder_phone)->toBe('01712345678');
});

it('checks online tickets too and leaves a ticket without any number alone', function () {
    $online = $this->setStatus($this->onlineTicket($this->event), 'active', ['sold_at' => now(), 'holder_phone' => encrypt('01912345001', false), 'holder_phone_hash' => 'h', 'holder_phone_masked' => '019*****001']);
    ($this->check)(($this->scan)($online)->json('customer.proof'), '01912345001')->assertJsonPath('match', true);

    $none = Ticket::query()->withoutGlobalScopes()->where('event_id', $this->event->id)->where('channel', 'online')->where('status', 'available')->first();
    $none = $this->setStatus($none, 'active', ['sold_at' => now()]);
    ($this->scan)($none)->assertJsonPath('result', 'valid_pending')->assertJsonMissingPath('customer')->assertJsonMissingPath('phone_check');
});

it('still answers a scanner app that only knows the 5 hidden digits', function () {
    $proof = ($this->scan)(($this->sold)())->json('phone_check');
    $this->bearer($this->token)->postJson('/api/v1/gate/phone-check', ['phone_check' => $proof, 'digits' => '12345'])->assertOk()->assertJsonPath('match', true);
    $this->bearer($this->token)->postJson('/api/v1/gate/phone-check', ['phone_check' => $proof, 'digits' => '54321'])->assertOk()->assertJsonPath('match', false);
    $this->bearer($this->token)->postJson('/api/v1/gate/phone-check', ['phone_check' => $proof])->assertStatus(422);
});

// ---- 2. Adding a missing number ----------------------------------------------------------------

it('saves the customer on a ticket activated without a number, then shows it to the next copy', function () {
    $t = ($this->bulk)();
    $before = [$this->tokenFor($t), $this->tokenFor($t, TicketToken::FORMAT_VERIFY), ManualCode::for($t->id, $t->token_version)];
    $row = (array) DB::table('tickets')->where('id', $t->id)->first();

    $r = ($this->scan)($t)->assertJsonPath('result', 'valid_pending')->assertJsonPath('customer.known', false)->assertJsonPath('customer.numbers', [])
        ->assertJsonPath('ticket.holder_phone_masked', null)->assertJsonMissingPath('phone_check');
    $this->assertError(($this->add)($r->json('customer.proof'), '12345'), 422, 'INVALID_PHONE');
    ($this->add)($r->json('customer.proof'), '01712345678')->assertOk()->assertExactJson(['saved' => true, 'number' => '017*****678']);
    $this->assertError(($this->add)($r->json('customer.proof'), '01898765432'), 409, 'CUSTOMER_KNOWN');

    // Only the customer's number changed: not the QR, the code, the sale or the status.
    $after = (array) DB::table('tickets')->where('id', $t->id)->first();
    expect(array_keys(array_diff_assoc($after, $row)))->toEqualCanonicalizing(array_values(array_filter(['holder_phone', 'holder_phone_hash', 'holder_phone_masked', $after['updated_at'] !== $row['updated_at'] ? 'updated_at' : null])))
        ->and($t->fresh()->holder_phone)->toBe('01712345678')
        ->and([$this->tokenFor($t), $this->tokenFor($t, TicketToken::FORMAT_VERIFY), ManualCode::for($t->id, $t->fresh()->token_version)])->toBe($before);

    ($this->approve)($r->json('scan_session_id'))->assertJsonPath('result', 'approved')->assertJsonPath('ticket.holder_phone_masked', '017*****678');

    // The copy: who entered, who sold it, where, when and on which phone.
    $copy = ($this->scan)($t)->assertJsonPath('result', 'already_used')->assertJsonPath('ticket.holder_phone_masked', '017*****678')
        ->assertJsonPath('customer.known', true)->assertJsonMissingPath('customer.proof')
        ->assertJsonPath('ticket.sold_via.name', $this->seller->name)->assertJsonPath('ticket.used_gate', 'Gate 1')->assertJsonPath('ticket.used_device', 'Test phone');
    expect($copy->json('ticket.used_at'))->not->toBeNull()->and($copy->json('ticket.activated_at'))->not->toBeNull()
        ->and($copy->getContent())->not->toContain('12345678');

    // The organizer finds the customer, and the ticket's history says where the number came from.
    $url = "/api/v1/organizer/events/{$this->event->id}/tickets";
    $this->panel($this->owner, $this->org->id)->getJson($url.'?phone=01712345678')->assertJsonPath('data.0.id', $t->id);
    expect(collect($this->getJson($url.'/'.$t->id)->json('data.timeline'))->firstWhere('type', 'gate.customer_added')['detail']['by'])->toBe('017*****678');
    expect(json_encode(AuditLog::query()->get()))->not->toContain('1712345678');
});

it('enters fine without a number, and names the organizer when nobody sold it', function () {
    $t = ($this->bulk)(0, false);
    ($this->approve)(($this->scan)($t)->json('scan_session_id'))->assertJsonPath('result', 'approved');
    ($this->scan)($t)->assertJsonPath('result', 'already_used')->assertJsonPath('ticket.sold_via.type', 'organizer')->assertJsonPath('customer.numbers', []);
    expect($t->fresh()->holder_phone_hash)->toBeNull();
});

it('treats the seller\'s own number as no customer', function () {
    $t = ($this->sold)($this->seller->phone);
    $r = ($this->scan)($t)->assertJsonPath('customer.known', false)->assertJsonPath('ticket.holder_phone_masked', null);
    ($this->add)($r->json('customer.proof'), '01712345678')->assertOk();
    expect($t->fresh()->holder_phone)->toBe('01712345678')->and($t->fresh()->sold_by_user_id)->toBe($this->seller->id);
});

it('never overwrites a number somebody else saved in the meantime', function () {
    [, $token2] = $this->staff($this->org, $this->event, 'gate_staff');
    $t = ($this->bulk)();
    [$p1, $p2] = [($this->scan)($t)->json('customer.proof'), ($this->scan)($t, $token2)->json('customer.proof')];
    ($this->add)($p1, '01712345678')->assertOk();
    $this->assertError(($this->add)($p2, '01898765432', $token2), 409, 'CUSTOMER_KNOWN');
    // The same when the number arrives after this process read the ticket.
    $other = ($this->bulk)(1);
    DB::table('tickets')->where('id', $other->id)->update(['holder_phone_hash' => 'set-meanwhile']);
    expect(app(TicketLeads::class)->assign($other, '01898765432', 'typed'))->toBeFalse()->and($t->fresh()->holder_phone)->toBe('01712345678');
});

it('accepts a number only from the device that just scanned the ticket', function () {
    [, $token2] = $this->staff($this->org, $this->event, 'gate_staff');
    [, $sellerToken] = $this->staff($this->org, $this->event, 'seller');
    $t = ($this->bulk)();
    $proof = ($this->scan)($t)->json('customer.proof');
    $this->assertError(($this->add)('forged', '01712345678'), 422, 'PHONE_CHECK_EXPIRED');
    $this->assertError(($this->add)($proof, '01712345678', $token2), 422, 'PHONE_CHECK_EXPIRED');
    ($this->add)($proof, '01712345678', $sellerToken)->assertStatus(403);
    $this->travel(181)->seconds();
    $this->assertError(($this->add)($proof, '01712345678'), 422, 'PHONE_CHECK_EXPIRED');
    expect($t->fresh()->holder_phone_hash)->toBeNull();
});

it('keeps the scan open while staff type, but not a scan that was already handled', function () {
    $t = ($this->bulk)();
    $r = ($this->scan)($t);
    $this->travel(75)->seconds(); // asking the guest and typing took longer than the scan's minute
    ($this->add)($r->json('customer.proof'), '01712345678')->assertOk();
    ($this->approve)($r->json('scan_session_id'))->assertJsonPath('result', 'approved');
    $done = ScanSession::query()->findOrFail($r->json('scan_session_id'));
    ($this->check)($r->json('customer.proof'), '01712345678')->assertJsonPath('match', true);
    expect($done->fresh()->expires_at->eq($done->expires_at))->toBeTrue();
    $this->assertError(($this->approve)($r->json('scan_session_id')), 409, 'SCAN_SESSION_CONSUMED');
});

it('can add the number after an automatic approval', function () {
    $this->event->forceFill(['settings' => ['require_approve_tap' => false]])->save();
    $t = ($this->bulk)();
    $r = ($this->scan)($t)->assertJsonPath('result', 'approved');
    ($this->add)($r->json('customer.proof'), '01712345678')->assertOk();
    $lead = ($this->bulk)(1);
    ($this->lead)($lead, '01898765432');
    ($this->check)(($this->scan)($lead)->assertJsonPath('result', 'approved')->json('customer.proof'), '01898765432')->assertJsonPath('match', true);
    expect($t->fresh()->holder_phone)->toBe('01712345678')->and($lead->fresh()->holder_phone)->toBe('01898765432');
});

// ---- 3. Numbers typed on the ticket page -------------------------------------------------------

it('shows up to 3 different page numbers masked and checks against all of them', function () {
    $t = ($this->bulk)();
    foreach (['01711111001', '01822222002', '01822222002', '01933333003', '01544444004'] as $i => $phone) {
        ($this->lead)($t, $phone, 'device-'.$i);
    }
    $r = ($this->scan)($t)->assertJsonPath('customer.known', false)->assertJsonPath('customer.numbers', ['017*****001', '018*****002', '019*****003'])->assertJsonPath('customer.more', 1);
    expect($r->getContent())->not->toContain('11111001');
    ($this->check)($r->json('customer.proof'), '01655555005')->assertExactJson(['match' => false]);
    ($this->check)($r->json('customer.proof'), '01544444004')->assertExactJson(['match' => true, 'number' => '015*****004']);
});

it('makes a verified page number the customer only when the guest is let in', function () {
    $t = ($this->bulk)();
    ($this->lead)($t, '01711111001');
    $r = ($this->scan)($t)->assertJsonPath('customer.numbers', ['017*****001']);
    ($this->check)($r->json('customer.proof'), '01711111001')->assertJsonPath('match', true);
    expect($t->fresh()->holder_phone_hash)->toBeNull();

    // Turned away; the next scan starts from nothing and enters without a check.
    $again = ($this->scan)($t);
    ($this->approve)($again->json('scan_session_id'))->assertJsonPath('result', 'approved')->assertJsonPath('customer.known', false);
    expect($t->fresh()->holder_phone_hash)->toBeNull();

    $u = ($this->bulk)(1);
    ($this->lead)($u, '01822222002');
    $r = ($this->scan)($u);
    ($this->check)($r->json('customer.proof'), '01822222002')->assertJsonPath('match', true);
    ($this->approve)($r->json('scan_session_id'))->assertJsonPath('result', 'approved')->assertJsonPath('ticket.holder_phone_masked', '018*****002');
    expect($u->fresh()->holder_phone)->toBe('01822222002')->and(TicketLead::query()->where('ticket_id', $u->id)->count())->toBe(1);
});

it('lets staff save the real number when it is not one from the page', function () {
    $t = ($this->bulk)();
    ($this->lead)($t, '01711111001');
    $proof = ($this->scan)($t)->json('customer.proof');
    ($this->check)($proof, '01898765432')->assertJsonPath('match', false);
    ($this->add)($proof, '01898765432')->assertOk();
    expect($t->fresh()->holder_phone)->toBe('01898765432');
});

it('finds a ticket by the last 4 digits of the customer\'s phone', function () {
    $t = ($this->sold)('01712345678');
    ($this->sold)('01712349678', 1); // same last 3 digits
    $url = "/api/v1/organizer/events/{$this->event->id}/tickets?phone_last4=";
    $this->panel($this->owner, $this->org->id)->getJson($url.'5678')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $t->id);
    $this->getJson($url.'0678')->assertJsonPath('meta.total', 0);
});
