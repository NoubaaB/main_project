<!DOCTYPE html>
<html lang="{{ $mailLocale ?? 'en' }}" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>{{ $copy['title'] ?? 'SMTP Verification' }} — Jupiter ERP</title>
    <!--[if mso]>
    <noscript>
        <xml>
            <o:OfficeDocumentSettings>
                <o:PixelsPerInch>96</o:PixelsPerInch>
            </o:OfficeDocumentSettings>
        </xml>
    </noscript>
    <![endif]-->
    <style>
        :root { color-scheme: light dark; supported-color-schemes: light dark; }
        @media (prefers-color-scheme: dark) {
            body, .email-bg { background-color: #0B0F19 !important; color: #E2E8F0 !important; }
            .email-card { background-color: #131B2E !important; border-color: #23304A !important; }
            .email-title { color: #F8FAFC !important; }
            .email-text { color: #CBD5E1 !important; }
            .email-muted { color: #94A3B8 !important; }
            .email-table { border-color: #23304A !important; }
            .email-row-alt { background-color: #0F172A !important; }
            .email-cell { border-color: #23304A !important; }
            .email-footer { background-color: #0F172A !important; border-top-color: #23304A !important; }
            .email-link { color: #60A5FA !important; }
        }
        [data-ogsc] .email-bg, [data-ogsb] .email-bg { background-color: #0B0F19 !important; }
        [data-ogsc] .email-card, [data-ogsb] .email-card { background-color: #131B2E !important; border-color: #23304A !important; }
        [data-ogsc] .email-title { color: #F8FAFC !important; }
        [data-ogsc] .email-text { color: #CBD5E1 !important; }
        [data-ogsc] .email-muted { color: #94A3B8 !important; }
        [data-ogsc] .email-row-alt, [data-ogsb] .email-row-alt { background-color: #0F172A !important; }
        [data-ogsc] .email-footer, [data-ogsb] .email-footer { background-color: #0F172A !important; }
        [data-ogsc] .email-link { color: #60A5FA !important; }
    </style>
</head>
<body class="email-bg" style="margin:0;padding:0;background-color:#F1F5F9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1E293B;-webkit-font-smoothing:antialiased;">
    <div style="display:none;max-height:0;max-width:0;overflow:hidden;opacity:0;mso-hide:all;font-size:1px;line-height:1px;color:#F1F5F9;">
        {{ $copy['title'] }} — {{ $smtpHost }}:{{ $smtpPort }} ({{ $support['company_name'] ?? 'Villamar — Jupiter ERP' }}).&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;
    </div>
    <table role="presentation" class="email-bg" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F1F5F9" style="background-color:#F1F5F9;width:100%;margin:0;padding:28px 12px;">
        <tr>
            <td align="center">
                <!--[if mso]>
                <table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0" border="0" style="width:600px;">
                    <tr>
                        <td>
                <![endif]-->
                <table role="presentation" class="email-card" width="600" cellpadding="0" cellspacing="0" border="0" bgcolor="#FFFFFF" style="max-width:600px;width:100%;background-color:#FFFFFF;border-radius:16px;overflow:hidden;border:1px solid #E2E8F0;box-shadow:0 12px 32px rgba(13,71,161,0.10);">
                    <!-- Header -->
                    <tr>
                        <td bgcolor="#1565C0" style="background-color:#1565C0;background:linear-gradient(135deg,#0D47A1 0%,#1565C0 45%,#42A5F5 100%);padding:32px 36px 28px 36px;">
                            <span style="display:inline-block;padding:5px 12px;border-radius:999px;background-color:#0D47A1;border:1px solid rgba(255,255,255,0.32);color:#FFFFFF;font-size:11px;font-weight:700;letter-spacing:0.9px;text-transform:uppercase;">
                                {{ $copy['badge'] }}
                            </span>
                            <div style="margin-top:14px;font-size:13px;font-weight:600;color:#DBEAFE;text-transform:uppercase;letter-spacing:0.4px;">
                                {{ $support['company_name'] ?? 'Villamar — Jupiter ERP' }}
                            </div>
                            <h1 style="margin:6px 0 0 0;font-size:24px;line-height:1.25;font-weight:800;color:#FFFFFF;">
                                {{ $copy['title'] }}
                            </h1>
                            <p style="margin:8px 0 0 0;font-size:14px;line-height:1.5;color:#E0F2FE;">
                                {{ $copy['subtitle'] }}
                            </p>
                        </td>
                    </tr>

                    <!-- Body -->
                    <tr>
                        <td style="padding:32px 36px 24px 36px;">
                            <div style="margin-bottom:18px;">
                                <span style="display:inline-block;padding:6px 14px;border-radius:999px;background-color:#DCFCE7;border:1px solid #86EFAC;color:#166534;font-size:12px;font-weight:700;">
                                    {{ $copy['status_pill'] }}
                                </span>
                            </div>

                            <p class="email-text" style="margin:0 0 22px 0;font-size:15px;line-height:1.65;color:#334155;">
                                {{ $copy['body'] }}
                            </p>

                            <!-- Diagnostics Table -->
                            <table role="presentation" class="email-table" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #E2E8F0;border-radius:10px;overflow:hidden;">
                                <tr class="email-row-alt" bgcolor="#F8FAFC" style="background-color:#F8FAFC;">
                                    <td class="email-cell email-muted" style="padding:11px 16px;font-size:13px;font-weight:700;color:#475569;border-bottom:1px solid #E2E8F0;width:40%;">{{ $copy['host'] }}</td>
                                    <td class="email-cell email-title" style="padding:11px 16px;font-size:13px;font-weight:600;color:#0F172A;border-bottom:1px solid #E2E8F0;">{{ $smtpHost }}</td>
                                </tr>
                                <tr>
                                    <td class="email-cell email-muted" style="padding:11px 16px;font-size:13px;font-weight:700;color:#475569;border-bottom:1px solid #E2E8F0;">{{ $copy['port'] }}</td>
                                    <td class="email-cell email-title" style="padding:11px 16px;font-size:13px;font-weight:600;color:#0F172A;border-bottom:1px solid #E2E8F0;">{{ $smtpPort }}</td>
                                </tr>
                                <tr class="email-row-alt" bgcolor="#F8FAFC" style="background-color:#F8FAFC;">
                                    <td class="email-cell email-muted" style="padding:11px 16px;font-size:13px;font-weight:700;color:#475569;border-bottom:1px solid #E2E8F0;">{{ $copy['encryption'] }}</td>
                                    <td class="email-cell email-title" style="padding:11px 16px;font-size:13px;font-weight:600;color:#0F172A;border-bottom:1px solid #E2E8F0;text-transform:uppercase;">{{ $smtpEncryption }}</td>
                                </tr>
                                <tr>
                                    <td class="email-cell email-muted" style="padding:11px 16px;font-size:13px;font-weight:700;color:#475569;border-bottom:1px solid #E2E8F0;">{{ $copy['sender'] }}</td>
                                    <td class="email-cell email-title" style="padding:11px 16px;font-size:13px;font-weight:600;color:#0F172A;border-bottom:1px solid #E2E8F0;word-break:break-all;overflow-wrap:anywhere;">{{ $fromName }} &lt;{{ $fromAddress }}&gt;</td>
                                </tr>
                                <tr class="email-row-alt" bgcolor="#F8FAFC" style="background-color:#F8FAFC;">
                                    <td class="email-cell email-muted" style="padding:11px 16px;font-size:13px;font-weight:700;color:#475569;border-bottom:1px solid #E2E8F0;">{{ $copy['triggered_by'] }}</td>
                                    <td class="email-cell email-title" style="padding:11px 16px;font-size:13px;font-weight:600;color:#0F172A;border-bottom:1px solid #E2E8F0;">{{ $actorName }}</td>
                                </tr>
                                <tr>
                                    <td class="email-muted" style="padding:11px 16px;font-size:13px;font-weight:700;color:#475569;">{{ $copy['timestamp'] }}</td>
                                    <td class="email-title" style="padding:11px 16px;font-size:13px;font-weight:600;color:#0F172A;">{{ $testedAt }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Support Footer -->
                    <tr>
                        <td class="email-footer" bgcolor="#F8FAFC" style="background-color:#F8FAFC;border-top:1px solid #E2E8F0;padding:20px 36px;">
                            <div class="email-link" style="font-size:13px;font-weight:700;color:#0D47A1;margin-bottom:4px;">
                                {{ $copy['support_title'] }} — {{ $support['support_contact_name'] ?? 'ELBACHIR NOUBAA' }}
                            </div>
                            <div class="email-muted" style="font-size:12px;color:#475569;margin-bottom:12px;">
                                <a href="{{ $support['whatsapp_url'] ?? 'https://wa.me/212616550828' }}" style="color:#16A34A;font-weight:700;text-decoration:none;">{{ $copy['whatsapp_cta'] }}</a>
                                &nbsp;&bull;&nbsp;
                                <a href="{{ $support['tel_url'] ?? 'tel:+212616550828' }}" class="email-link" style="color:#1565C0;font-weight:700;text-decoration:none;">{{ $copy['call_cta'] }}: {{ $support['support_phone'] ?? '+212 616-550828' }}</a>
                            </div>
                            <div class="email-muted" style="text-align:center;font-size:11px;color:#94A3B8;">
                                &copy; {{ date('Y') }} {{ $support['company_name'] ?? 'Villamar — Jupiter ERP' }}. {{ $copy['footer_rights'] }}
                            </div>
                        </td>
                    </tr>
                </table>
                <!--[if mso]>
                        </td>
                    </tr>
                </table>
                <![endif]-->
            </td>
        </tr>
    </table>
</body>
</html>
