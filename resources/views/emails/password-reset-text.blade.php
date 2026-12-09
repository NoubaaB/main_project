{!! $support['company_name'] ?? 'Villamar — Jupiter ERP' !!} — {!! $copy['title'] !!}
============================================================

{!! $copy['greeting'] !!} {!! $userName !!},

@if (!empty($isAdminInitiated))
[{!! $copy['admin_notice_title'] !!}@if (!empty($initiatorName)) — {!! $copy['admin_initiated_by'] !!}: {!! $initiatorName !!}@endif]
{!! $copy['admin_notice_body'] !!}

@endif
{!! $copy['intro'] !!} {!! $userEmail !!}.

{!! $copy['instruction'] !!}
{!! $resetUrl !!}

{!! $copy['expiry_prefix'] !!} {{ $expireMinutes }} {!! $copy['minutes'] !!}.

{!! $copy['security_title'] !!}:
{!! $copy['security_body'] !!}

------------------------------------------------------------
{!! $copy['support_title'] !!}
{!! $support['support_contact_name'] ?? 'ELBACHIR NOUBAA' !!}
{!! $copy['call_cta'] !!}: {!! $support['support_phone'] ?? '+212 616-550828' !!}
{!! $copy['whatsapp_cta'] !!}: {!! $support['whatsapp_url'] ?? 'https://wa.me/212616550828' !!}
@if (!empty($support['support_email']))
{!! $copy['email_label'] !!}: {!! $support['support_email'] !!}
@endif

© {{ date('Y') }} {!! $support['company_name'] ?? 'Villamar — Jupiter ERP' !!}. {!! $copy['footer_rights'] !!}
