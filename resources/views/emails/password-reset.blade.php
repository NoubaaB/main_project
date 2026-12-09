<!DOCTYPE html>
<html lang="{{ $mailLocale ?? 'en' }}" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>{{ $copy['title'] ?? 'Password Recovery' }} — Jupiter ERP</title>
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
            .email-box { background-color: #0F172A !important; border-color: #334155 !important; }
            .email-admin-box { background-color: #172554 !important; border-color: #1D4ED8 !important; }
            .email-admin-title { color: #93C5FD !important; }
            .email-admin-body { color: #DBEAFE !important; }
            .email-footer { background-color: #0F172A !important; border-top-color: #23304A !important; }
            .email-support-card { background-color: #131B2E !important; border-color: #23304A !important; }
            .email-support-name { color: #93C5FD !important; }
            .email-link { color: #60A5FA !important; }
        }
        [data-ogsc] .email-bg, [data-ogsb] .email-bg { background-color: #0B0F19 !important; }
        [data-ogsc] .email-card, [data-ogsb] .email-card { background-color: #131B2E !important; border-color: #23304A !important; }
        [data-ogsc] .email-title { color: #F8FAFC !important; }
        [data-ogsc] .email-text { color: #CBD5E1 !important; }
        [data-ogsc] .email-muted { color: #94A3B8 !important; }
        [data-ogsc] .email-box, [data-ogsb] .email-box { background-color: #0F172A !important; border-color: #334155 !important; }
        [data-ogsc] .email-footer, [data-ogsb] .email-footer { background-color: #0F172A !important; }
        [data-ogsc] .email-support-card, [data-ogsb] .email-support-card { background-color: #131B2E !important; }
        [data-ogsc] .email-link { color: #60A5FA !important; }
    </style>
</head>
<body class="email-bg" style="margin:0;padding:0;background-color:#F1F5F9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1E293B;-webkit-font-smoothing:antialiased;">
    <div style="display:none;max-height:0;max-width:0;overflow:hidden;opacity:0;mso-hide:all;font-size:1px;line-height:1px;color:#F1F5F9;">
        {{ $copy['title'] }} — {{ $support['company_name'] ?? 'Villamar — Jupiter ERP' }} ({{ $copy['expiry_prefix'] }} {{ $expireMinutes }} {{ $copy['minutes'] }}).&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;
    </div>
    <table role="presentation" class="email-bg" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F1F5F9" style="background-color:#F1F5F9;width:100%;margin:0;padding:28px 12px;">
        <tr>
            <td align="center">
                <!--[if mso]>
                <table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0" border="0" style="width:600px;">
                    <tr>
                        <td>
                <![endif]-->
                <!-- Main 600px Card -->
                <table role="presentation" class="email-card" width="600" cellpadding="0" cellspacing="0" border="0" bgcolor="#FFFFFF" style="max-width:600px;width:100%;background-color:#FFFFFF;border-radius:16px;overflow:hidden;border:1px solid #E2E8F0;box-shadow:0 12px 32px rgba(13,71,161,0.10);">
                    <!-- Ocean Blue Gradient Hero Header -->
                    <tr>
                        <td bgcolor="#1565C0" style="background-color:#1565C0;background:linear-gradient(135deg,#0D47A1 0%,#1565C0 45%,#42A5F5 100%);padding:34px 36px 30px 36px;text-align:left;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td>
                                        <span style="display:inline-block;padding:5px 12px;border-radius:999px;background-color:#0D47A1;border:1px solid rgba(255,255,255,0.32);color:#FFFFFF;font-size:11px;font-weight:700;letter-spacing:0.9px;text-transform:uppercase;">
                                            {{ $copy['badge'] }}
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding-top:16px;">
                                        <div style="font-size:13px;font-weight:600;color:#DBEAFE;letter-spacing:0.4px;text-transform:uppercase;">
                                            {{ $support['company_name'] ?? 'Villamar — Jupiter ERP' }}
                                        </div>
                                        <h1 style="margin:6px 0 0 0;font-size:26px;line-height:1.25;font-weight:800;color:#FFFFFF;">
                                            {{ $copy['title'] }}
                                        </h1>
                                        <p style="margin:8px 0 0 0;font-size:14px;line-height:1.5;color:#E0F2FE;">
                                            {{ $copy['subtitle'] }}
                                        </p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Body Content -->
                    <tr>
                        <td style="padding:34px 36px 26px 36px;">
                            <p class="email-title" style="margin:0 0 14px 0;font-size:17px;line-height:1.5;font-weight:700;color:#0F172A;">
                                {{ $copy['greeting'] }} {{ $userName }},
                            </p>

                            @if (!empty($isAdminInitiated))
                                <table role="presentation" class="email-admin-box" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#EFF6FF" style="margin:0 0 20px 0;background-color:#EFF6FF;border:1px solid #BFDBFE;border-left:4px solid #1565C0;border-radius:10px;">
                                    <tr>
                                        <td style="padding:14px 16px;">
                                            <div class="email-admin-title" style="font-size:13px;font-weight:700;color:#0D47A1;margin-bottom:4px;">
                                                &#128737; {{ $copy['admin_notice_title'] }}
                                                @if (!empty($initiatorName))
                                                    <span style="font-weight:600;">({{ $copy['admin_initiated_by'] }}: {{ $initiatorName }})</span>
                                                @endif
                                            </div>
                                            <div class="email-admin-body" style="font-size:13px;line-height:1.5;color:#1E3A8A;">
                                                {{ $copy['admin_notice_body'] }}
                                            </div>
                                        </td>
                                    </tr>
                                </table>
                            @endif

                            <p class="email-text" style="margin:0 0 12px 0;font-size:15px;line-height:1.65;color:#334155;">
                                {{ $copy['intro'] }}
                                <strong class="email-title" style="color:#0F172A;">{{ $userEmail }}</strong>.
                            </p>
                            <p class="email-text" style="margin:0 0 26px 0;font-size:15px;line-height:1.65;color:#334155;">
                                {{ $copy['instruction'] }}
                            </p>

                            <!-- Bulletproof Primary Rounded CTA Button (Outlook VML + Modern HTML Table) -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td align="center" style="padding:4px 0 16px 0;">
                                        <!--[if mso]>
                                        <v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word"
                                            href="{{ $resetUrl }}"
                                            style="height:48px;v-text-anchor:middle;width:280px;"
                                            arcsize="22%" strokecolor="#1565C0" fillcolor="#1565C0">
                                            <w:anchorlock/>
                                            <center style="color:#ffffff;font-family:Segoe UI,Arial,sans-serif;font-size:15px;font-weight:bold;">
                                                {{ $copy['cta'] }}
                                            </center>
                                        </v:roundrect>
                                        <![endif]-->
                                        <!--[if !mso]><!-->
                                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:0 auto;">
                                            <tr>
                                                <td align="center" bgcolor="#1565C0" style="border-radius:12px;background-color:#1565C0;background:linear-gradient(135deg,#0D47A1 0%,#1565C0 55%,#1E88E5 100%);">
                                                    <a href="{{ $resetUrl }}" target="_blank" rel="noopener noreferrer"
                                                       style="display:inline-block;padding:15px 32px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:15px;font-weight:700;color:#FFFFFF;text-decoration:none;border-radius:12px;border:1px solid #1565C0;letter-spacing:0.2px;">
                                                        {{ $copy['cta'] }} &rarr;
                                                    </a>
                                                </td>
                                            </tr>
                                        </table>
                                        <!--<![endif]-->
                                    </td>
                                </tr>
                                <tr>
                                    <td align="center" style="padding-bottom:24px;">
                                        <span style="display:inline-block;padding:6px 14px;border-radius:999px;background-color:#FEF3C7;border:1px solid #FDE68A;color:#92400E;font-size:12px;font-weight:700;">
                                            &#9201; {{ $copy['expiry_prefix'] }} {{ $expireMinutes }} {{ $copy['minutes'] }}
                                        </span>
                                    </td>
                                </tr>
                            </table>

                            <!-- Fallback URL Box -->
                            <table role="presentation" class="email-box" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F8FAFC" style="background-color:#F8FAFC;border:1px dashed #CBD5E1;border-radius:10px;margin-bottom:20px;">
                                <tr>
                                    <td style="padding:14px 16px;">
                                        <div class="email-muted" style="font-size:12px;font-weight:600;color:#475569;margin-bottom:6px;">
                                            {{ $copy['fallback_label'] }}
                                        </div>
                                        <a href="{{ $resetUrl }}" target="_blank" rel="noopener noreferrer" class="email-link"
                                           style="font-family:Consolas,'Courier New',monospace;font-size:12px;line-height:1.5;color:#1565C0;word-break:break-all;overflow-wrap:anywhere;text-decoration:underline;">
                                            {{ $resetUrl }}
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <!-- Security Tip -->
                            <table role="presentation" class="email-box" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F8FAFC" style="background-color:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;">
                                <tr>
                                    <td style="padding:14px 16px;">
                                        <div class="email-title" style="font-size:12px;font-weight:700;color:#0F172A;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:4px;">
                                            &#128274; {{ $copy['security_title'] }}
                                        </div>
                                        <div class="email-muted" style="font-size:13px;line-height:1.55;color:#475569;">
                                            {{ $copy['security_body'] }}
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Support Contact Footer -->
                    <tr>
                        <td class="email-footer" bgcolor="#F8FAFC" style="background-color:#F8FAFC;border-top:1px solid #E2E8F0;padding:24px 36px;">
                            <div class="email-title" style="font-size:14px;font-weight:700;color:#0F172A;margin-bottom:4px;">
                                {{ $copy['support_title'] }}
                            </div>
                            <div class="email-muted" style="font-size:13px;line-height:1.5;color:#475569;margin-bottom:14px;">
                                {{ $copy['support_subtitle'] }}
                            </div>

                            <table role="presentation" class="email-support-card" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#FFFFFF" style="background-color:#FFFFFF;border:1px solid #E2E8F0;border-radius:12px;">
                                <tr>
                                    <td style="padding:16px 18px;">
                                        <div class="email-support-name" style="font-size:15px;font-weight:800;color:#0D47A1;margin-bottom:4px;">
                                            {{ $support['support_contact_name'] ?? 'ELBACHIR NOUBAA' }}
                                        </div>
                                        <div class="email-text" style="font-size:13px;color:#334155;margin-bottom:14px;">
                                            &#128222; {{ $support['support_phone'] ?? '+212 616-550828' }}
                                            @if (!empty($support['support_email']))
                                                &nbsp;&bull;&nbsp;
                                                <a href="mailto:{{ $support['support_email'] }}" class="email-link" style="color:#1565C0;text-decoration:none;font-weight:600;">
                                                    {{ $support['support_email'] }}
                                                </a>
                                            @endif
                                        </div>

                                        <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                            <tr>
                                                <td style="padding-right:10px;padding-bottom:6px;">
                                                    <a href="{{ $support['whatsapp_url'] ?? 'https://wa.me/212616550828' }}" target="_blank" rel="noopener noreferrer"
                                                       style="display:inline-block;background-color:#25D366;color:#FFFFFF;font-size:13px;font-weight:700;text-decoration:none;padding:9px 16px;border-radius:8px;">
                                                        {{ $copy['whatsapp_cta'] }}
                                                    </a>
                                                </td>
                                                <td style="padding-bottom:6px;">
                                                    <a href="{{ $support['tel_url'] ?? 'tel:+212616550828' }}"
                                                       style="display:inline-block;background-color:#1565C0;color:#FFFFFF;font-size:13px;font-weight:700;text-decoration:none;padding:9px 16px;border-radius:8px;">
                                                        {{ $copy['call_cta'] }} ({{ $support['support_phone'] ?? '+212 616-550828' }})
                                                    </a>
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>

                            <div class="email-muted" style="margin-top:18px;text-align:center;font-size:11px;color:#94A3B8;line-height:1.5;">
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
