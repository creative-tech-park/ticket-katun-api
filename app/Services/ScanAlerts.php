<?php

namespace App\Services;

use App\Enums\TicketChannel;
use App\Models\Account;
use App\Models\Event;
use App\Models\FraudFlag;
use App\Models\ScanLog;
use App\Models\Ticket;
use App\Models\VerifyView;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tickets whose QR is scanned again and again, by any phone camera (the public ticket page), online
 * and printed tickets alike. A ticket is listed from MIN_SCANS scans of its current QR, or MIN_SCANS
 * scans of a QR that was replaced by "New QR" (also when the gate refused it).
 *
 * "Reviewed" and "New QR" start the count again. The review time is a resolved fraud_flags row, so
 * nothing here needs a database change.
 */
final class ScanAlerts
{
    public const MIN_SCANS = 3;

    /** Shown in red: this many scans from more than two different networks or phones. */
    public const SUSPICIOUS_SCANS = 5;

    public const SUSPICIOUS_SOURCES = 3;

    public const PER_PAGE = 50;

    private const REVIEW = 'scan_reviewed';

    /** @return LengthAwarePaginator<int|string, array<string, mixed>> most scanned first */
    public function forEvent(Event $event, int $page = 1): LengthAwarePaginator
    {
        $ids = DB::table('tickets')->where('event_id', $event->id)->select('id');
        $rows = $this->counted($ids)->orderByDesc('scans')->orderByDesc('last_at')->orderBy('ticket_id')->paginate(self::PER_PAGE, ['*'], 'page', $page);

        $found = collect($rows->items())->pluck('ticket_id');
        $tickets = Ticket::query()->withoutGlobalScopes()->whereIn('id', $found)->with(['ticketType:id,name_en,name_bn,color', 'order:id,code,buyer_name', 'seller:id,name'])->get()->keyBy('id');
        // Gate scans are shown next to the count, never added to it: a normal entry is not suspicious.
        // The Approve step writes a second row without a payload hash, so it is not counted.
        $gate = ScanLog::query()->whereIn('ticket_id', $found)->where('kind', 'checkin')->whereNotNull('scanned_payload_hash')
            ->selectRaw('ticket_id, COUNT(*) c')->groupBy('ticket_id')->pluck('c', 'ticket_id');

        return $rows->through(fn (object $r) => $this->row($r, $tickets[$r->ticket_id], (int) ($gate[$r->ticket_id] ?? 0)));
    }

    /**
     * Listed tickets per event, for the dashboards.
     *
     * @param  ?Collection<int, string>  $eventIds  null = every event (platform admin)
     * @return Collection<int, array{event_id: mixed, title_bn: mixed, title_en: mixed, organization_id: mixed, organization: mixed, tickets: int, scans: int}>
     */
    public function summary(?Collection $eventIds = null): Collection
    {
        $ids = DB::table('tickets')->when($eventIds !== null, fn ($q) => $q->whereIn('event_id', $eventIds->all()))->select('id');

        return DB::query()->fromSub($this->counted($ids), 'a')
            ->join('tickets', 'tickets.id', '=', 'a.ticket_id')->join('events', 'events.id', '=', 'tickets.event_id')
            ->join('organizations', 'organizations.id', '=', 'events.organization_id')->whereNull('events.deleted_at')
            ->selectRaw('events.id, events.title_bn, events.title_en, events.starts_at, events.organization_id, organizations.name as organization, COUNT(*) as tickets, SUM(a.scans) as scans')
            ->groupBy('events.id', 'events.title_bn', 'events.title_en', 'events.starts_at', 'events.organization_id', 'organizations.name')
            ->orderByDesc('tickets')->orderByDesc('scans')->limit(200)->get()
            ->map(fn (object $e) => [
                'event_id' => $e->id, 'title_bn' => $e->title_bn, 'title_en' => $e->title_en,
                'organization_id' => $e->organization_id, 'organization' => $e->organization,
                'tickets' => (int) $e->tickets, 'scans' => (int) $e->scans,
            ]);
    }

    /** Take the ticket off the list; it comes back after MIN_SCANS new scans. */
    public function markReviewed(Ticket $ticket, ?Account $by = null): void
    {
        $flag = FraudFlag::query()->where('type', self::REVIEW)->where('ticket_id', $ticket->id)->first() ?? new FraudFlag(['type' => self::REVIEW]);
        $flag->forceFill([
            'event_id' => $ticket->event_id, 'ticket_id' => $ticket->id, 'message' => "Scans of ticket No. {$ticket->serial} reviewed.",
            'context' => ['by' => $by?->id], 'resolved_at' => now(),
        ])->save();
    }

    public function review(Event $event, Ticket $ticket, Account $by): void
    {
        $this->markReviewed($ticket, $by);
        Audit::record('ticket.scans_reviewed', $ticket, null, ['serial' => $ticket->serial], $event->organization_id);
    }

    /** One row per listed ticket, counted since its last review. */
    private function counted(Builder $ticketIds): Builder
    {
        $mark = VerifyView::OLD_QR;
        $keep = 64 - strlen($mark);
        // The same phone gets the same "device" value for the current and for the replaced QR.
        $views = DB::table('verify_views')->whereIn('ticket_id', clone $ticketIds)->selectRaw(
            'ticket_id, created_at, ip_hash as network, CASE WHEN user_agent_hash LIKE ? THEN SUBSTRING(user_agent_hash, ?) ELSE LEFT(user_agent_hash, ?) END as device, CASE WHEN user_agent_hash LIKE ? THEN 1 ELSE 0 END as old_qr',
            [$mark.'%', strlen($mark) + 1, $keep, $mark.'%'],
        );
        $gateOld = DB::table('scan_logs')->whereIn('ticket_id', clone $ticketIds)->where('result', 'stale_token')
            ->selectRaw('ticket_id, created_at, NULL as network, NULL as device, 1 as old_qr');
        $reviews = DB::table('fraud_flags')->where('type', self::REVIEW)->whereNotNull('ticket_id')->groupBy('ticket_id')->selectRaw('ticket_id, MAX(resolved_at) as reviewed_at');

        return DB::query()->fromSub($views->unionAll($gateOld), 's')
            ->leftJoinSub($reviews, 'r', 'r.ticket_id', '=', 's.ticket_id')
            ->where(fn ($q) => $q->whereNull('r.reviewed_at')->orWhereColumn('s.created_at', '>', 'r.reviewed_at'))
            ->groupBy('s.ticket_id')
            ->havingRaw('SUM(s.old_qr = 0) >= ? OR SUM(s.old_qr) >= ?', [self::MIN_SCANS, self::MIN_SCANS])
            ->selectRaw('s.ticket_id, COUNT(*) as scans, SUM(s.old_qr) as old_scans, COUNT(DISTINCT s.network) as networks, COUNT(DISTINCT s.device) as devices, MIN(s.created_at) as first_at, MAX(s.created_at) as last_at');
    }

    /** @return array<string, mixed> */
    private function row(object $r, Ticket $t, int $gateScans): array
    {
        $sources = max((int) $r->networks, (int) $r->devices);

        return [
            'id' => $t->id, 'serial' => $t->serial, 'channel' => $t->channel->value, 'status' => $t->status->value,
            'ticket_type' => ['name_en' => $t->ticketType->name_en, 'name_bn' => $t->ticketType->name_bn, 'color' => $t->ticketType->color],
            'holder_name' => $t->holder_name ?? $t->order?->buyer_name, 'holder_phone_masked' => $t->holder_phone_masked,
            'order_code' => $t->order?->code, 'seller' => $t->channel === TicketChannel::Offline ? $t->seller?->name : null,
            'watch_note' => $t->watch_note, 'suspend_reason' => $t->suspend_reason,
            'scans' => (int) $r->scans, 'old_scans' => (int) $r->old_scans, 'networks' => (int) $r->networks, 'devices' => (int) $r->devices,
            'gate_scans' => $gateScans,
            'first_at' => self::iso($r->first_at), 'last_at' => self::iso($r->last_at),
            'suspicious' => (int) $r->old_scans >= self::MIN_SCANS || ((int) $r->scans >= self::SUSPICIOUS_SCANS && $sources >= self::SUSPICIOUS_SOURCES),
        ];
    }

    private static function iso(string $utc): string
    {
        return Carbon::parse($utc, 'UTC')->toIso8601String();
    }
}
