<?php

namespace App\Support;

use App\Models\Organization;
use App\Models\Setting;

/**
 * Text printed on every ticket that admins and organizers can edit:
 *  - the platform notice ("Verify before you buy or enter" + numbered lines, English + Bangla),
 *    edited in Admin → Settings → Ticket text; the defaults come from lang/{en,bn}/tickets.php;
 *  - the tagline under the TicketKatun logo;
 *  - each organizer's own terms, printed right under the notice (Organizer → Organization).
 */
final class TicketNotice
{
    // Limits keep two tickets on one A4 sheet readable: longer text shrinks the block, QR included.
    public const MAX_LINES = 6;

    public const MAX_LINE = 220;

    public const MAX_ORG_TERMS = 6;

    public const MAX_ORG_TERM = 160;

    public const DEFAULT_TAGLINE = 'Your Digital Ticketing Solution';

    /** @return array{title_en: string, title_bn: string, lines: list<array{en: string, bn: string}>} */
    public static function defaults(): array
    {
        $en = (array) trans('tickets.instructions', [], 'en');
        $bn = (array) trans('tickets.instructions', [], 'bn');
        $lines = [];
        foreach (array_values($en) as $i => $line) {
            $lines[] = ['en' => (string) $line, 'bn' => (string) ($bn[$i] ?? '')];
        }

        return [
            'title_en' => (string) trans('tickets.instructions_title', [], 'en'),
            'title_bn' => (string) trans('tickets.instructions_title', [], 'bn'),
            'lines' => $lines,
        ];
    }

    /** The notice as saved by an admin, or the defaults when nothing was saved yet. */
    public static function get(): array
    {
        $saved = Setting::get('ticket_notice');

        return is_array($saved) ? self::clean($saved) : self::defaults();
    }

    public static function tagline(): string
    {
        $t = trim((string) Setting::get('ticket_tagline'));

        return $t !== '' ? $t : self::DEFAULT_TAGLINE;
    }

    public static function rules(): array
    {
        return [
            'ticket_notice' => ['sometimes', 'nullable', 'array'],
            'ticket_notice.title_en' => ['nullable', 'string', 'max:120'],
            'ticket_notice.title_bn' => ['nullable', 'string', 'max:120'],
            'ticket_notice.lines' => ['nullable', 'array', 'max:'.self::MAX_LINES],
            'ticket_notice.lines.*.en' => ['nullable', 'string', 'max:'.self::MAX_LINE],
            'ticket_notice.lines.*.bn' => ['nullable', 'string', 'max:'.self::MAX_LINE],
            'ticket_tagline' => ['sometimes', 'nullable', 'string', 'max:60'],
        ];
    }

    /** Trims everything and drops lines with no text in either language. */
    public static function clean(array $in): array
    {
        $lines = [];
        foreach ((array) ($in['lines'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }
            $en = trim((string) ($line['en'] ?? ''));
            $bn = trim((string) ($line['bn'] ?? ''));
            if ($en !== '' || $bn !== '') {
                $lines[] = ['en' => mb_substr($en, 0, self::MAX_LINE), 'bn' => mb_substr($bn, 0, self::MAX_LINE)];
            }
        }

        return [
            'title_en' => mb_substr(trim((string) ($in['title_en'] ?? '')), 0, 120),
            'title_bn' => mb_substr(trim((string) ($in['title_bn'] ?? '')), 0, 120),
            'lines' => array_slice($lines, 0, self::MAX_LINES),
        ];
    }

    /** @return list<string> */
    public static function organizerTerms(Organization $org): array
    {
        return self::cleanTerms((array) ($org->settings['ticket_terms'] ?? []));
    }

    /** @return list<string> */
    public static function cleanTerms(array $terms): array
    {
        $out = [];
        foreach ($terms as $t) {
            $t = trim((string) (is_scalar($t) ? $t : ''));
            if ($t !== '') {
                $out[] = mb_substr($t, 0, self::MAX_ORG_TERM);
            }
        }

        return array_slice($out, 0, self::MAX_ORG_TERMS);
    }
}
