<?php

use App\Jobs\RenderBatchPdf;
use App\Models\Ticket;
use App\Models\TicketBatch;
use App\Models\TicketType;
use App\Services\SettlementService;
use App\Services\TicketPdfRenderer;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    [$this->org, $this->owner] = $this->organization();
    $this->event = $this->event($this->org, [[50000, 10, 0], [100000, 20, 10]]); // type 0 printed only, type 1 both
    [$this->printed, $this->both] = $this->event->ticketTypes->all();
    $this->saveType = fn (TicketType $type, array $changes) => $this->panel($this->owner, $this->org->id)
        ->putJson("/api/v1/organizer/events/{$this->event->id}/ticket-types/{$type->id}", $type->fresh()->only(['name_bn', 'name_en', 'price_paisa', 'quantity']) + $changes);
    /** What is drawn on the ticket, as HTML before mPDF turns it into a PDF. */
    $this->drawn = function (Ticket $t): string {
        $r = app(TicketPdfRenderer::class);
        $t = $t->fresh()->load('ticketType');

        return (fn () => $this->ticketAt($t->event->load(['venue.city', 'organization']), $t, 1030, 5, 5, 200, 140, true, '0.4mm solid #222', 'f'))->call($r);
    };
});

it('prints the price unless the ticket type hides it', function () {
    $printed = Ticket::query()->withoutGlobalScopes()->where('ticket_type_id', $this->printed->id)->firstOrFail();
    $before = ($this->drawn)($printed);
    expect($before)->toContain('>Price<')->toContain('500')->toContain('do not pay');

    ($this->saveType)($this->printed, ['price_display' => 'hide'])->assertOk();
    $after = ($this->drawn)($printed);
    expect($after)->not->toContain('>Price<')->not->toContain('৳')->toContain('Ticket no.')->toContain('>Code<')->toContain('do not pay');
    // Only that line is gone; money and everything else about the type stay.
    expect($this->printed->fresh()->price_paisa)->toBe(50000)->and($this->printed->fresh()->is_hidden)->toBeFalse();

    // A type sold in both places keeps the price on its online tickets.
    ($this->saveType)($this->both, ['price_display' => 'hide'])->assertOk();
    expect(($this->drawn)($this->onlineTicket($this->event)))->toContain('>Price<');
    ($this->saveType)($this->printed, ['price_display' => 'show'])->assertOk();
    expect(($this->drawn)($printed))->toBe($before);
});

it('never changes a printed QR, code or serial when the choice changes', function () {
    $all = fn () => Ticket::query()->withoutGlobalScopes()->where('event_id', $this->event->id)->orderBy('serial')->get()->map(fn ($t) => [$t->id, $t->serial, $t->token_version, $t->status->value, $this->tokenFor($t)])->all();
    $before = $all();
    Queue::fake();
    TicketBatch::query()->where('event_id', $this->event->id)->update(['status' => 'ready']);
    foreach (['hide', 'invitation', 'show'] as $display) {
        ($this->saveType)($this->printed, ['price_display' => $display])->assertOk();
        TicketBatch::query()->where('event_id', $this->event->id)->update(['status' => 'ready']);
    }
    expect($all())->toBe($before);
    // Only this type's printable file is made again, once per change.
    $batch = TicketBatch::query()->where('ticket_type_id', $this->printed->id)->firstOrFail();
    Queue::assertPushed(RenderBatchPdf::class, 3);
    Queue::assertPushed(RenderBatchPdf::class, fn ($job) => $job->batchId === $batch->id);
    // Saving again without a change makes nothing again.
    ($this->saveType)($this->printed, ['price_display' => 'show'])->assertOk();
    Queue::assertPushed(RenderBatchPdf::class, 3);
});

it('prints an invitation without a price and without words about paying', function () {
    $t = Ticket::query()->withoutGlobalScopes()->where('ticket_type_id', $this->printed->id)->firstOrFail();
    ($this->saveType)($this->printed, ['price_display' => 'invitation', 'channel' => 'both', 'online_quantity' => 3])->assertOk();
    $html = ($this->drawn)($t);
    expect($html)->toContain('INVITATION')->toContain('আমন্ত্রণপত্র')->toContain('Accept it only if the page says ACTIVATED')->toContain('না দেখালে নেবেন না')
        ->not->toContain('>Price<')->not->toContain('do not pay')->not->toContain('টাকাও দেবেন না');

    // Always free, always printed, never on the website, whatever the form sent.
    $type = $this->printed->fresh()->load('allocations');
    expect($type->price_paisa)->toBe(0)->and($type->is_hidden)->toBeTrue()->and($type->allocation('online'))->toBe(0);
    $this->getJson('/api/v1/public/events/'.$this->event->slug)->assertOk()->assertJsonCount(1, 'data.ticket_types')->assertJsonPath('data.min_price.paisa', 100000);
    $this->getJson('/api/v1/public/verify/'.$this->tokenFor($t))->assertJsonPath('data.invitation', true)->assertJsonPath('data.status', 'inactive');
    // Still an invitation when an old copy of the form saves it without the new field.
    ($this->saveType)($this->printed, ['price_paisa' => 70000])->assertOk();
    expect($this->event->fresh()->isInvitation($type->id))->toBeTrue()->and($type->fresh()->price_paisa)->toBe(0);
});

it('refuses an invitation type that already has online tickets', function () {
    ($this->saveType)($this->both, ['price_display' => 'invitation'])->assertStatus(422)->assertJsonPath('error.code', 'ALLOCATION_BELOW_TICKETS');
    expect($this->event->fresh()->isInvitation($this->both->id))->toBeFalse()->and($this->both->fresh()->price_paisa)->toBe(100000);
});

it('creates an invitation type and keeps it when the event form is saved', function () {
    $post = fn (array $b) => $this->panel($this->owner, $this->org->id)->postJson("/api/v1/organizer/events/{$this->event->id}/ticket-types", $b + ['name_bn' => 'আমন্ত্রণ', 'name_en' => 'Guest', 'price_paisa' => 100, 'quantity' => 5]);
    $id = $post(['price_display' => 'invitation'])->assertStatus(201)->json('data.id');
    $post(['price_display' => 'free'])->assertStatus(422);
    $body = $this->event->fresh()->only(['title_en', 'title_bn', 'category_id', 'city_id', 'capacity']) + ['starts_at' => $this->event->starts_at->toIso8601String(), 'settings' => ['price_display' => [], 'qr_mode' => 'single']];
    $this->panel($this->owner, $this->org->id)->putJson('/api/v1/organizer/events/'.$this->event->id, $body)->assertOk();
    expect($this->event->fresh()->isInvitation($id))->toBeTrue();
    $types = collect($this->panel($this->owner, $this->org->id)->getJson('/api/v1/organizer/events/'.$this->event->id)->json('data.ticket_types'));
    expect($types->firstWhere('id', $id)['price_display'])->toBe('invitation')->and($types->firstWhere('id', $this->both->id)['price_display'])->toBe('show');
});

it('activates an invitation without asking for money, even from an older seller app', function () {
    ($this->saveType)($this->printed, ['price_display' => 'invitation'])->assertOk();
    [, $token] = $this->staff($this->org, $this->event, 'seller');
    $tickets = Ticket::query()->withoutGlobalScopes()->where('ticket_type_id', $this->printed->id)->orderBy('serial')->get();
    $this->bearer($token)->postJson('/api/v1/seller/scan', ['token' => $this->tokenFor($tickets[0])])->assertOk()
        ->assertJsonPath('result', 'can_activate')->assertJsonPath('invitation', true)->assertJsonPath('price', 0);
    $this->bearer($token)->postJson('/api/v1/seller/activate', ['ticket_id' => $tickets[0]->id, 'buyer_phone' => '01712345678', 'sale_method' => 'cash', 'amount_paisa' => 50000])
        ->assertOk()->assertJsonPath('result', 'activated');
    $this->panel($this->owner, $this->org->id)->postJson("/api/v1/organizer/events/{$this->event->id}/board/{$tickets[1]->id}/issue", ['payment_status' => 'unpaid', 'amount_paisa' => 0, 'note' => 'VIP guest', 'customer_phone' => '01712345679'])->assertOk()
        ->assertJsonPath('data.payment_status', 'complimentary')->assertJsonPath('data.invitation', true);
    foreach ($tickets->take(2) as $t) {
        expect($t->fresh()->only(['sale_amount_paisa', 'payment_status', 'sale_method']))->toBe(['sale_amount_paisa' => 0, 'payment_status' => 'complimentary', 'sale_method' => 'other']);
    }
    expect(SettlementService::offlineMoney($this->event->id))->toBe(['collected' => 0, 'due' => 0, 'complimentary' => 2, 'tickets' => 2]);

    // Ordinary printed tickets are sold as before.
    $normal = Ticket::query()->withoutGlobalScopes()->where('ticket_type_id', $this->both->id)->where('channel', 'offline')->firstOrFail();
    $this->bearer($token)->postJson('/api/v1/seller/scan', ['token' => $this->tokenFor($normal)])->assertJsonPath('invitation', false)->assertJsonPath('price', 100000);
    $this->bearer($token)->postJson('/api/v1/seller/activate', ['ticket_id' => $normal->id, 'buyer_phone' => '01712345678', 'sale_method' => 'cash', 'amount_paisa' => 100])->assertStatus(422);
});

it('renders real PDFs for every choice', function (string $display) {
    Storage::fake('local');
    ($this->saveType)($this->printed, ['price_display' => $display])->assertOk();
    $batch = TicketBatch::query()->where('ticket_type_id', $this->printed->id)->firstOrFail();
    $tickets = Ticket::query()->withoutGlobalScopes()->with('ticketType')->where('batch_id', $batch->id)->limit(2)->get();
    $pdf = app(TicketPdfRenderer::class)->renderBatchChunk($batch, $tickets);
    expect(substr($pdf, 0, 4))->toBe('%PDF')->and(preg_match_all('~/Type\s*/Page\b(?!s)~', $pdf))->toBe(1);
})->with(['hide', 'invitation']);

it('makes the whole printable file again when the choice changes while it is being made', function () {
    Storage::fake('local');
    config(['ticketkatun.pdf_chunk_size' => 4]); // 10 printed tickets = 3 files
    $batch = TicketBatch::query()->where('ticket_type_id', $this->printed->id)->firstOrFail();
    Queue::fake();
    $run = fn (int $chunk) => app()->call([new RenderBatchPdf($batch->id, $chunk), 'handle']);
    $run(0);
    $run(1);
    expect($batch->fresh()->status)->toBe('generating');

    ($this->saveType)($this->printed, ['price_display' => 'hide'])->assertOk();
    Queue::assertPushed(RenderBatchPdf::class, fn ($job) => $job->batchId === $batch->id && $job->chunk === 0);
    // The new run starts, then the old one reaches its last file: files are missing, so not "ready" yet.
    $run(0);
    $run(2);
    expect($batch->fresh()->status)->toBe('generating')->and($batch->fresh()->zip_path)->toBeNull();
    $run(1);
    $run(2);
    $done = $batch->fresh();
    expect($done->status)->toBe('ready')->and($done->files)->toHaveCount(3)->and($done->files)->toBe(collect($done->files)->sort(SORT_NATURAL)->values()->all());
    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($done->zip_path));
    expect($zip->numFiles)->toBe(4); // 3 PDFs + serials.csv
});
