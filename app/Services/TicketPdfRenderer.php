<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketBatch;
use App\Support\EventSettings;
use App\Support\Mask;
use App\Support\Money;
use App\Support\Phone;
use App\Support\TicketNotice;
use App\Support\TicketToken;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;

/**
 * Printable tickets with mPDF + OTL so Bangla conjuncts shape correctly (spec §9.3, §9.4).
 */
final class TicketPdfRenderer
{
    public function __construct(
        private readonly TicketToken $tokens,
        private readonly QrRenderer $qr,
        private readonly TicketPresenter $presenter,
    ) {}

    public function mpdf(): Mpdf
    {
        $tmp = storage_path('app/mpdf');
        if (! is_dir($tmp)) {
            mkdir($tmp, 0775, true);
        }
        $fontDirs = (new ConfigVariables)->getDefaults()['fontDir'];
        $fontData = (new FontVariables)->getDefaults()['fontdata'];

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'orientation' => 'P',
            'margin_left' => 5, 'margin_right' => 5, 'margin_top' => 5, 'margin_bottom' => 5,
            'margin_header' => 0, 'margin_footer' => 0,
            'tempDir' => $tmp,
            'fontDir' => array_merge($fontDirs, [resource_path('fonts')]),
            'fontdata' => $fontData + [
                'hindsiliguri' => ['R' => 'HindSiliguri-Regular.ttf', 'B' => 'HindSiliguri-Bold.ttf', 'useOTL' => 0xFF],
                'notosans' => ['R' => 'NotoSans-Regular.ttf', 'B' => 'NotoSans-Bold.ttf'],
            ],
            'default_font' => 'notosans',
            'autoScriptToLang' => false,
            'autoLangToFont' => false,
        ]);
        $mpdf->SetCreator('TicketKatun');
        $mpdf->SetDisplayMode('fullpage');

        return $mpdf;
    }

    /** One PDF for a chunk of offline tickets: one or two tickets per A4 sheet. */
    public function renderBatchChunk(TicketBatch $batch, Collection $tickets): string
    {
        $event = Event::query()->withoutGlobalScopes()->with(['venue.city', 'organization'])->findOrFail($batch->event_id);
        $perPage = EventSettings::perPage($batch->layout);
        $total = $this->presenter->totalFor($event->id);

        $mpdf = $this->mpdf();
        $mpdf->WriteHTML($this->css($event), HTMLParserMode::HEADER_CSS);
        $footer = 'Batch #'.$batch->id.' • Generated '.now('Asia/Dhaka')->format('j M Y').' for '.$event->organization->name;
        $gap = 4.0; // mm between slots, the dashed cut line runs through the middle
        $slot = (287 - ($perPage - 1) * $gap) / $perPage;
        foreach ($tickets->values()->chunk($perPage) as $p => $pageTickets) {
            if ($p > 0) {
                $mpdf->AddPage();
            }
            $html = '';
            foreach ($pageTickets->values() as $i => $ticket) {
                $top = 5 + $i * ($slot + $gap);
                $html .= $this->ticketAt($event, $ticket, $total, 5, $top, 200, $slot, $perPage === 2, '0.4mm solid #222', $footer);
                if ($i < $perPage - 1) {
                    $cut = $top + $slot + $gap / 2;
                    $html .= '<div style="position:absolute; left:0; top:'.round($cut, 2).'mm; width:210mm; height:0; border-top:0.3mm dashed #888;"></div>'
                        .'<div style="position:absolute; left:3mm; top:'.round($cut - 2.2, 2).'mm; font-family:dejavusans; font-size:8pt; color:#888;">✂</div>';
                }
            }
            $mpdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
        }

        return $mpdf->Output('', 'S');
    }

    /** Buyer PDF: one ticket per A4 page (§9.4). */
    public function renderOrder(Order $order): string
    {
        $tickets = Ticket::query()->withoutGlobalScopes()->where('order_id', $order->id)->whereIn('status', ['active', 'used'])->with('ticketType')->orderBy('serial')->get();

        return $this->renderETickets($order, $tickets);
    }

    /**
     * E-tickets (one per A4 page) for an order's tickets.
     *
     * @param  Collection<int, Ticket>  $tickets
     */
    public function renderETickets(Order $order, Collection $tickets): string
    {
        $event = Event::query()->withoutGlobalScopes()->with(['venue.city', 'organization'])->findOrFail($order->event_id);
        $total = $this->presenter->totalFor($event->id);

        $mpdf = $this->mpdf();
        $mpdf->SetTitle('TicketKatun e-ticket '.$order->code);
        $mpdf->WriteHTML($this->css($event), HTMLParserMode::HEADER_CSS);
        foreach ($tickets->values() as $i => $ticket) {
            if ($i > 0) {
                $mpdf->AddPage();
            }
            $holder = ['name' => $order->buyer_name, 'phone' => $order->buyer_phone_masked, 'email' => Mask::email($order->buyer_email), 'order' => $order->code];
            $mpdf->WriteHTML($this->ticketAt($event, $ticket, $total, 15, 13, 180, 215, false, '0.35mm solid #D5D9E3',
                'Order '.$order->code.' • Issued to '.$order->buyer_name, $holder), HTMLParserMode::HTML_BODY);
        }

        return $mpdf->Output('', 'S');
    }

    private function css(Event $event): string
    {
        // Brand colours from the logo pack: Ink Black #141414, Katun Red (text-safe shade #D02A14).
        $accent = $event->setting('accent_color') ?: '#D02A14';

        return <<<CSS
            body { font-family: notosans; font-size: 9pt; color: #1A1A1A; }
            .bn { font-family: hindsiliguri; }
            .t { width: 100%; border-collapse: collapse; }
            .orgname { font-weight: bold; font-size: 11pt; color: #141414; }
            .tagline { font-size: 6.8pt; color: #6B7280; letter-spacing: 0.2pt; }
            .title-en { font-weight: bold; font-size: 17pt; color: #141414; }
            .title-bn { font-family: hindsiliguri; font-weight: bold; font-size: 12pt; color: #444444; }
            .label { color: #6B7280; font-size: 6.8pt; text-transform: uppercase; letter-spacing: 0.6pt; }
            .value { font-weight: bold; font-size: 10.5pt; color: #1A1A1A; }
            .muted { color: #6B7280; font-size: 7.5pt; }
            .serial { font-weight: bold; font-size: 15pt; color: #141414; }
            .type { font-weight: bold; font-size: 11pt; color: {$accent}; }
            .code { font-family: dejavusansmono; font-weight: bold; font-size: 12pt; letter-spacing: 1.5pt; color: #141414; }
            .rules { font-size: 7.4pt; color: #374151; line-height: 1.35; }
            .rules-title { font-weight: bold; font-size: 8.5pt; color: #141414; }
            .box { background-color: #F7F6F4; border: 0.25mm solid #E7E5E2; }
            .pill { background-color: {$accent}; color: #ffffff; font-weight: bold; font-size: 7.5pt; }
            CSS;
    }

    /** Converts a public-disk image (WebP/PNG/JPEG) to a cached PNG path mPDF can embed, or null. */
    public function logoPath(?string $publicPath): ?string
    {
        if (! $publicPath || str_starts_with($publicPath, 'http')) {
            return null;
        }
        $disk = Storage::disk('public');
        if (! $disk->exists($publicPath)) {
            return null;
        }
        $src = $disk->path($publicPath);
        $out = storage_path('app/mpdf/logos/'.md5($publicPath.'|'.filemtime($src)).'.png');
        if (is_file($out)) {
            return $out;
        }
        $img = @imagecreatefromstring((string) file_get_contents($src));
        if (! $img) {
            return null;
        }
        @mkdir(dirname($out), 0775, true);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagepng($img, $out, 6);
        imagedestroy($img);

        return $out;
    }

    private function platformLogo(float $heightMm): string
    {
        $path = $this->logoPath(Setting::get('logo_pdf_path')) ?? $this->logoPath(Setting::get('logo_path'));
        if ($path) {
            return '<img src="'.e($path).'" style="height:'.$heightMm.'mm;" />';
        }

        // Official logo (black "ticket", red "katun") on the white header.
        return '<img src="'.e(resource_path('brand/logo.svg')).'" style="height:'.$heightMm.'mm;" />';
    }

    private function organizerLogo(Event $event, float $heightMm): string
    {
        $path = $this->logoPath($event->organization->logo_path);

        return $path
            ? '<img src="'.e($path).'" style="height:'.$heightMm.'mm;max-width:70mm;" />'
            : '<span class="orgname'.(self::hasBangla($event->organization->name) ? ' bn' : '').'">'.e($event->organization->name).'</span>';
    }

    /** Captions go in their own table row: beside an image, mPDF pulls the first letters up next to it. */
    private function qrImage(string $data, int $sizeMm): string
    {
        return '<img src="'.$this->qr->dataUri($data).'" style="width:'.$sizeMm.'mm;height:'.$sizeMm.'mm" />';
    }

    private static function hasBangla(string $text): bool
    {
        return (bool) preg_match('/[\x{0980}-\x{09FF}]/u', $text);
    }

    /** One fixed zone on the page (mm). $fit shrinks its text when there is too much of it. */
    private function zone(float $x, float $y, float $w, float $h, string $html, bool $fit = true, string $style = ''): string
    {
        return sprintf('<div style="position:absolute; left:%.2Fmm; top:%.2Fmm; width:%.2Fmm; height:%.2Fmm;%s%s">%s</div>', $x, $y, $w, $h, $fit ? ' overflow:auto;' : '', $style, $html);
    }

    /**
     * Draws one ticket in the frame x, y, w, h (mm). Header, details, QR and terms are separate zones:
     * long text only shrinks its own zone, so the QR always keeps its full, scannable size.
     *
     * @param  bool  $tight  two tickets per A4 sheet
     * @param  array{name?: ?string, phone?: ?string, email?: ?string, order?: ?string}|null  $holder
     */
    private function ticketAt(Event $event, Ticket $ticket, int $total, float $x, float $y, float $w, float $h, bool $tight, string $border, string $footer, ?array $holder = null): string
    {
        $headH = $tight ? 14.0 : 18.0;
        $midH = $tight ? 57.0 : 84.0;
        $entryToken = $this->tokens->issue($ticket);
        if ($event->setting('qr_mode') === 'dual') {
            $size = $tight ? 40 : ($w < 200 ? 50 : 56);
            $qrW = $size * 2 + 8;
            $qrHtml = '<table class="t"><tr>'
                .'<td style="text-align:center">'.$this->qrImage($this->tokens->verifyUrl($ticket), $size).'</td>'
                .'<td style="text-align:center">'.$this->qrImage($entryToken, $size).'</td>'
                .'</tr><tr>'
                .'<td class="muted" style="text-align:center">Verify / <span class="bn">যাচাই</span></td>'
                .'<td class="muted" style="text-align:center">Entry (gate only)</td>'
                .'</tr></table>';
        } else {
            $size = $tight ? 47 : ($w < 200 ? 62 : 66);
            $qrW = $size + 10;
            $qrHtml = '<table class="t"><tr><td style="text-align:center">'.$this->qrImage(config('ticketkatun.public_base_url').'/t/'.$entryToken, $size).'</td></tr>'
                .'<tr><td class="muted" style="text-align:center">Scan to verify • <span class="bn">স্ক্যান করে যাচাই করুন</span></td></tr></table>';
        }
        $qrY = $y + $headH + ($midH - $size - 5) / 2;

        $type = $ticket->ticketType;
        $start = $event->starts_at->copy()->timezone($event->timezone);
        $doors = $event->doors_open_at?->copy()->timezone($event->timezone);
        $venue = $event->venue ? e($event->venue->name.($event->venue->city ? ', '.$event->venue->city->name_en : '')) : '';
        $helpline = e((string) (Phone::display($event->setting('helpline') ?? $event->organization->phone) ?? $event->organization->phone ?? ''));
        $serial = e($ticket->serialLabel($total));
        $manual = e($this->presenter->manualCode($ticket));
        // Printed tickets only: the organizer may leave the price out or print an invitation (Ticket types).
        $display = $ticket->channel->value === 'offline' ? $event->priceDisplay($ticket->ticket_type_id) : 'show';
        $price = str_replace('৳', '<span class="bn">৳</span>', e(Money::format((int) $type->price_paisa)));
        $holderName = $holder['name'] ?? $ticket->holder_name;
        $holderPhone = $holder['phone'] ?? $ticket->holder_phone_masked;
        $holderEmail = $holder['email'] ?? $ticket->holder_email_masked;
        // Name, phone and e-mail each on their own line.
        $holderLines = array_values(array_filter([
            $holderName ? '<div class="value">'.e((string) $holderName).'</div>' : null,
            $holderPhone ? '<div class="muted" style="font-size:9pt;font-weight:bold">'.e((string) $holderPhone).'</div>' : null,
            $holderEmail ? '<div class="muted" style="font-size:8.5pt">'.e((string) $holderEmail).'</div>' : null,
        ]));
        $support = e((string) Setting::get('contact_phone')).' • '.e((string) Setting::get('contact_email'));

        // White header: organizer on the left, TicketKatun + tagline on the right.
        $head = '<table class="t"><tr>'
            .'<td style="vertical-align:middle;">'.$this->organizerLogo($event, $tight ? 8.5 : 11).'</td>'
            .'<td style="vertical-align:middle;text-align:right;">'.$this->platformLogo($tight ? 6 : 7.5)
            .'<div class="tagline">'.e(TicketNotice::tagline()).'</div></td>'
            .'</tr></table>';

        $cell = fn (string $label, string $value) => '<td style="padding:1.2mm 3mm 1.2mm 0;vertical-align:top;"><div class="label">'.$label.'</div><div class="value">'.$value.'</div></td>';
        $details = '<table class="t" style="margin-top:'.($tight ? 1.5 : 3).'mm"><tr>'
            .$cell('Date', e($start->format('D, j M Y')))
            .$cell('Time', e($start->format('g:i A')).($doors ? '<span class="muted"> (doors '.e($doors->format('g:i A')).')</span>' : ''))
            .'</tr><tr>'
            .$cell('Ticket', '<span class="type">'.e($type->name_en).'</span> <span class="bn" style="font-size:9pt;color:#6B7280">'.e($type->name_bn).'</span>')
            .match ($display) {
                'hide' => '<td></td>',
                'invitation' => $cell('Category', 'INVITATION <span class="bn" style="font-size:9pt">আমন্ত্রণপত্র</span>'),
                default => $cell('Price', $price),
            }
        .'</tr><tr>'
        .$cell('Ticket no.', '<span class="serial">'.$serial.'</span>')
        .$cell('Code', '<span class="code">'.$manual.'</span>')
        .'</tr>'
        .(($holderLines || ! empty($holder['order'])) ? '<tr>'
            .'<td style="padding:1.2mm 3mm 1.2mm 0;vertical-align:top;"><div class="label">Holder</div>'.($holderLines ? implode('', $holderLines) : '<div class="value">—</div>').'</td>'
            .$cell('Order', e((string) ($holder['order'] ?? '—')))
            .'</tr>' : '')
        .'</table>';

        // Platform notice (Admin → Settings → Ticket text), then the organizer's own terms.
        $rules = $this->noticeBox(TicketNotice::get(), $tight)
            .$this->termsBox(TicketNotice::organizerTerms($event->organization), $tight);

        // Offline tickets are printed before they are sold: the buyer checks activation with the seller present.
        $warning = '';
        if ($ticket->channel->value === 'offline' && in_array($ticket->status->value, ['inactive', 'available'], true)) {
            $text = $display === 'invitation' ? 'tickets.invitation_warning' : 'tickets.offline_warning';
            $warning = '<div style="border:0.6mm solid #B91C1C;background:#FEF2F2;padding:'.($tight ? '1.8mm 3.5mm' : '2.5mm 4mm').';">'
                .'<div style="font-weight:bold;color:#B91C1C;font-size:11pt">'.e((string) trans('tickets.offline_warning_title', [], 'en')).' <span class="bn">/ '.e((string) trans('tickets.offline_warning_title', [], 'bn')).'</span></div>'
                .'<div style="font-weight:bold;color:#111827;font-size:8.5pt;margin-top:0.6mm">'.e((string) trans($text, [], 'en')).'</div>'
                .'<div class="bn" style="font-weight:bold;color:#111827;font-size:8.5pt;margin-top:0.4mm">'.e((string) trans($text, [], 'bn')).'</div>'
                .'</div>';
        }

        $details = '<div class="title-en"'.($tight ? ' style="font-size:15pt"' : '').'>'.e($event->title_en).'</div>'
            .'<div class="title-bn">'.e($event->title_bn).'</div>'
            .'<div class="muted" style="margin-top:1mm;font-size:8.5pt">'.$venue.'</div>'.$details;
        $foot = '<div class="muted" style="margin-top:'.($tight ? 1.5 : 3).'mm">'.e((string) trans('tickets.one_entry', [], 'en')).' Organizer helpline: '.$helpline.' • TicketKatun: '.$support.'</div>'
            .'<div class="muted" style="font-size:6pt;margin-top:0.8mm">'.e($footer).'</div>';
        $bodyY = $y + $headH + $midH;

        return $this->zone($x, $y, $w, $h, '', false, ' border:'.$border.';')
            .$this->zone($x + 5, $y + ($tight ? 2 : 3), $w - 10, $headH - ($tight ? 3 : 4), $head)
            .$this->zone($x, $y + $headH, $w, 0, '', false, ' border-top:0.35mm solid #E7E5E2;')
            .$this->zone($x + 5, $y + $headH + ($tight ? 2 : 4), $w - $qrW - 9, $midH - ($tight ? 3 : 5), $details)
            .$this->zone($x + $w - $qrW, $y + $headH + 1.5, 1, $midH - 3, '', false, ' border-left:0.3mm dashed #C9CEDA;')
            .$this->zone($x + $w - $qrW + 1, $qrY, $qrW - 2, $size + 5, $qrHtml, false)
            .$this->zone($x + 5, $bodyY + 1, $w - 10, $y + $h - $bodyY - 2.5, $warning.$rules.$foot);
    }

    /** @param  array{title_en: string, title_bn: string, lines: list<array{en: string, bn: string}>}  $notice */
    private function noticeBox(array $notice, bool $tight): string
    {
        if (! $notice['lines'] && $notice['title_en'] === '' && $notice['title_bn'] === '') {
            return '';
        }
        $li = '';
        foreach ($notice['lines'] as $n => $line) {
            $text = implode('<br/>', array_filter([
                $line['en'] !== '' ? e($line['en']) : null,
                $line['bn'] !== '' ? '<span class="bn">'.e($line['bn']).'</span>' : null,
            ]));
            $li .= '<tr><td style="width:5mm;vertical-align:top;padding:0.5mm 0;"><span class="pill" style="padding:0 1.2mm;">'.($n + 1).'</span></td>'
                .'<td class="rules" style="padding:0.5mm 0;vertical-align:top;">'.$text.'</td></tr>';
        }
        $title = implode(' <span class="bn">• </span>', array_filter([
            $notice['title_en'] !== '' ? e($notice['title_en']) : null,
            $notice['title_bn'] !== '' ? '<span class="bn">'.e($notice['title_bn']).'</span>' : null,
        ]));

        return '<div class="box" style="margin-top:'.($tight ? 2.5 : 4).'mm;padding:'.($tight ? '2mm 3.5mm' : '3mm 4mm').';">'
            .($title !== '' ? '<div class="rules-title">'.$title.'</div>' : '')
            .($li !== '' ? '<table class="t" style="margin-top:1.2mm">'.$li.'</table>' : '').'</div>';
    }

    /** @param  list<string>  $terms */
    private function termsBox(array $terms, bool $tight): string
    {
        if (! $terms) {
            return '';
        }
        $li = '';
        foreach ($terms as $n => $term) {
            $li .= '<tr><td style="width:5mm;vertical-align:top;padding:0.4mm 0;" class="rules">'.($n + 1).'.</td>'
                .'<td class="rules'.(self::hasBangla($term) ? ' bn' : '').'" style="padding:0.4mm 0;vertical-align:top;">'.e($term).'</td></tr>';
        }

        return '<div style="margin-top:'.($tight ? 1.5 : 2.5).'mm;padding:'.($tight ? '1.5mm 3.5mm' : '2.5mm 4mm').';border:0.25mm solid #E7E5E2;">'
            .'<div class="rules-title">Organizer terms <span class="bn">• আয়োজকের শর্তাবলি</span></div>'
            .'<table class="t" style="margin-top:1mm">'.$li.'</table></div>';
    }
}
