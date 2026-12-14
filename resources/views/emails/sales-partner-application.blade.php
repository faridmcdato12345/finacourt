<!doctype html>
<html lang="en">
<body style="margin:0;background:#f4f7fb;color:#14233a;font-family:Arial,sans-serif;line-height:1.55">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="padding:32px 12px"><tr><td align="center">
    <table role="presentation" width="600" cellspacing="0" cellpadding="0" style="max-width:600px;background:#ffffff;border:1px solid #d9e3ef;border-radius:16px;overflow:hidden">
      <tr><td style="padding:26px 30px;background:#073b63;color:#ffffff"><strong style="font-size:20px">{{ config('app.name') }}</strong></td></tr>
      <tr><td style="padding:30px"><h1 style="margin:0 0 16px;font-size:24px;line-height:1.25">{{ $mailContent['heading'] }}</h1><p style="margin:0 0 22px">{{ $mailContent['body'] }}</p>
      @if (! empty($mailContent['action_url']))
        <p style="margin:0 0 24px"><a href="{{ $mailContent['action_url'] }}" style="display:inline-block;background:#087dc1;border-radius:8px;padding:12px 18px;color:#ffffff;text-decoration:none;font-weight:700">{{ $mailContent['action_label'] }}</a></p>
      @endif
      <p style="margin:0;color:#5d7188;font-size:13px">If you did not request this, you can safely ignore this email.</p></td></tr>
    </table>
  </td></tr></table>
</body>
</html>
