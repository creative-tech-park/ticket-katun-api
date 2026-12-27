<?php

namespace App\Models;

use App\Support\Pepper;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** One row each time somebody opens a ticket's page by scanning its QR with any camera. */
class VerifyView extends Model
{
    public const UPDATED_AT = null;

    /**
     * Marks a scan of a replaced (reissued) QR. Kept inside user_agent_hash so the live table needs no
     * new column: "old-qr:" + the first 57 characters of the hash (64 in total, as before).
     */
    public const OLD_QR = 'old-qr:';

    /** Link previews made by chat apps and crawlers are not a person scanning a ticket. */
    private const PREVIEW_BOTS = '~facebookexternalhit|facebot|whatsapp/|telegrambot|twitterbot|slackbot|discordbot|linkedinbot|skypeuripreview|googlebot|bingbot|crawler|spider~i';

    protected $guarded = ['id'];

    public static function record(Ticket $ticket, Request $request, bool $oldQr = false): void
    {
        $agent = (string) $request->userAgent();
        if (preg_match(self::PREVIEW_BOTS, $agent)) {
            return;
        }
        $hash = hash('sha256', $agent);
        static::create([
            'ticket_id' => $ticket->id,
            'ip_hash' => Pepper::hash('ip:'.$request->ip()),
            'user_agent_hash' => $oldQr ? self::OLD_QR.substr($hash, 0, 64 - strlen(self::OLD_QR)) : $hash,
        ]);
    }
}
