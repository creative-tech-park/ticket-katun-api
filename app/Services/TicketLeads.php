<?php

namespace App\Services;

use App\Enums\TicketChannel;
use App\Enums\TicketStatus;
use App\Exceptions\ApiException;
use App\Models\Event;
use App\Models\OrganizationMember;
use App\Models\Ticket;
use App\Models\TicketLead;
use App\Support\Audit;
use App\Support\Pepper;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customer numbers for printed tickets activated without one (bulk activation, or a seller who used
 * their own number). The ticket page asks once per device. The number is a contact for the organizer
 * and nothing else: it does not become the ticket's holder by itself, so somebody with a photo of the
 * QR cannot lock the real guest out, and entry, the QR and the ticket's status do not depend on it.
 * Gate staff see these numbers masked. One becomes the holder only when the guest at the gate says it
 * in full and is let in, or when gate staff type a number themselves.
 */
final class TicketLeads
{
    public const PER_PAGE = 50;

    /** Later numbers for the same ticket are accepted but not stored, so nobody can fill the table. */
    private const MAX_PER_TICKET = 100;

    /** An active printed ticket with no number, or only the seller's own number. */
    public function missesCustomer(Ticket $ticket): bool
    {
        return $ticket->status === TicketStatus::Active && $this->customerUnknown($ticket);
    }

    /** The same whatever the ticket's status: the gate also needs it for a ticket that already entered. */
    public function customerUnknown(Ticket $ticket): bool
    {
        if ($ticket->channel !== TicketChannel::Offline) {
            return false;
        }
        if (! $ticket->holder_phone_hash) {
            return true;
        }
        if (! $ticket->sold_by_user_id) {
            return false;
        }
        $member = OrganizationMember::query()->withoutGlobalScopes()->with('user:id,phone')
            ->where('organization_id', $ticket->event->organization_id)->where('user_id', $ticket->sold_by_user_id)->first();

        return collect([$member?->display_phone, $member?->user?->phone])->filter()
            ->contains(fn (string $p) => Phone::hash($p) === $ticket->holder_phone_hash);
    }

    /** Should this device be asked for a number before it sees the ticket? */
    public function asks(Ticket $ticket, ?string $device): bool
    {
        return $this->missesCustomer($ticket)
            && ! ($device && $this->of($ticket)->contains(fn (TicketLead $l) => $l->context['device'] === $device));
    }

    public function store(Ticket $ticket, string $input, ?string $device, ?string $ip): void
    {
        $phone = Phone::local($input) ?? throw new ApiException('INVALID_PHONE', 'Enter a valid Bangladesh mobile number (01XXXXXXXXX).', 422);
        if (! $this->missesCustomer($ticket)) {
            return;
        }
        DB::transaction(function () use ($ticket, $phone, $device, $ip) {
            Ticket::query()->withoutGlobalScopes()->whereKey($ticket->id)->lockForUpdate()->value('id'); // a double tap stores one row
            $hash = (string) Phone::hash($phone);
            $known = $this->of($ticket);
            if ($known->count() >= self::MAX_PER_TICKET || $known->contains(fn (TicketLead $l) => $l->message === $hash && $l->context['device'] === $device)) {
                return;
            }
            TicketLead::create([
                'event_id' => $ticket->event_id, 'ticket_id' => $ticket->id, 'message' => $hash, 'resolved_at' => now(),
                'context' => ['phone' => encrypt($phone, false), 'masked' => Phone::mask($phone), 'device' => $device, 'ip' => Pepper::hash('ip:'.$ip)],
            ]);
        });
    }

    /** @return Collection<int, TicketLead> one per different number, oldest first, so later visitors cannot push the first ones out */
    public function numbers(Ticket $ticket): Collection
    {
        return $this->of($ticket)->unique('message')->values();
    }

    /**
     * Gate staff write the customer's number on a ticket that has none. Only the customer fields change,
     * and only while they are still what the caller saw: a number saved meanwhile is never overwritten.
     */
    public function assign(Ticket $ticket, string $phone, string $source): bool
    {
        if (! $this->customerUnknown($ticket)) {
            return false;
        }
        $saved = Ticket::query()->withoutGlobalScopes()->whereKey($ticket->id)
            ->whereIn('status', [TicketStatus::Active->value, TicketStatus::Used->value])
            ->when($ticket->holder_phone_hash, fn ($q, $h) => $q->where('holder_phone_hash', $h), fn ($q) => $q->whereNull('holder_phone_hash'))
            ->update(['holder_phone' => encrypt($phone, false), 'holder_phone_hash' => Phone::hash($phone), 'holder_phone_masked' => Phone::mask($phone)]) === 1;
        if ($saved) {
            Audit::record('gate.customer_added', $ticket, ['holder_phone_masked' => $ticket->holder_phone_masked],
                ['by' => Phone::mask($phone), 'serial' => $ticket->serial, 'source' => $source], $ticket->event->organization_id, 'gate_staff');
            $ticket->refresh();
        }

        return $saved;
    }

    /** The website server sends its random per-browser cookie; only a hash of it is kept. */
    public static function device(Request $request): ?string
    {
        $id = (string) $request->header('X-TK-Device', '');

        return preg_match('/^[A-Za-z0-9-]{16,64}$/', $id) ? Pepper::hash('device:'.$id) : null;
    }

    /** @return Collection<int, TicketLead> oldest first */
    public function of(Ticket $ticket): Collection
    {
        return TicketLead::query()->where('event_id', $ticket->event_id)->where('ticket_id', $ticket->id)->orderBy('id')->get()->toBase();
    }

    /**
     * One row per ticket with its whole history; tickets with different numbers first.
     *
     * @return LengthAwarePaginator<int|string, array{id: string, serial: int, status: string, ticket_type: array{name_en: string, name_bn: string, color: string|null}, seller: string|null, phones: int, history: array<int, array{phone: ?string, device: int, at: string}>}>
     */
    public function forEvent(Event $event, int $page = 1, string $search = '', bool $full = false): LengthAwarePaginator
    {
        $search = trim($search);
        $rows = TicketLead::query()->where('fraud_flags.event_id', $event->id)
            ->when($search !== '', function ($q) use ($search, $event) {
                $phone = Phone::hash($search);
                $match = $phone ? TicketLead::query()->where('event_id', $event->id)->where('message', $phone)->select('ticket_id')
                    : Ticket::query()->withoutGlobalScopes()->where('event_id', $event->id)->where('serial', ctype_digit($search) ? (int) $search : 0)->select('id');
                $q->whereIn('fraud_flags.ticket_id', $match);
            })
            ->groupBy('ticket_id')->selectRaw('ticket_id, COUNT(DISTINCT message) as phones, MAX(created_at) as last_at')
            ->orderByDesc('phones')->orderByDesc('last_at')->orderBy('ticket_id')->toBase()->paginate(self::PER_PAGE, ['*'], 'page', $page);

        $ids = collect($rows->items())->pluck('ticket_id');
        $tickets = Ticket::query()->withoutGlobalScopes()->whereIn('id', $ids)->with(['ticketType:id,name_en,name_bn,color', 'seller:id,name'])->get()->keyBy('id');
        $leads = TicketLead::query()->where('event_id', $event->id)->whereIn('ticket_id', $ids)->orderBy('id')->get()->groupBy('ticket_id');

        return $rows->through(function (object $r) use ($tickets, $leads, $full) {
            $t = $tickets[$r->ticket_id];

            return [
                'id' => $t->id, 'serial' => $t->serial, 'status' => $t->status->value,
                'ticket_type' => ['name_en' => $t->ticketType->name_en, 'name_bn' => $t->ticketType->name_bn, 'color' => $t->ticketType->color],
                'seller' => $t->seller?->name, 'phones' => (int) $r->phones,
                'history' => $this->history($leads[$r->ticket_id], $full),
            ];
        });
    }

    /**
     * @param  Collection<int, TicketLead>  $leads  of one ticket, oldest first
     * @return array<int, array{phone: ?string, device: int, at: string}>
     */
    public function history(Collection $leads, bool $full): array
    {
        $devices = [];

        return $leads->values()->map(function (TicketLead $l, int $i) use (&$devices, $full) {
            $key = $l->context['device'] ?? 'row-'.$i; // a browser without cookies counts as its own device

            return [
                'phone' => $full ? ($l->phone() ?? $l->context['masked']) : $l->context['masked'],
                'device' => $devices[$key] ??= count($devices) + 1,
                'at' => $l->created_at->toIso8601String(),
            ];
        })->all();
    }

    /**
     * Events with collected numbers, for the platform admin.
     *
     * @return Collection<int, array{event_id: mixed, title_bn: mixed, title_en: mixed, organization_id: mixed, organization: mixed, tickets: int, phones: int}>
     */
    public function summary(): Collection
    {
        return TicketLead::query()->join('events', 'events.id', '=', 'fraud_flags.event_id')->join('organizations', 'organizations.id', '=', 'events.organization_id')
            ->whereNull('events.deleted_at')->groupBy('events.id', 'events.title_bn', 'events.title_en', 'events.organization_id', 'organizations.name')
            ->selectRaw('events.id, events.title_bn, events.title_en, events.organization_id, organizations.name as organization, COUNT(DISTINCT fraud_flags.ticket_id) as tickets, COUNT(DISTINCT fraud_flags.message) as phones, MAX(fraud_flags.created_at) as last_at')
            ->orderByDesc('last_at')->limit(200)->toBase()->get()
            ->map(fn (object $e) => [
                'event_id' => $e->id, 'title_bn' => $e->title_bn, 'title_en' => $e->title_en,
                'organization_id' => $e->organization_id, 'organization' => $e->organization,
                'tickets' => (int) $e->tickets, 'phones' => (int) $e->phones,
            ]);
    }
}
