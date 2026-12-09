{{-- An account email (Support\AccountEmails) when iquesters/notifications isn't installed: its wording as HTML. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $subject }}</title>
    <style>
        .notice-body p { margin: 0 0 14px; }
        .notice-body a { color: #0b57d0; }
    </style>
</head>
<body style="margin:0;padding:0;background:#f4f5f7;font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2328;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;padding:24px 12px;">
    <tr><td align="center">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px;background:#ffffff;border-radius:12px;overflow:hidden;">
            <tr><td style="padding:20px 24px;border-bottom:1px solid #eceef1;">
                @if ($logoUrl)<img src="{{ $logoUrl }}" alt="{{ $app }}" height="36" style="height:36px;max-width:180px;vertical-align:middle;margin-right:10px;border-radius:6px;">@endif
                <span style="font-weight:600;font-size:16px;vertical-align:middle;">{{ $app }}</span>
            </td></tr>
            <tr><td class="notice-body" style="padding:24px;font-size:15px;line-height:1.6;">
                {!! $bodyHtml !!}
            </td></tr>
            <tr><td style="padding:16px 24px;border-top:1px solid #eceef1;font-size:12px;color:#6b7280;">Sent by {{ $app }}.
                <div style="margin-top:6px;"><a href="https://iquesters.com" style="color:#6b7280;text-decoration:underline;">Platform developed by Iquesters Solutions LLP</a></div>
            </td></tr>
        </table>
    </td></tr>
</table>
</body>
</html>
