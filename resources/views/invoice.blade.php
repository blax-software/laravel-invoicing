{{--
    Invoice PDF template — rendered by Blax\Invoicing\Services\InvoicePdfRenderer.
    Publish with `php artisan vendor:publish --tag=invoicing-views` to customise.

    Available: $invoice, $seller, $buyer, $lines, $money(cents), $quantity(float),
    $percent(bp), $issuedAt, $dueAt, $serviceDate, $taxBreakdown, $smallBusiness,
    $smallBusinessNote, $logo (data URI or null), $font, $locale, $title (document name by
    kind), $isCorrection, $correctsNumber, $correctsDate, $reason, $taxNotes (legal sentences of
    the tax regime, list of strings).
--}}
<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $invoice->number }}</title>
    <style>
        @page { margin: 22mm 18mm 36mm 18mm; }
        * { box-sizing: border-box; }
        body { font-family: "{{ $font }}", "DejaVu Sans", sans-serif; font-size: 10pt; color: #1a1a1a; line-height: 1.4; margin: 0; }
        table { border-collapse: collapse; width: 100%; }
        .muted { color: #666; }
        .small { font-size: 8.5pt; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .header { width: 100%; margin-bottom: 14mm; }
        .header td { vertical-align: top; }
        .logo { max-height: 22mm; max-width: 60mm; }
        .seller-name { font-size: 13pt; font-weight: bold; }
        .addr { margin-top: 6mm; }
        .buyer { font-size: 10.5pt; }
        .meta { width: 82mm; float: right; }
        .meta td { padding: 1mm 0; }
        .meta td:first-child { color: #666; padding-right: 3mm; white-space: nowrap; }
        h1 { font-size: 18pt; margin: 0 0 4mm 0; letter-spacing: 0.02em; }
        .cancelled { color: #b00020; font-weight: bold; font-size: 12pt; margin-left: 6mm; }
        .lines { margin-top: 10mm; }
        .lines th { text-align: left; border-bottom: 1.5pt solid #1a1a1a; padding: 2mm 1.5mm; font-size: 9pt; text-transform: uppercase; letter-spacing: 0.04em; }
        .lines td { border-bottom: 0.4pt solid #ccc; padding: 2.2mm 1.5mm; vertical-align: top; }
        .lines th.right, .lines td.right { text-align: right; }
        .totals { width: 80mm; margin-left: auto; margin-top: 6mm; }
        .totals td { padding: 1.4mm 1.5mm; }
        .totals tr.grand td { border-top: 1.5pt solid #1a1a1a; font-weight: bold; font-size: 11.5pt; padding-top: 2.5mm; }
        .note { margin-top: 8mm; }
        .footer { position: fixed; bottom: 0; left: 0; right: 0; border-top: 0.4pt solid #ccc; padding-top: 2.5mm; font-size: 8pt; color: #666; }
        .footer td { vertical-align: top; width: 33%; }
        .pagenum { text-align: right; }
    </style>
</head>
<body>

<table class="header">
    <tr>
        <td style="width: 55%;">
            @if ($logo)
                <img class="logo" src="{{ $logo }}" alt="{{ $seller['name'] ?? '' }}"><br>
            @endif
            <div class="seller-name">{{ $seller['name'] ?? '' }}</div>
            <div class="small muted">
                {{ $seller['line1'] ?? '' }}@if (!empty($seller['line2'])), {{ $seller['line2'] }}@endif
                @if (!empty($seller['postal_code']) || !empty($seller['city']))
                    · {{ $seller['postal_code'] ?? '' }} {{ $seller['city'] ?? '' }}
                @endif
                @if (!empty($seller['country'])) · {{ $seller['country'] }}@endif
            </div>

            <div class="addr buyer">
                <div class="small muted">{{ __('invoicing::invoice.buyer') }}</div>
                @if (!empty($buyer['name']))<div class="bold">{{ $buyer['name'] }}</div>@endif
                @if (!empty($buyer['line1']))<div>{{ $buyer['line1'] }}</div>@endif
                @if (!empty($buyer['line2']))<div>{{ $buyer['line2'] }}</div>@endif
                @if (!empty($buyer['postal_code']) || !empty($buyer['city']))
                    <div>{{ $buyer['postal_code'] ?? '' }} {{ $buyer['city'] ?? '' }}@if (!empty($buyer['state'])), {{ $buyer['state'] }}@endif</div>
                @endif
                @if (!empty($buyer['country']))<div>{{ $buyer['country'] }}</div>@endif
                @if (!empty($buyer['uid']))<div class="small muted">{{ __('invoicing::invoice.uid') }}: {{ $buyer['uid'] }}</div>@endif
                @if (!empty($buyer['email']))<div class="small muted">{{ $buyer['email'] }}</div>@endif
            </div>
        </td>
        <td style="width: 45%;">
            <h1>
                {{ $title }}
                @if ($invoice->isCancelled())<span class="cancelled">{{ __('invoicing::invoice.cancelled') }}</span>@endif
            </h1>
            <table class="meta">
                <tr><td>{{ __('invoicing::invoice.number') }}</td><td class="bold">{{ $invoice->number ?? '—' }}</td></tr>
                <tr><td>{{ __($isCorrection ? 'invoicing::invoice.document_date' : 'invoicing::invoice.date') }}</td><td>{{ $issuedAt ?? '—' }}</td></tr>
                @if ($correctsNumber)
                    <tr><td>{{ __('invoicing::invoice.corrects') }}</td><td>{{ $correctsNumber }}@if ($correctsDate) ({{ $correctsDate }})@endif</td></tr>
                @endif
                @if ($serviceDate)<tr><td>{{ __('invoicing::invoice.service_date') }}</td><td>{{ $serviceDate }}</td></tr>@endif
                @if ($dueAt)<tr><td>{{ __('invoicing::invoice.due') }}</td><td>{{ $dueAt }}</td></tr>@endif
                @if (!empty($invoice->meta['order_reference']))
                    <tr><td>{{ __('invoicing::invoice.order') }}</td><td>{{ $invoice->meta['order_reference'] }}</td></tr>
                @endif
                @if (!empty($seller['uid']))<tr><td>{{ __('invoicing::invoice.uid') }}</td><td>{{ $seller['uid'] }}</td></tr>@endif
            </table>
        </td>
    </tr>
</table>

<table class="lines">
    <thead>
        <tr>
            <th style="width: 6%;">#</th>
            <th>{{ __('invoicing::invoice.description') }}</th>
            <th class="right" style="width: 10%;">{{ __('invoicing::invoice.qty') }}</th>
            <th class="right" style="width: 17%;">{{ __('invoicing::invoice.unit_price') }}</th>
            @unless ($smallBusiness)
                <th class="right" style="width: 10%;">{{ __('invoicing::invoice.vat') }}</th>
            @endunless
            <th class="right" style="width: 18%;">{{ $smallBusiness ? __('invoicing::invoice.total') : __('invoicing::invoice.net') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($lines as $line)
            <tr>
                <td class="muted">{{ $loop->iteration }}</td>
                <td>{{ $line->description }}</td>
                <td class="right">{{ $quantity($line->quantity) }}</td>
                <td class="right">{{ $money($line->unit_net) }}</td>
                @unless ($smallBusiness)
                    <td class="right">{{ $percent($line->tax_rate) }} %</td>
                @endunless
                <td class="right">{{ $money($line->line_net) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="totals">
    @if ($smallBusiness)
        <tr class="grand">
            <td>{{ __('invoicing::invoice.total') }}</td>
            <td class="right">{{ $money($invoice->total_gross) }}</td>
        </tr>
    @else
        <tr>
            <td>{{ __('invoicing::invoice.subtotal') }}</td>
            <td class="right">{{ $money($invoice->subtotal_net) }}</td>
        </tr>
        @foreach ($taxBreakdown as $row)
            <tr>
                <td>{{ __('invoicing::invoice.vat_rate', ['rate' => $row['percent']]) }}</td>
                <td class="right">{{ $row['tax'] }}</td>
            </tr>
        @endforeach
        <tr class="grand">
            <td>{{ __('invoicing::invoice.total') }} ({{ __('invoicing::invoice.gross') }})</td>
            <td class="right">{{ $money($invoice->total_gross) }}</td>
        </tr>
    @endif
</table>

<div class="note">
    @if ($smallBusiness && $smallBusinessNote)
        <p class="small">{{ $smallBusinessNote }}</p>
    @endif

    @foreach ($taxNotes as $taxNote)
        <p class="small">{{ $taxNote }}</p>
    @endforeach

    @if ($dueAt)
        <p>{{ __('invoicing::invoice.payment_terms', ['total' => $money($invoice->total_gross), 'due' => $dueAt]) }}</p>
    @endif

    @if ($invoice->notes)
        <p class="small"><span class="muted">{{ __('invoicing::invoice.notes') }}:</span> {!! nl2br(e($invoice->notes)) !!}</p>
    @endif

    @if ($isCorrection && $reason)
        <p class="small"><span class="muted">{{ __('invoicing::invoice.reason') }}:</span> {{ $reason }}</p>
    @endif

    @unless ($isCorrection)
        <p>{{ __('invoicing::invoice.thank_you') }}</p>
    @endunless
</div>

<table class="footer">
    <tr>
        <td>
            <div class="bold">{{ $seller['name'] ?? '' }}</div>
            <div>{{ $seller['line1'] ?? '' }}</div>
            <div>{{ $seller['postal_code'] ?? '' }} {{ $seller['city'] ?? '' }}@if (!empty($seller['country'])), {{ $seller['country'] }}@endif</div>
            @if (!empty($seller['register']))<div>{{ $seller['register'] }}</div>@endif
            @if (!empty($seller['uid']))<div>{{ __('invoicing::invoice.uid') }}: {{ $seller['uid'] }}</div>@endif
        </td>
        <td>
            @if (!empty($seller['iban']) || !empty($seller['bic']))
                <div class="bold">{{ __('invoicing::invoice.bank_details') }}</div>
                @if (!empty($seller['iban']))<div>{{ __('invoicing::invoice.iban') }}: {{ $seller['iban'] }}</div>@endif
                @if (!empty($seller['bic']))<div>{{ __('invoicing::invoice.bic') }}: {{ $seller['bic'] }}</div>@endif
            @endif
        </td>
        <td class="pagenum">
            @if (!empty($seller['email']))<div>{{ $seller['email'] }}</div>@endif
            @if (!empty($seller['phone']))<div>{{ $seller['phone'] }}</div>@endif
        </td>
    </tr>
</table>

</body>
</html>
