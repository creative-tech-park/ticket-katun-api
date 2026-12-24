<?php

use App\Models\OrganizationMember;
use App\Models\SellerRange;
use App\Models\Ticket;
use App\Models\User;
use App\Support\EventView;
use App\Support\TicketToken;

beforeEach(function () {
    [$this->org, $this->owner] = $this->organization();
    $this->event = $this->event($this->org, [[100000, 20, 10]]);
    $this->type = $this->event->ticketTypes()->first();
});

it('lets the organizer put two gatemen on the same gate, and both can scan', function () {
    $gate = $this->gate($this->event, [$this->type->id], 'Gate 1');
    $members = [];
    foreach (['01711000001', '01711000002'] as $i => $phone) {
        $this->panel($this->owner, $this->org->id)->postJson('/api/v1/organizer/members', [
            'name' => 'Gateman '.($i + 1), 'phone' => $phone, 'role' => 'gate_staff', 'password' => 'secret12',
        ])->assertCreated();
        $members[] = OrganizationMember::query()->latest('id')->first();
    }
    foreach ($members as $m) {
        $this->panel($this->owner, $this->org->id)->postJson("/api/v1/organizer/events/{$this->event->id}/staff", [
            'organization_member_id' => $m->id, 'role' => 'gate_staff', 'gate_id' => $gate->id,
        ])->assertCreated();
    }
    $this->panel($this->owner, $this->org->id)->getJson("/api/v1/organizer/events/{$this->event->id}/staff")
        ->assertOk()->assertJsonCount(2, 'assignments');

    $tickets = Ticket::query()->where('event_id', $this->event->id)->where('channel', 'offline')->orderBy('serial')->take(2)->get();
    foreach ($members as $i => $m) {
        $ticket = $this->setStatus($tickets[$i], 'active');
        [$token] = $this->deviceToken(User::query()->findOrFail($m->user_id), $m, 'gate');
        $this->bearer($token)->getJson('/api/v1/gate/me')->assertOk()->assertJsonCount(1, 'events');
        $this->bearer($token)->postJson('/api/v1/gate/scan', ['token' => $this->tokenFor($ticket), 'gate_id' => $gate->id])
            ->assertOk()->assertJsonPath('result', 'valid_pending');
    }
});

it('creates ticket types for online, offline (printed) or both', function () {
    $as = fn (array $extra) => $this->panel($this->owner, $this->org->id)->postJson("/api/v1/organizer/events/{$this->event->id}/ticket-types", array_merge([
        'name_bn' => 'টিকিট', 'name_en' => 'Ticket', 'price_paisa' => 50000, 'quantity' => 100,
    ], $extra))->assertCreated()->json('data.id');
    $alloc = fn (int $id) => $this->event->ticketTypes()->with('allocations')->findOrFail($id);

    $online = $as(['channel' => 'online']);
    $offline = $as(['channel' => 'offline', 'name_en' => 'Counter']);
    $both = $as(['channel' => 'both', 'online_quantity' => 30, 'name_en' => 'Mixed']);
    expect([$alloc($online)->allocation('online'), $alloc($online)->allocation('offline')])->toBe([100, 0])
        ->and([$alloc($offline)->allocation('online'), $alloc($offline)->allocation('offline')])->toBe([0, 100])
        ->and([$alloc($both)->allocation('online'), $alloc($both)->allocation('offline')])->toBe([30, 70]);

    // "Both" needs a split that leaves something for each side.
    $this->panel($this->owner, $this->org->id)->postJson("/api/v1/organizer/events/{$this->event->id}/ticket-types", [
        'name_bn' => 'x', 'name_en' => 'x', 'price_paisa' => 100, 'quantity' => 10, 'channel' => 'both', 'online_quantity' => 10,
    ])->assertStatus(422);

    // Switching an existing type to printed-only moves its whole quantity offline.
    $this->panel($this->owner, $this->org->id)->putJson("/api/v1/organizer/events/{$this->event->id}/ticket-types/{$online}", [
        'name_bn' => 'টিকিট', 'name_en' => 'Ticket', 'price_paisa' => 50000, 'quantity' => 100, 'channel' => 'offline',
    ])->assertOk();
    expect($alloc($online)->allocation('offline'))->toBe(100);

    // A printed-only type is not offered to online buyers.
    $names = collect(EventView::detail($this->event->fresh())['ticket_types'])->pluck('name_en');
    expect($names)->not->toContain('Counter')->toContain('Mixed');
});

it('refuses to move a ticket type online share below the tickets already made', function () {
    $sold = Ticket::query()->where('ticket_type_id', $this->type->id)->where('channel', 'online')->count();
    expect($sold)->toBeGreaterThan(0);
    $this->assertError($this->panel($this->owner, $this->org->id)->putJson("/api/v1/organizer/events/{$this->event->id}/ticket-types/{$this->type->id}", [
        'name_bn' => 'টিকিট', 'name_en' => 'Ticket', 'price_paisa' => 100000, 'quantity' => 30, 'channel' => 'offline',
    ]), 422, 'ALLOCATION_BELOW_TICKETS');
});

it('lets a seller scan either QR of a printed ticket, while the gate accepts only the Entry QR', function () {
    [$seller, $sellToken] = $this->staff($this->org, $this->event, 'seller');
    $ticket = $this->offlineTicket($this->event);
    $member = OrganizationMember::query()->where('user_id', $seller->id)->first();
    SellerRange::create(['event_id' => $this->event->id, 'organization_member_id' => $member->id, 'serial_from' => 1, 'serial_to' => 100000]);

    $verifyUrl = config('ticketkatun.public_base_url').'/v/'.$this->tokenFor($ticket, TicketToken::FORMAT_VERIFY);
    $this->bearer($sellToken)->postJson('/api/v1/seller/scan', ['token' => $verifyUrl])
        ->assertOk()->assertJsonPath('result', 'can_activate')->assertJsonPath('ticket.id', $ticket->id);
    $this->bearer($sellToken)->postJson('/api/v1/seller/scan', ['token' => $this->tokenFor($ticket)])
        ->assertOk()->assertJsonPath('result', 'can_activate');

    // At the gate the public Verify QR is never an entry pass, but staff are told which QR to scan.
    $gate = $this->gate($this->event);
    [, $gateToken] = $this->staff($this->org, $this->event, 'gate_staff', $gate);
    $active = $this->setStatus($ticket, 'active');
    $this->bearer($gateToken)->postJson('/api/v1/gate/scan', ['token' => $verifyUrl, 'gate_id' => $gate->id])
        ->assertOk()->assertJsonPath('result', 'verify_qr')->assertJsonMissingPath('ticket');
    expect($active->fresh()->status->value)->toBe('active');

    // A forged token is still a fake for both.
    $this->bearer($sellToken)->postJson('/api/v1/seller/scan', ['token' => str_repeat('A', 120)])->assertOk()->assertJsonPath('color', 'red');
});

it('explains instead of failing when a new team member reuses an e-mail', function () {
    $this->panel($this->owner, $this->org->id)->postJson('/api/v1/organizer/members', [
        'name' => 'Gateman 1', 'phone' => '01711000011', 'email' => 'gate@example.com', 'role' => 'gate_staff', 'password' => 'secret12',
    ])->assertCreated();
    $r = $this->panel($this->owner, $this->org->id)->postJson('/api/v1/organizer/members', [
        'name' => 'Gateman 2', 'phone' => '01711000012', 'email' => 'gate@example.com', 'role' => 'gate_staff', 'password' => 'secret12',
    ]);
    expect($r->status())->toBe(422);
});
