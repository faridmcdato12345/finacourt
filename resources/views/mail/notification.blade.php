<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;background:#f4f8fb;color:#172033;font-family:Arial,sans-serif;line-height:1.5">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="padding:28px 12px"><tr><td align="center">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#ffffff;border:1px solid #dce7ef;border-radius:18px;overflow:hidden">
<tr><td style="padding:22px 28px;border-bottom:1px solid #dce7ef"><img src="{{ $logoUrl }}" width="38" height="38" alt="FinACourt" style="vertical-align:middle;border:0"><strong style="margin-left:10px;font-size:21px;letter-spacing:1px;color:#075985">FinACourt</strong></td></tr>
<tr><td style="padding:30px 28px"><p style="margin:0 0 12px;font-size:16px">Hello {{ $recipientName }},</p><h1 style="margin:0 0 16px;font-size:25px;line-height:1.25;color:#0f172a">{{ $title }}</h1><p style="margin:0 0 24px;font-size:16px;color:#334155">{{ $notificationMessage }}</p><a href="{{ $actionUrl }}" style="display:inline-block;background:#0369a1;color:#ffffff;text-decoration:none;border-radius:9px;padding:13px 18px;font-weight:700">{{ $actionLabel }}</a><p style="margin:28px 0 0;font-size:13px;color:#64748b">If the button does not work, copy this secure FinACourt link into your browser:<br><a href="{{ $actionUrl }}" style="color:#0369a1;word-break:break-all">{{ $actionUrl }}</a></p></td></tr>
<tr><td style="padding:18px 28px;background:#f8fafc;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b">This is a service update for your FinACourt account. Need help? Contact {{ $supportEmail }}.</td></tr>
</table></td></tr></table>
</body></html>
