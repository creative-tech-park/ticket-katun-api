<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A phone number typed on the page of a printed ticket that was activated without the customer's number.
 *
 * Kept in fraud_flags (type "ticket_lead", always resolved, so it never shows as an alert): the live
 * database needs no change. "message" holds the phone lookup hash, "context" the encrypted number.
 *
 * @property int $id
 * @property string $event_id
 * @property string $ticket_id
 * @property string $message phone hash
 * @property array{phone: string, masked: string, device: ?string, ip: string} $context
 * @property Carbon $created_at
 */
class TicketLead extends Model
{
    public const TYPE = 'ticket_lead';

    protected $table = 'fraud_flags';

    protected $guarded = ['id'];

    protected $attributes = ['type' => self::TYPE];

    protected static function booted(): void
    {
        // resolved_at first: together with event_id it is an index of the table.
        static::addGlobalScope('lead', fn (Builder $q) => $q->whereNotNull('fraud_flags.resolved_at')->where('fraud_flags.type', self::TYPE));
    }

    protected function casts(): array
    {
        return ['context' => 'array', 'resolved_at' => 'datetime'];
    }

    public function phone(): ?string
    {
        try {
            return decrypt($this->context['phone'], false);
        } catch (DecryptException) {
            return null;
        }
    }
}
