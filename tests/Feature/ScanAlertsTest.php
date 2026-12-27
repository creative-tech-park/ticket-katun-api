<?php

use App\Models\FraudFlag;
use App\Models\ScanLog;
use App\Models\Ticket;
use App\Models\VerifyView;
use App\Services\TicketOperations;
use App\Support\TicketToken;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    [$this->org, $this->owner] = $this->organization();
    $this->event = $this->event($this->org);
    /** Open a ticket page the way a phone camera does. */
    $this->camera = function (string $token, int $times = 1, string $ip = '203.0.113.1', string $phone = 'Phone A', string $path = 'verify') {
        for ($i = 0; $i < $times; $i++) {
            $r = $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeader('User-Agent', $phone)->getJson("/api/v1/public/{$path}/{$token}");
        }

        return $r;
    };
    $this->list = fn () => $this->panel($this->owner, $this->org->id)->getJson("/api/v1/organizer/events/{$this->event->id}/scan-alerts");
});

it('lists online and printed tickets from 3 scans, most scanned first', function () {
    $two = $this->offlineTicket($this->event);
    $three = $this->offlineTicket($this->event, 1);
    $five = $this->onlineTicket($this->event);
    ($this->camera)($this->tokenFor($two), 2);
    ($this->camera)($this->tokenFor($three), 2);
    ($this->camera)($this->tokenFor($three, TicketToken::FORMAT_VERIFY), 1, path: 'verify-v'); // the other QR of a dual ticket counts too
    ($this->camera)($this->tokenFor($five), 5);

    ($this->list)()->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('min_scans', 3)
        ->assertJsonPath('data.0.id', $five->id)->assertJsonPath('data.0.scans', 5)->assertJsonPath('data.0.channel', 'online')
        ->assertJsonPath('data.0.suspicious', false) // one phone, one network
        ->assertJsonPath('data.1.id', $three->id)->assertJsonPath('data.1.scans', 3)->assertJsonPath('data.1.channel', 'offline')->assertJsonPath('data.1.old_scans', 0);
});

it('marks a ticket suspicious when many different phones scan it', function () {
    $tk = $this->tokenFor($this->offlineTicket($this->event));
    ($this->camera)($tk, 3, '203.0.113.1', 'Phone A');
    ($this->camera)($tk, 1, '203.0.113.2', 'Phone B');
    ($this->list)()->assertJsonPath('data.0.suspicious', false);
    ($this->camera)($tk, 1, '203.0.113.3', 'Phone A');
    ($this->list)()->assertJsonPath('data.0.networks', 3)->assertJsonPath('data.0.devices', 2)->assertJsonPath('data.0.suspicious', true);
});

it('does not count chat link previews', function () {
    $tk = $this->tokenFor($this->offlineTicket($this->event));
    ($this->camera)($tk, 3, phone: 'facebookexternalhit/1.1')->assertOk();
    ($this->camera)($tk, 3, phone: 'WhatsApp/2.23.20.0');
    expect(VerifyView::query()->count())->toBe(0);
    // The browser inside the Facebook app is a real person.
    ($this->camera)($tk, 1, phone: 'Mozilla/5.0 (Linux; Android 14) [FBAN/EMA;FBLC/bn_IN]');
    expect(VerifyView::query()->count())->toBe(1);
});

it('leaves the list when reviewed and returns after 3 new scans', function () {
    $t = $this->offlineTicket($this->event);
    $tk = $this->tokenFor($t);
    ($this->camera)($tk, 4);
    $review = fn () => $this->panel($this->owner, $this->org->id)->postJson("/api/v1/organizer/events/{$this->event->id}/scan-alerts/{$t->id}/reviewed");
    $review()->assertOk();
    ($this->list)()->assertJsonPath('meta.total', 0);

    $this->travel(5)->seconds();
    ($this->camera)($tk, 2);
    ($this->list)()->assertJsonPath('meta.total', 0);
    ($this->camera)($tk, 1);
    ($this->list)()->assertJsonPath('data.0.scans', 3);

    $this->travel(5)->seconds();
    $review()->assertOk();
    ($this->list)()->assertJsonPath('meta.total', 0);
    expect(FraudFlag::query()->where('type', 'scan_reviewed')->count())->toBe(1);
    // A review is not an alert.
    $this->panel($this->owner, $this->org->id)->getJson('/api/v1/organizer/dashboard')->assertJsonCount(0, 'alerts')->assertJsonCount(0, 'scan_alerts');
    $this->panel($this->admin())->getJson('/api/v1/admin/fraud')->assertJsonCount(0, 'flags');
});

it('lists a replaced QR after 3 scans and still tells the visitor nothing', function () {
    $t = $this->setStatus($this->offlineTicket($this->event), 'active');
    $old = $this->tokenFor($t);
    ($this->camera)($old, 6);
    app(TicketOperations::class)->reissue($t, $this->owner, 'Lost paper');
    ($this->list)()->assertJsonPath('meta.total', 0); // the count starts again with the new QR

    $this->travel(5)->seconds();
    $generic = ['error' => ['code' => 'TICKET_INVALID', 'message' => 'This ticket is not valid.', 'details' => []]];
    ($this->camera)($old, 2)->assertStatus(404)->assertExactJson($generic);
    ($this->camera)($this->tokenFor($t), 2)->assertOk();
    ($this->list)()->assertJsonPath('meta.total', 0); // 2 old + 2 new: neither reached 3
    ($this->camera)($old, 1);
    ($this->list)()->assertJsonPath('data.0.scans', 5)->assertJsonPath('data.0.old_scans', 3)
        ->assertJsonPath('data.0.devices', 1) // same phone for both QR codes
        ->assertJsonPath('data.0.suspicious', true);
    // Made-up tokens never reach a ticket.
    $flipped = substr($old, 0, 60).($old[60] === 'A' ? 'B' : 'A').substr($old, 61);
    ($this->camera)($flipped, 3)->assertStatus(404)->assertExactJson($generic);
    expect(VerifyView::query()->where('user_agent_hash', 'like', 'old-qr:%')->count())->toBe(3)
        ->and(VerifyView::query()->whereRaw('CHAR_LENGTH(user_agent_hash) <> 64')->count())->toBe(0);
});

it('counts a replaced QR refused at the gate and shows normal gate scans separately', function () {
    $gate = $this->gate($this->event);
    [, $token] = $this->staff($this->org, $this->event, 'gate_staff', $gate);
    $t = $this->setStatus($this->offlineTicket($this->event), 'active');
    $old = $this->tokenFor($t);
    app(TicketOperations::class)->reissue($t, $this->owner, 'Lost paper');
    $this->travel(5)->seconds();
    for ($i = 0; $i < 3; $i++) {
        $r = $this->bearer($token)->postJson('/api/v1/gate/scan', ['gate_id' => $gate->id, 'token' => $old])->assertOk()->assertJsonPath('result', 'stale_token');
        expect($r->json())->not->toHaveKey('ticket');
    }
    ($this->list)()->assertJsonPath('data.0.id', $t->id)->assertJsonPath('data.0.old_scans', 3)->assertJsonPath('data.0.gate_scans', 3)->assertJsonPath('data.0.networks', 0);

    // The new QR enters as usual; one entry is one gate scan, and never puts a ticket on the list by itself.
    $s = $this->bearer($token)->postJson('/api/v1/gate/scan', ['gate_id' => $gate->id, 'token' => $this->tokenFor($t)])->assertJsonPath('result', 'valid_pending');
    $this->bearer($token)->postJson('/api/v1/gate/approve', ['scan_session_id' => $s->json('scan_session_id')])->assertJsonPath('result', 'approved');
    ($this->list)()->assertJsonPath('data.0.scans', 3)->assertJsonPath('data.0.gate_scans', 4)->assertJsonPath('data.0.status', 'used');
});

it('never shows another event\'s ticket when its old QR is scanned at the wrong gate', function () {
    [$otherOrg, $otherOwner] = $this->organization();
    $other = $this->event($otherOrg);
    $t = $this->offlineTicket($other);
    $old = $this->tokenFor($t);
    app(TicketOperations::class)->reissue($t, $otherOwner, 'Lost paper');
    $gate = $this->gate($this->event);
    [, $token] = $this->staff($this->org, $this->event, 'gate_staff', $gate);
    $this->bearer($token)->postJson('/api/v1/gate/scan', ['gate_id' => $gate->id, 'token' => $old])->assertJsonPath('result', 'stale_token');
    expect(ScanLog::query()->latest('id')->first()->ticket_id)->toBeNull();
});

it('keeps every organizer inside their own events and gives admins the overview', function () {
    $t = $this->offlineTicket($this->event);
    ($this->camera)($this->tokenFor($t), 3);
    [$otherOrg, $otherOwner] = $this->organization();
    $otherEvent = $this->event($otherOrg);
    $url = "/api/v1/organizer/events/{$this->event->id}/scan-alerts";
    $this->panel($otherOwner, $otherOrg->id)->getJson($url)->assertStatus(404);
    $this->panel($otherOwner, $otherOrg->id)->postJson("$url/{$t->id}/reviewed")->assertStatus(404);
    $this->panel($otherOwner, $otherOrg->id)->postJson("/api/v1/organizer/events/{$otherEvent->id}/scan-alerts/{$t->id}/reviewed")->assertStatus(404);
    $this->panel($otherOwner, $otherOrg->id)->getJson('/api/v1/organizer/dashboard')->assertJsonCount(0, 'scan_alerts');
    $this->panel($this->owner, $this->org->id)->getJson('/api/v1/organizer/dashboard')->assertJsonPath('scan_alerts.0.event_id', $this->event->id)->assertJsonPath('scan_alerts.0.tickets', 1);

    $this->panel($this->owner, $this->org->id)->getJson('/api/v1/admin/scan-alerts')->assertStatus(403);
    $this->panel($this->admin())->getJson('/api/v1/admin/scan-alerts')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event_id', $this->event->id)->assertJsonPath('data.0.organization_id', $this->org->id);
    $this->panel($this->admin(), $this->org->id)->getJson($url)->assertOk()->assertJsonPath('data.0.serial', $t->serial);
    $body = $this->panel($this->owner, $this->org->id)->getJson($url)->getContent();
    expect($body)->not->toContain('ip_hash')->not->toContain($this->tokenFor($t));
});

it('clears deploy caches without emptying the application cache', function () {
    // The cache holds login lockouts and rate limits, and /clear is open to anyone.
    Artisan::spy();
    $this->get('/clear')->assertOk();
    Artisan::shouldHaveReceived('call')->with('config:clear')->once();
    Artisan::shouldHaveReceived('call')->with('route:clear')->once();
    Artisan::shouldNotHaveReceived('call', ['optimize:clear']);
    Artisan::shouldNotHaveReceived('call', ['cache:clear']);
    foreach (range(1, 5) as $i) {
        $this->get('/clear')->assertOk();
    }
    $this->get('/clear')->assertStatus(429);
});
