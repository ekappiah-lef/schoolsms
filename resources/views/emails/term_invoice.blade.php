<!doctype html>
<html>
<body style="margin:0;padding:24px;background:#f4f5fb;font-family:Arial,Helvetica,sans-serif;color:#131b2e;">
@php($cell = 'padding:9px 12px;border-top:1px solid #e5e7eb;')
@php($num = $cell.'white-space:nowrap;')
@php($next = !empty($invoice['next']))
@php($itemised = !empty($invoice['itemised']))
@php($showPaid = !$next || ($itemised && collect($invoice['table'])->sum('paid') > 0))
@php($span = $itemised ? ($showPaid ? 4 : 3) : ($next ? 1 : 3))
@php($logo = \App\Support\Notices::logoPath())
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;margin:0 auto;background:#ffffff;border-radius:8px;">
    <tr><td style="padding:28px 32px 8px;">
        @if($logo && isset($message))
            <img src="{{ $message->embed($logo) }}" alt="{{ $school }}" style="height:56px;width:auto;display:block;margin-bottom:12px;">
        @endif
        <div style="font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#4f46e5;font-weight:bold;">{{ $school }}</div>
        <h1 style="font-size:20px;margin:12px 0 0;">{{ $next ? 'Bill' : 'Invoice' }} for {{ $student }}</h1>
        <div style="font-size:14px;color:#777587;margin-top:4px;">{{ $invoice['label'] }}</div>
    </td></tr>
    <tr><td style="padding:12px 32px 28px;font-size:14px;line-height:22px;color:#464555;">
        <p style="margin:0 0 16px;">Dear {{ $parentName ?: 'Parent/Guardian' }}, here is {{ $student }}'s {{ $next ? 'bill' : 'invoice' }} for {{ $invoice['label'] }}.</p>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;border:1px solid #eceaf4;border-radius:6px;">
            <tr style="background:#f7f7fc;font-size:12px;color:#777587;">
                <td style="padding:8px 12px;font-weight:bold;color:#374151;">Item</td><td align="right" style="padding:8px 12px;font-weight:bold;color:#374151;">Amount</td>@if($itemised)<td align="right" style="padding:8px 12px;font-weight:bold;color:#374151;">Discount</td>@endif @if($showPaid)<td align="right" style="padding:8px 12px;font-weight:bold;color:#374151;">Paid</td>@endif @if($itemised || !$next)<td align="right" style="padding:8px 12px;font-weight:bold;color:#374151;">{{ $itemised ? 'To pay' : 'Balance' }}</td>@endif
            </tr>
            @foreach($invoice['table'] as $i => $r)
                @if(!empty($r['forward']) && empty($invoice['table'][$i - 1]['forward'] ?? null))
                    <tr><td colspan="{{ $span + 1 }}" style="padding:7px 12px;border-top:1px solid #eceaf4;background:#fef2f2;color:#b91c1c;font-size:11px;font-weight:bold;letter-spacing:1px;">BALANCE BROUGHT FORWARD</td></tr>
                @endif
                <tr style="{{ !empty($r['forward']) ? 'color:#b91c1c;' : 'color:#111827;' }}{{ !empty($r['subtotal']) ? 'font-weight:bold;background:#f3f4f6;' : '' }}">
                    <td style="{{ $cell }}">{{ $r['label'] }}</td>
                    <td align="right" style="{{ $num }}">{{ empty($r['credit']) ? \App\Support\Money::fmt($r['gross'] ?? $r['amount']) : '' }}</td>
                    @if($itemised)<td align="right" style="{{ $num }}">{{ ($r['discount'] ?? 0) > 0 ? '-'.\App\Support\Money::fmt($r['discount']) : '' }}</td>@endif
                    @if($showPaid)
                    <td align="right" style="{{ $num }}">{{ $r['paid'] && empty($r['item']) ? \App\Support\Money::fmt($r['paid']) : '' }}</td>
                    @endif
                    @if($itemised || !$next)
                    <td align="right" style="{{ $num }}">{{ !empty($r['item']) ? ($showPaid ? '' : \App\Support\Money::fmt($r['amount'])) : (empty($r['credit']) ? \App\Support\Money::fmt($r['balance']) : 'Credit '.\App\Support\Money::fmt($r['credit'])) }}</td>
                    @endif
                </tr>
            @endforeach
            @if(($invoice['credit'] ?? 0) > 0)
                <tr><td colspan="{{ $span }}" style="{{ $cell }}">Credit</td><td align="right" style="{{ $cell }}">GH₵ {{ \App\Support\Money::fmt($invoice['credit']) }}</td></tr>
            @endif
            @if(!empty($invoice['early']))
                <tr><td colspan="{{ $span }}" style="{{ $cell }}">Early payment discount</td><td align="right" style="{{ $cell }}">-{{ \App\Support\Money::fmt($invoice['early']['off']) }}</td></tr>
                <tr><td colspan="{{ $span }}" style="padding:12px;border-top:2px solid #131b2e;font-weight:bold;color:#131b2e;font-size:16px;">Pay by {{ $invoice['early']['by'] }}</td><td align="right" style="padding:12px;border-top:2px solid #131b2e;font-weight:bold;color:#131b2e;font-size:16px;white-space:nowrap;">GH₵ {{ \App\Support\Money::fmt($invoice['early']['total']) }}</td></tr>
                <tr><td colspan="{{ $span }}" style="padding:12px;border-top:1px solid #eceaf4;font-weight:bold;color:#131b2e;font-size:14px;">After {{ $invoice['early']['by'] }}</td><td align="right" style="padding:12px;border-top:1px solid #eceaf4;font-weight:bold;color:#131b2e;font-size:14px;white-space:nowrap;">GH₵ {{ \App\Support\Money::fmt($invoice['early']['after']) }}</td></tr>
            @else
                <tr><td colspan="{{ $span }}" style="padding:12px;border-top:2px solid #131b2e;font-weight:bold;color:#131b2e;font-size:16px;">Total due</td><td align="right" style="padding:12px;border-top:2px solid #131b2e;font-weight:bold;color:#131b2e;font-size:16px;white-space:nowrap;">GH₵ {{ \App\Support\Money::fmt($invoice['total']) }}</td></tr>
            @endif
        </table>
        @if(is_string($invoice['itemised'] ?? null))<p style="margin:10px 0 0;font-size:13px;color:#4b5563;">Discount: {{ $invoice['itemised'] }}</p>@endif
        <p style="margin:20px 0;"><a href="{{ $url }}" style="display:inline-block;background:#4f46e5;color:#ffffff;text-decoration:none;padding:12px 20px;border-radius:6px;font-weight:bold;">View and pay online</a></p>
        @if($instructions)
            <p style="margin:0 0 6px;font-weight:bold;color:#131b2e;">How to pay</p>
            <p style="margin:0;white-space:pre-line;">{{ $instructions }}</p>
        @endif
    </td></tr>
</table>
</body>
</html>
