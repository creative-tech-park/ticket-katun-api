<?php

use App\Jobs\RenderBatchPdf;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketBatch;
use App\Services\TicketPdfRenderer;
use App\Support\EventSettings;
use App\Support\KeyRing;
use App\Support\ManualCode;
use App\Support\TicketGuard;
use App\Support\TicketNotice;
use App\Support\TicketToken;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    [$this->org, $this->owner] = $this->organization();
    $this->event = $this->event($this->org, [[100000, 20, 10]]);
});

const GOLDEN_TOKEN = 'AQEBopQAAAAAAAAAAAAAAANBUQw7B0An-UYAAft9slqNoCHLAWYc0GZYO5hSWVNLZLo9ufMrVnZOGUSrct-FkvLk37--d7jbC8gbRouhAtu8qwTd5zIAbqkXRAw';

/** The full event form body, with some fields changed. */
function eventBody($event, array $changes): array
{
    return array_merge($event->fresh()->only(['title_en', 'title_bn', 'category_id', 'city_id', 'venue_id', 'capacity', 'description_en', 'description_bn', 'visibility']), [
        'starts_at' => $event->starts_at->toIso8601String(),
    ], $changes);
}

function pageCount(string $pdf): int
{
    return preg_match_all('~/Type\s*/Page\b(?!s)~', $pdf);
}

it('lets an admin add, edit, delete and reset the notice printed on tickets', function () {
    $admin = $this->admin();
    $save = fn (array $body) => $this->panel($admin)->putJson('/api/v1/admin/settings', $body);

    $this->panel($admin)->getJson('/api/v1/admin/settings')->assertOk()
        ->assertJsonCount(3, 'data.ticket_notice.lines')->assertJsonPath('data.ticket_tagline', 'Your Digital Ticketing Solution');

    $save(['ticket_tagline' => 'New tagline', 'ticket_notice' => ['title_en' => 'Check first', 'title_bn' => 'আগে যাচাই', 'lines' => [
        ['en' => ' Line one ', 'bn' => 'প্রথম'], ['en' => '', 'bn' => ' '], ['en' => 'Line two', 'bn' => null],
    ]]])->assertOk()->assertJsonCount(2, 'data.ticket_notice.lines')
        ->assertJsonPath('data.ticket_notice.lines.0.en', 'Line one')->assertJsonPath('data.ticket_notice.lines.0.bn', 'প্রথম')->assertJsonPath('data.ticket_notice.lines.1.en', 'Line two');
    expect(TicketNotice::get()['title_en'])->toBe('Check first')->and(TicketNotice::tagline())->toBe('New tagline');

    // Every line may be deleted; null brings the built-in text back.
    $save(['ticket_notice' => ['title_en' => '', 'title_bn' => '', 'lines' => []]])->assertOk()->assertJsonCount(0, 'data.ticket_notice.lines');
    $save(['ticket_notice' => null])->assertOk()->assertJsonCount(3, 'data.ticket_notice.lines');
    $save(['ticket_notice' => ['lines' => array_fill(0, TicketNotice::MAX_LINES + 1, ['en' => 'x', 'bn' => ''])]])->assertStatus(422);

    $this->panel($this->owner, $this->org->id)->putJson('/api/v1/admin/settings', ['ticket_tagline' => 'x'])->assertStatus(403);
});

it('lets an organizer manage only their own ticket terms', function () {
    [$other] = $this->organization();
    $put = fn (array $body) => $this->panel($this->owner, $this->org->id)->putJson('/api/v1/organizer/organization', $body);

    $put(['ticket_terms' => [' No re-entry ', '', 'বাইরের খাবার নিষেধ']])->assertOk()->assertJsonPath('data.ticket_terms', ['No re-entry', 'বাইরের খাবার নিষেধ']);
    $put(['about' => 'Hello'])->assertOk()->assertJsonCount(2, 'data.ticket_terms'); // saving the profile keeps them
    expect(TicketNotice::organizerTerms($other->fresh()))->toBe([]);
    $put(['ticket_terms' => []])->assertOk()->assertJsonCount(0, 'data.ticket_terms');
    $put(['ticket_terms' => [str_repeat('x', TicketNotice::MAX_ORG_TERM + 1)]])->assertStatus(422);
});

it('prints one or two offline tickets per page and always one online ticket per page', function () {
    // The longest text anyone can save must not push a ticket onto another page.
    $long = fn (int $n) => mb_substr(str_repeat('Please read this line carefully before you enter. ', 10), 0, $n);
    Setting::put('ticket_notice', ['title_en' => 'T', 'title_bn' => 'ট', 'lines' => array_fill(0, TicketNotice::MAX_LINES, ['en' => $long(TicketNotice::MAX_LINE), 'bn' => $long(TicketNotice::MAX_LINE)])]);
    $this->org->forceFill(['settings' => ['ticket_terms' => array_fill(0, TicketNotice::MAX_ORG_TERMS, $long(TicketNotice::MAX_ORG_TERM))]])->save();

    $renderer = app(TicketPdfRenderer::class);
    $offline = Ticket::query()->withoutGlobalScopes()->with('ticketType')->where('event_id', $this->event->id)->where('channel', 'offline')->orderBy('serial')->limit(5)->get();
    foreach (['1_per_a4' => 5, '2_per_a4' => 3, '4_per_a4' => 3] as $layout => $pages) { // 4_per_a4: an old batch
        $batch = new TicketBatch(['event_id' => $this->event->id, 'layout' => $layout]);
        $batch->id = 0;
        expect(pageCount($renderer->renderBatchChunk($batch, $offline)))->toBe($pages);
    }

    // Online tickets picked on the ticket board, even when the event prints two per page.
    $online = [$this->onlineTicket($this->event)];
    $online[] = Ticket::query()->withoutGlobalScopes()->where('event_id', $this->event->id)->where('channel', 'online')->where('id', '!=', $online[0]->id)->first();
    $ids = collect($online)->map(fn ($t) => $this->setStatus($t, 'active')->id)->all();
    $url = $this->panel($this->owner, $this->org->id)->postJson("/api/v1/organizer/events/{$this->event->id}/board-pdf", ['ticket_ids' => $ids, 'layout' => '2_per_a4'])->assertOk()->json('url');
    expect(pageCount($this->get($url)->assertOk()->getContent()))->toBe(2);

    $url = $this->panel($this->owner, $this->org->id)->postJson("/api/v1/organizer/events/{$this->event->id}/board-pdf", ['ticket_ids' => $offline->take(2)->each(fn ($t) => $this->setStatus($t, 'inactive'))->pluck('id')->all(), 'layout' => '2_per_a4'])->assertOk()->json('url');
    expect(pageCount($this->get($url)->assertOk()->getContent()))->toBe(1);
});

it('rebuilds printable PDFs when the tickets-per-page choice changes, without touching the tickets', function () {
    Queue::fake();
    $batch = TicketBatch::query()->where('event_id', $this->event->id)->firstOrFail();
    $batch->forceFill(['status' => 'ready', 'layout' => '2_per_a4'])->save();
    $before = Ticket::query()->withoutGlobalScopes()->orderBy('id')->get(['id', 'token_version', 'status', 'serial'])->toArray();
    $as = $this->panel($this->owner, $this->org->id);

    $as->postJson("/api/v1/organizer/events/{$this->event->id}/batches/{$batch->id}/rerender", ['layout' => '1_per_a4'])->assertOk();
    expect($batch->fresh()->layout)->toBe('1_per_a4')->and($batch->fresh()->status)->toBe('queued');
    $this->assertError($as->postJson("/api/v1/organizer/events/{$this->event->id}/batches/{$batch->id}/rerender", ['layout' => '2_per_a4']), 409, 'BATCH_BUSY');
    $as->postJson("/api/v1/organizer/events/{$this->event->id}/batches/{$batch->id}/rerender", ['layout' => '3_per_a4'])->assertStatus(422);

    // Changing it in the event settings applies to PDFs that already exist.
    $batch->refresh()->forceFill(['status' => 'ready', 'layout' => '2_per_a4'])->save();
    $this->panel($this->owner, $this->org->id)->putJson("/api/v1/organizer/events/{$this->event->id}", eventBody($this->event, ['settings' => ['print_layout' => '1_per_a4']]))->assertOk();
    expect($batch->fresh()->layout)->toBe('1_per_a4');
    Queue::assertPushed(RenderBatchPdf::class, 2);
    expect(Ticket::query()->withoutGlobalScopes()->orderBy('id')->get(['id', 'token_version', 'status', 'serial'])->toArray())->toBe($before);
});

it('still opens events saved with the removed 3 and 4 per page layouts', function () {
    expect(EventSettings::from(['print_layout' => '4_per_a4'])->toArray()['print_layout'])->toBe('2_per_a4');
});

/*
 * CONTRACT: tickets already printed and sold carry exactly this format. If one of these fails, the change
 * would make real tickets stop working at the gate. Keep reading the old format; never edit the constants.
 */
it('keeps reading the QR and manual code format of tickets issued in 2026', function () {
    $secret = base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x07", 32))));
    $tokens = new TicketToken(new KeyRing(1, $secret, []));
    expect($tokens->parse(GOLDEN_TOKEN)->ticketId)->toBe('01MAA0000000000000000000T1')
        ->and(TicketToken::extractFromScan('https://ticketkatun.com/t/'.GOLDEN_TOKEN))->toBe(GOLDEN_TOKEN);

    // After a planned key rotation (new id) the old ticket is still accepted through its public key.
    $public = base64_encode(sodium_crypto_sign_publickey_from_secretkey(base64_decode($secret)));
    $rotated = new TicketToken(new KeyRing(2, base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())), [1 => $public]));
    expect($rotated->parse(GOLDEN_TOKEN)->tokenVersion)->toBe(1);

    config(['ticketkatun.pepper' => 'golden-pepper-do-not-change']);
    expect(ManualCode::for('01MAA0000000000000000000T1', 1))->toBe('BJV1DSX6');
});

it('keeps sold tickets scannable after the event, terms, layout and notice are edited', function () {
    $gate = $this->gate($this->event);
    [, $gateToken] = $this->staff($this->org, $this->event, 'gate_staff', $gate);
    $ticket = $this->setStatus($this->offlineTicket($this->event), 'active');
    $qr = $this->tokenFor($ticket);

    $as = fn () => $this->panel($this->owner, $this->org->id);
    $as()->putJson("/api/v1/organizer/events/{$this->event->id}", eventBody($this->event, ['title_en' => 'A completely new name', 'title_bn' => 'নতুন নাম', 'starts_at' => now()->addDays(40)->toIso8601String(), 'settings' => ['print_layout' => '1_per_a4', 'qr_mode' => 'dual', 'accent_color' => '#0A7A55']]))->assertOk();
    $as()->putJson('/api/v1/organizer/organization', ['ticket_terms' => ['New rule']])->assertOk();
    $this->panel($this->admin())->putJson('/api/v1/admin/settings', ['ticket_notice' => ['title_en' => 'x', 'title_bn' => '', 'lines' => []]])->assertOk();

    $this->bearer($gateToken)->postJson('/api/v1/gate/scan', ['token' => $qr, 'gate_id' => $gate->id])->assertOk()->assertJsonPath('result', 'valid_pending');
});

it('notices when an update replaces the keys that sold tickets depend on', function () {
    expect(TicketGuard::check())->toBe(['ticket_qr_key_unchanged' => true, 'ticket_codes_unchanged' => true]);
    $stored = json_encode(Setting::query()->where('key', 'int.ticket_guard')->first()->value);
    expect($stored)->not->toContain((string) config('ticketkatun.signing.secret'))->not->toContain((string) config('ticketkatun.pepper'));
    $this->panel($this->admin())->getJson('/api/v1/admin/settings')->assertJsonMissingPath('data.int.ticket_guard')->assertDontSee('ticket_guard');

    $good = config('ticketkatun.signing.secret');
    config(['ticketkatun.signing.secret' => base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())), 'ticketkatun.pepper' => 'another-pepper']);
    app()->forgetInstance(KeyRing::class);
    expect(TicketGuard::check())->toBe(['ticket_qr_key_unchanged' => false, 'ticket_codes_unchanged' => false]);
    $this->getJson('/api/v1/health')->assertJsonPath('checks.ticket_qr_key_unchanged', false)->assertJsonPath('ok', false);

    // Planned rotation: new id, old public key kept.
    $public = base64_encode(sodium_crypto_sign_publickey_from_secretkey(base64_decode($good)));
    config(['ticketkatun.signing.active_key_id' => 2, 'ticketkatun.signing.public_keys' => [1 => $public]]);
    app()->forgetInstance(KeyRing::class);
    expect(TicketGuard::check()['ticket_qr_key_unchanged'])->toBeTrue();
});

it('switches staff accounts off after their last event', function () {
    [$staff] = $this->staff($this->org, $this->event, 'gate_staff', $this->gate($this->event));
    $this->event->forceFill(['starts_at' => now()->subDays(5), 'ends_at' => now()->subDays(4)])->save();
    $this->artisan('tk:staff-expiry')->assertSuccessful();
    expect($staff->fresh()->disabled_after)->not->toBeNull()->and($staff->tokens()->whereNotNull('device_id')->count())->toBe(0);
});
