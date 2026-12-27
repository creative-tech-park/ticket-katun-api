<?php

namespace App\Services;

use App\Enums\ScanResult;
use App\Enums\TicketChannel;
use App\Enums\TicketStatus;
use App\Exceptions\ApiException;
use App\Exceptions\TokenException;
use App\Models\ScanLog;
use App\Models\ScannerDevice;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Audit;
use App\Support\Phone;
use App\Support\TicketToken;

/** Seller activation of printed tickets (spec §10.1). */
final class ActivationService
{
    public function __construct(
        private readonly TicketVerifier $verifier,
        private readonly TicketStateMachine $machine,
        private readonly StaffAccess $access,
        private readonly TicketPresenter $presenter,
        private readonly Notifier $notifier,
        private readonly CheckinService $checkin,
    ) {}

    /** Look up a printed ticket for the Sell screen. Never changes state. */
    public function lookup(User $user, ?ScannerDevice $device, ?string $token, ?string $eventId, ?int $serial, ?string $manualCode, ?string $ip): array
    {
        try {
            $ticket = $token !== null
                ? $this->resolveForSale($token)
                : $this->checkin->resolveManual((string) $eventId, (int) $serial, (string) $manualCode);
        } catch (TokenException $e) {
            $this->log(null, null, $user, $device, $e->reason, $ip, $token === null);

            return ['result' => $e->reason->value, 'color' => 'red'];
        }

        $allowed = $this->access->mayActivate($user, $ticket);
        $this->log($ticket->event_id, $ticket->id, $user, $device, $allowed ? ScanResult::ValidPending : ScanResult::NotAllowed, $ip, $token === null);

        return [
            'result' => $allowed ? ($ticket->status === TicketStatus::Inactive ? 'can_activate' : 'not_inactive') : 'not_allowed',
            'allowed' => $allowed,
            'ticket' => $this->presenter->forStaff($ticket),
            'price' => $ticket->event->isInvitation($ticket->ticket_type_id) ? 0 : $ticket->ticketType->price_paisa,
            'invitation' => $ticket->event->isInvitation($ticket->ticket_type_id),
            'allow_discount' => (bool) $ticket->event->setting('allow_seller_discount'),
        ];
    }

    /**
     * The seller holds the paper ticket, so either of its QR codes identifies it: the "Entry" one or
     * the public "Verify" one (sellers often scan the left, Verify, code). Selling still needs the
     * ticket to be inactive and inside this seller's range; the gate accepts only the Entry code.
     *
     * @throws TokenException
     */
    private function resolveForSale(string $token): Ticket
    {
        try {
            return $this->verifier->resolve($token, TicketToken::FORMAT_ENTRY);
        } catch (TokenException $e) {
            if ($e->reason === ScanResult::InvalidSignature
                && app(TicketToken::class)->signedFormat(TicketToken::extractFromScan($token)) === TicketToken::FORMAT_VERIFY) {
                return $this->verifier->resolve($token, TicketToken::FORMAT_VERIFY);
            }
            throw $e;
        }
    }

    public function activate(User $user, ?ScannerDevice $device, string $ticketId, array $data, ?string $ip): array
    {
        $ticket = Ticket::query()->withoutGlobalScopes()->with(['event', 'ticketType'])->find($ticketId);
        if (! $ticket) {
            throw ApiException::notFound('Ticket not found.');
        }
        if ($ticket->channel !== TicketChannel::Offline) {
            throw new ApiException('NOT_OFFLINE_TICKET', 'Online tickets are activated by payment only.', 422);
        }
        if (! $this->access->mayActivate($user, $ticket)) {
            $this->log($ticket->event_id, $ticket->id, $user, $device, ScanResult::NotAllowed, $ip);
            throw ApiException::forbidden('This ticket is outside your assigned serial range.');
        }

        // An invitation is free whatever the app sends (an older copy of the seller app may still send a price).
        $invitation = $ticket->event->isInvitation($ticket->ticket_type_id);
        if ($invitation) {
            $data = array_merge($data, ['amount_paisa' => 0, 'sale_method' => 'other']);
        }
        $price = $invitation ? 0 : (int) $ticket->ticketType->price_paisa;
        $amount = array_key_exists('amount_paisa', $data) && $data['amount_paisa'] !== null ? (int) $data['amount_paisa'] : $price;
        if ($amount !== $price && ! $ticket->event->setting('allow_seller_discount')) {
            throw new ApiException('AMOUNT_NOT_ALLOWED', 'The amount must equal the ticket price.', 422);
        }
        if ($amount > $price || $amount < 0) {
            throw new ApiException('AMOUNT_NOT_ALLOWED', 'The amount cannot exceed the ticket price.', 422);
        }

        // Every offline sale is tied to a phone number: the customer's, or the seller's own.
        $phone = Phone::local((string) ($data['buyer_phone'] ?? ''));
        if (! $phone) {
            throw new ApiException('INVALID_PHONE', 'Enter the customer\'s mobile number (01XXXXXXXXX). If they will not share it, enter your own.', 422);
        }

        $won = $this->machine->activate($ticket->id, [
            'sold_at' => now(),
            'sold_by_user_id' => $user->id,
            'activated_by' => $user->id,
            'sale_method' => $data['sale_method'],
            'sale_amount_paisa' => $amount,
            ...($invitation ? ['payment_status' => 'complimentary'] : []),
            'holder_name' => $data['buyer_name'] ?? $ticket->holder_name, // keep a name the organizer wrote on it earlier
            'holder_phone' => encrypt($phone, false),
            'holder_phone_hash' => Phone::hash($phone),
            'holder_phone_masked' => Phone::mask($phone),
        ]);

        $ticket->refresh()->load(['seller', 'usedGate']);
        if (! $won) {
            $this->log($ticket->event_id, $ticket->id, $user, $device, ScanResult::NotInactive, $ip);

            return ['result' => 'not_inactive', 'color' => 'red', 'ticket' => $this->presenter->forStaff($ticket)];
        }

        $this->log($ticket->event_id, $ticket->id, $user, $device, ScanResult::Activated, $ip);
        Audit::record('ticket.activate', $ticket, ['status' => 'inactive'], ['status' => 'active', 'serial' => $ticket->serial, 'sale_method' => $data['sale_method'], 'amount_paisa' => $amount], $ticket->event->organization_id);

        if ($ticket->event->setting('send_activation_sms')) {
            $this->notifier->ticketActivated($ticket, $phone);
        }

        return ['result' => 'activated', 'color' => 'green', 'ticket' => $this->presenter->forStaff($ticket)];
    }

    private function log(?string $eventId, ?string $ticketId, User $user, ?ScannerDevice $device, ScanResult $result, ?string $ip, bool $manual = false): void
    {
        ScanLog::create([
            'event_id' => $eventId, 'ticket_id' => $ticketId, 'user_id' => $user->id, 'device_id' => $device?->id,
            'method' => $manual ? 'manual' : 'qr', 'kind' => 'sell', 'result' => $result->value, 'ip' => $ip,
        ]);
    }
}
