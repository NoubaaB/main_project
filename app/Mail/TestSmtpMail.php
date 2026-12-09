<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TestSmtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $smtpHost;
    public int $smtpPort;
    public ?string $smtpEncryption;
    public ?string $fromAddress;
    public ?string $fromName;
    public ?string $actorName;
    public string $mailLocale;
    public array $support;
    public string $testedAt;

    /**
     * @param array<string, string> $support
     */
    public function __construct(
        string $smtpHost,
        int $smtpPort,
        ?string $smtpEncryption,
        ?string $fromAddress,
        ?string $fromName,
        ?string $actorName = null,
        array $support = [],
        string $locale = 'en'
    ) {
        $normalized = in_array(strtolower($locale), ['en', 'fr', 'es'], true) ? strtolower($locale) : 'en';

        $this->smtpHost = $smtpHost;
        $this->smtpPort = $smtpPort;
        $this->smtpEncryption = $smtpEncryption;
        $this->fromAddress = $fromAddress;
        $this->fromName = $fromName;
        $this->actorName = $actorName;
        $this->support = $support;
        $this->mailLocale = $normalized;
        $this->locale($normalized);
        $this->testedAt = now()->format('Y-m-d H:i:s T');
    }

    public function resolvedSubject(): string
    {
        $company = trim((string) ($this->support['company_name'] ?? 'Villamar'));
        if ($company === '') {
            $company = 'Villamar';
        }

        return match ($this->mailLocale) {
            'fr' => "Test de configuration SMTP réussi — {$company} (Jupiter ERP)",
            'es' => "Prueba de configuración SMTP exitosa — {$company} (Jupiter ERP)",
            default => "SMTP Configuration Test Successful — {$company} (Jupiter ERP)",
        };
    }

    public function envelope(): Envelope
    {
        $from = null;
        if (!empty($this->fromAddress)) {
            $from = new Address(
                $this->fromAddress,
                $this->fromName ?: ($this->support['company_name'] ?? 'Jupiter ERP — Villamar')
            );
        }

        return new Envelope(
            from: $from,
            subject: $this->resolvedSubject(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.test-smtp',
            text: 'emails.test-smtp-text',
            with: [
                'smtpHost' => $this->smtpHost,
                'smtpPort' => $this->smtpPort,
                'smtpEncryption' => $this->smtpEncryption ?: 'none',
                'fromAddress' => $this->fromAddress,
                'fromName' => $this->fromName,
                'actorName' => $this->actorName ?: 'Super Admin',
                'testedAt' => $this->testedAt,
                'support' => $this->support,
                'mailLocale' => $this->mailLocale,
                'copy' => $this->localizedCopy(),
            ],
        );
    }

    /**
     * Render the plain-text multipart alternative cleanly for HTTPS API transports.
     */
    public function renderText(): string
    {
        $content = $this->content();
        if (!empty($content->text)) {
            return trim(view($content->text, $content->with)->render());
        }

        return trim(strip_tags($this->render()));
    }

    /**
     * @return array<string, string>
     */
    private function localizedCopy(): array
    {
        return match ($this->mailLocale) {
            'fr' => [
                'badge' => 'JUPITER ERP • DIAGNOSTIC SMTP',
                'title' => 'Connexion SMTP vérifiée',
                'subtitle' => 'Votre serveur de messagerie est prêt pour les e-mails de récupération.',
                'status_pill' => '✓ Configuration opérationnelle',
                'body' => 'Ceci est un message de vérification généré depuis le centre d\'administration Jupiter ERP. La délivrabilité des liens de réinitialisation de mot de passe est confirmée.',
                'host' => 'Serveur SMTP',
                'port' => 'Port',
                'encryption' => 'Chiffrement',
                'sender' => 'Expéditeur',
                'triggered_by' => 'Déclenché par',
                'timestamp' => 'Horodatage',
                'support_title' => 'Support Technique',
                'whatsapp_cta' => 'WhatsApp',
                'call_cta' => 'Téléphone',
                'footer_rights' => 'Système de gestion ERP sécurisé — Tous droits réservés.',
            ],
            'es' => [
                'badge' => 'JUPITER ERP • DIAGNÓSTICO SMTP',
                'title' => 'Conexión SMTP verificada',
                'subtitle' => 'Su servidor de correo está listo para enviar enlaces de recuperación.',
                'status_pill' => '✓ Configuración operativa',
                'body' => 'Este es un correo de verificación enviado desde el panel de administración de Jupiter ERP. La entrega de correos de recuperación de contraseña está funcionando correctamente.',
                'host' => 'Servidor SMTP',
                'port' => 'Puerto',
                'encryption' => 'Cifrado',
                'sender' => 'Remitente',
                'triggered_by' => 'Iniciado por',
                'timestamp' => 'Fecha y hora',
                'support_title' => 'Soporte Técnico',
                'whatsapp_cta' => 'WhatsApp',
                'call_cta' => 'Teléfono',
                'footer_rights' => 'Sistema ERP empresarial seguro — Todos los derechos reservados.',
            ],
            default => [
                'badge' => 'JUPITER ERP • SMTP DIAGNOSTICS',
                'title' => 'SMTP Connection Verified',
                'subtitle' => 'Your mail server is ready to deliver password recovery emails.',
                'status_pill' => '✓ Mail Delivery Operational',
                'body' => 'This is a diagnostic verification message dispatched from the Jupiter ERP Super Admin console. Your encrypted SMTP configuration is working properly.',
                'host' => 'SMTP Host',
                'port' => 'Port',
                'encryption' => 'Encryption',
                'sender' => 'From Address',
                'triggered_by' => 'Triggered By',
                'timestamp' => 'Timestamp',
                'support_title' => 'Technical Support',
                'whatsapp_cta' => 'WhatsApp',
                'call_cta' => 'Call',
                'footer_rights' => 'Secure Enterprise ERP Platform — All rights reserved.',
            ],
        };
    }
}
