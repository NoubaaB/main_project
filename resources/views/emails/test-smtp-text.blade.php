{!! $support['company_name'] ?? 'Villamar — Jupiter ERP' !!} — {!! $copy['title'] !!}
============================================================

{!! $copy['status_pill'] !!}

{!! $copy['body'] !!}

- {!! $copy['host'] !!}: {!! $smtpHost !!}
- {!! $copy['port'] !!}: {{ $smtpPort }}
- {!! $copy['encryption'] !!}: {{ strtoupper((string) $smtpEncryption) }}
- {!! $copy['sender'] !!}: {!! $fromName !!} <{!! $fromAddress !!}>
- {!! $copy['triggered_by'] !!}: {!! $actorName !!}
- {!! $copy['timestamp'] !!}: {!! $testedAt !!}

------------------------------------------------------------
{!! $copy['support_title'] !!} — {!! $support['support_contact_name'] ?? 'ELBACHIR NOUBAA' !!}
{!! $copy['whatsapp_cta'] !!}: {!! $support['whatsapp_url'] ?? 'https://wa.me/212616550828' !!}
{!! $copy['call_cta'] !!}: {!! $support['support_phone'] ?? '+212 616-550828' !!}

© {{ date('Y') }} {!! $support['company_name'] ?? 'Villamar — Jupiter ERP' !!}. {!! $copy['footer_rights'] !!}
