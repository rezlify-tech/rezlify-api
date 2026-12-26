<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ $title }}</title>
</head>
<body style="margin:0;padding:0;background:#f2f4f3;font-family:Arial,Helvetica,sans-serif;color:#14201b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f2f4f3;">
<tr><td align="center" style="padding:20px 12px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:460px;">
@if ($logo || $organiser)
<tr><td align="center" style="padding:0 0 14px;">
@if ($logo)<img src="{{ $logo }}" alt="{{ $organiser ?: 'Logo' }}" height="48" style="display:block;height:48px;max-width:200px;margin:0 auto 6px;border:0;">@endif
@if ($organiser)<div style="font-size:13px;color:#5d6b64;">{{ $organiser }}</div>@endif
</td></tr>
@endif
<tr><td style="background:#ffffff;border:1px solid #d9dedb;border-radius:14px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
<tr><td style="border-top:6px solid {{ $accent }};border-radius:13px 13px 0 0;padding:20px 22px;{{ $form ? '' : 'border-bottom:2px dashed #d9dedb;' }}">
<div style="font-size:13px;font-weight:bold;color:{{ $ink }};">{{ $form ? ($paid ? 'Payment received' : 'Response sent') : 'Admit one'.($ticket ? ' · '.$ticket : '') }}</div>
<div style="font-size:21px;line-height:1.3;font-weight:bold;margin:6px 0 12px;">{{ $title }}</div>
@if ($name)<div style="font-size:16px;">{{ $name }}</div>@endif
@if ($seat)<div style="font-size:16px;font-weight:bold;margin:2px 0 4px;">{{ $seat }}</div>@endif
@if (! $form && ($when || $where))<div style="font-size:14px;line-height:1.6;color:#5d6b64;">{{ $when }}@if ($when && $where)<br>@endif{{ $where }}</div>@endif
@if ($paid && ! $form)<div style="font-size:14px;color:#5d6b64;margin-top:6px;">Payment confirmed</div>@endif
@if ($form)<div style="font-size:14px;color:#5d6b64;margin-top:10px;">Reference: <strong style="color:#14201b;">{{ $code }}</strong></div>@endif
</td></tr>
@unless ($form)
<tr><td align="center" style="padding:20px 22px 22px;">
@if ($live)
<div style="font-size:17px;font-weight:bold;margin-bottom:6px;">Live ticket</div>
<div style="font-size:14px;line-height:1.6;color:#5d6b64;margin-bottom:16px;">Open it on your phone at the entrance. A screenshot or printout will not work. You may be asked for a valid ID.</div>
<a href="{{ $link }}" style="display:block;background:{{ $accent }};color:{{ $onAccent }};text-decoration:none;font-weight:bold;font-size:15px;border-radius:10px;padding:14px;">Open your live ticket</a>
@if ($join)<a href="{{ $join }}" style="display:block;color:{{ $ink }};font-weight:bold;font-size:14px;margin-top:14px;">Join online</a>@endif
@else
<img src="{{ $qr }}" alt="QR code for ticket {{ $code }}" width="180" height="180" style="display:block;width:180px;height:180px;margin:0 auto;border:0;">
<div style="font-size:18px;font-weight:bold;letter-spacing:3px;margin-top:8px;">{{ $code }}</div>
<div style="font-size:13px;color:#5d6b64;margin:2px 0 16px;">Show this at the entrance. You may be asked for a valid ID.</div>
<div style="font-size:12px;color:#5d6b64;margin:-10px 0 16px;">Anyone can check this code is real at events.rezlify.com/check</div>
<a href="{{ $link }}" style="display:block;background:{{ $accent }};color:{{ $onAccent }};text-decoration:none;font-weight:bold;font-size:15px;border-radius:10px;padding:14px;">Open and save your ticket</a>
@if ($join)<a href="{{ $join }}" style="display:block;color:{{ $ink }};font-weight:bold;font-size:14px;margin-top:14px;">Join online</a>@endif
@endif
</td></tr>
@endunless
</table>
</td></tr>
@if ($refundBy)
<tr><td align="center" style="padding:14px 10px 0;font-size:13px;line-height:1.6;color:#5d6b64;">
You can <a href="{{ $link }}" style="color:{{ $ink }};font-weight:bold;">ask for a refund</a> until {{ $refundBy }}.
</td></tr>
@endif
@if ($others->isNotEmpty())
<tr><td style="padding:14px 0 0;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#ffffff;border:1px solid #d9dedb;border-radius:14px;">
<tr><td style="padding:18px 22px;font-size:14px;line-height:1.6;">
<strong>Tickets for the others.</strong> Send each person theirs.
@foreach ($others as $other)
<div style="border-top:1px solid #e8ece9;margin-top:10px;padding-top:10px;"><a href="{{ $other['link'] }}" style="color:{{ $ink }};font-weight:bold;">{{ $other['name'] }}</a><br><span style="color:#5d6b64;font-size:13px;">@unless ($live)Code {{ $other['code'] }}@if ($other['seat']) · @endif @endunless{{ $other['seat'] }}</span></div>
@endforeach
<div style="color:#5d6b64;font-size:12px;margin-top:12px;">Each person may be asked for a means of identification matching the name on their ticket, at the venue or when joining online.</div>
</td></tr>
</table>
</td></tr>
@endif
<tr><td align="center" style="padding:16px 10px 0;font-size:12px;line-height:1.6;color:#5d6b64;">
@if ($canReply)Questions? Just reply to this email.<br>@endif
Sent with Rezlify
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
