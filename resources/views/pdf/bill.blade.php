@php
    $next = !empty($invoice['next']);
    $itemised = !empty($invoice['itemised']);
    $showPaid = !$next || ($itemised && collect($invoice['table'])->sum('paid') > 0);
    $span = $itemised ? ($showPaid ? 4 : 3) : ($next ? 1 : 3);
    // Images in PDFs need the GD extension; without it the PDF is made without the logo.
    $logo = extension_loaded('gd') ? \App\Support\Notices::logoPath() : null;
    $money = function ($n) { return \App\Support\Money::fmt($n); };
@endphp
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $word }} · {{ $invoice['label'] }}</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #1f2333; margin: 26px 32px; }
        .head td { vertical-align: middle; }
        .school { color: #1b0c80; font-size: 20px; font-weight: bold; letter-spacing: 0.5px; }
        .sub { font-size: 11px; color: #3a3d4d; }
        .title { margin-top: 6px; font-size: 13px; font-weight: bold; letter-spacing: 1px; }
        .rule { border-top: 2px solid #1b0c80; margin: 12px 0 14px; }
        .muted { color: #6b6f80; }
        table { width: 100%; border-collapse: collapse; }
        .lines th { text-align: left; font-size: 9.5px; text-transform: uppercase; color: #6b6f80; border-bottom: 1px solid #d9dbe3; padding: 7px 5px; }
        .lines td { border-bottom: 1px solid #eceef3; padding: 7px 5px; }
        .r, .lines .r { text-align: right; }
        .b { font-weight: bold; }
        .fwd { color: #b91c1c; }
        .total td { border-top: 2px solid #1f2333; border-bottom: 0; font-size: 13px; font-weight: bold; padding-top: 9px; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td style="width: 90px;">@if($logo)<img src="{{ $logo }}" style="max-height: 80px; max-width: 85px;">@endif</td>
            <td style="text-align: center;">
                <div class="school">{{ strtoupper($school) }}</div>
                @if($address)<div class="sub"><i>{{ ucwords($address) }}</i></div>@endif
                @if($phone || $email)<div class="sub">{{ collect([$phone, $email])->filter()->implode('  ·  ') }}</div>@endif
                <div class="title">{{ strtoupper($word) }} · {{ strtoupper($invoice['label']) }}</div>
            </td>
            <td style="width: 90px;"></td>
        </tr>
    </table>
    <div class="rule"></div>

    <table style="margin-bottom: 14px;">
        <tr>
            <td><span class="muted">Student</span><br><span class="b">{{ $student }}</span></td>
            @if($parentName)<td class="r"><span class="muted">Parent / guardian</span><br><span class="b">{{ $parentName }}</span></td>@endif
        </tr>
    </table>

    <table class="lines">
        <tr>
            <th>Item</th>
            <th class="r">Amount</th>
            @if($itemised)
                <th class="r">Discount</th>@if($showPaid)<th class="r">Paid</th>@endif<th class="r">To pay</th>
            @elseif(!$next)
                <th class="r">Paid</th><th class="r">Balance</th>
            @endif
        </tr>
        @foreach($invoice['table'] as $r)
            <tr class="{{ !empty($r['forward']) ? 'fwd' : '' }} {{ !empty($r['subtotal']) ? 'b' : '' }}">
                <td>{{ $r['label'] }}</td>
                <td class="r">{{ empty($r['credit']) ? $money($r['gross'] ?? $r['amount']) : '' }}</td>
                @if($itemised)<td class="r">{{ ($r['discount'] ?? 0) > 0 ? '-'.$money($r['discount']) : '' }}</td>@endif
                @if($showPaid)
                    <td class="r">{{ $r['paid'] ? $money($r['paid']) : '' }}</td>
                @endif
                @if($itemised || !$next)
                    <td class="r">{{ empty($r['credit']) ? $money($r['balance']) : 'Credit '.$money($r['credit']) }}</td>
                @endif
            </tr>
        @endforeach
        @if(($invoice['credit'] ?? 0) > 0)
            <tr><td colspan="{{ $span }}">Credit</td><td class="r">GHS {{ $money($invoice['credit']) }}</td></tr>
        @endif
        @if(!empty($invoice['early']))
            <tr><td colspan="{{ $span }}">Early payment discount</td><td class="r">-{{ $money($invoice['early']['off']) }}</td></tr>
            <tr class="total"><td colspan="{{ $span }}">Pay by {{ $invoice['early']['by'] }}</td><td class="r">GHS {{ $money($invoice['early']['total']) }}</td></tr>
            <tr><td colspan="{{ $span }}" class="b">After {{ $invoice['early']['by'] }}</td><td class="r b">GHS {{ $money($invoice['early']['after']) }}</td></tr>
        @else
            <tr class="total"><td colspan="{{ $span }}">Total due</td><td class="r">GHS {{ $money($invoice['total']) }}</td></tr>
        @endif
    </table>
    @if($itemised)<p class="muted" style="margin: 10px 5px 0;">Discount: {{ $invoice['itemised'] }}</p>@endif

    @if($instructions)
        <p class="b" style="margin: 22px 0 4px;">How to pay</p>
        <p style="margin: 0; white-space: pre-line;">{{ $instructions }}</p>
    @endif
</body>
</html>
