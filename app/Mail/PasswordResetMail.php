<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordResetMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $userName;
    public string $userEmail;
    public string $resetUrl;
    public int $expireMinutes;
    public string $mailLocale;
    public bool $isAdminInitiated;
    public ?string $initiatorName;
    public array $support;
    public ?string $fromAddress;
    public ?string $fromName;

    /**
     * @param array<string, string> $support
     */
    public function __construct(
        string $userName,
        string $userEmail,
        string $resetUrl,
        int $expireMinutes = 60,
        string $locale = 'en',
        bool $isAdminInitiated = false,
        ?string $initiatorName = null,
        array $support = [],
        ?string $fromAddress = null,
        ?string $fromName = null
    ) {
        $normalized = in_array(strtolower($locale), ['en', 'fr', 'es'], true) ? strtolower($locale) : 'en';

        $this->userName = $userName;
        $this->userEmail = $userEmail;
        $this->resetUrl = $resetUrl;
        $this->expireMinutes = $expireMinutes;
        $this->mailLocale = $normalized;
        $this->locale($normalized);
        $this->isAdminInitiated = $isAdminInitiated;
        $this->initiatorName = $initiatorName;
        $this->support = $support;
        $this->fromAddress = $fromAddress;
        $this->fromName = $fromName;
    }

    public function resolvedSubject(): string
    {
        $company = trim((string) ($this->support['company_name'] ?? 'Villamar'));
        if ($company === '') {
            $company = 'Villamar';
        }

        return match ($this->mailLocale) {
            'fr' => "Réinitialisez votre mot de passe — {$company} (Jupiter ERP)",
            'es' => "Restablece tu contraseña — {$company} (Jupiter ERP)",
            default => "Reset Your Password — {$company} (Jupiter ERP)",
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
            view: 'emails.password-reset',
            text: 'emails.password-reset-text',
            with: [
                'userName' => $this->userName,
                'userEmail' => $this->userEmail,
                'resetUrl' => $this->resetUrl,
                'expireMinutes' => $this->expireMinutes,
                'mailLocale' => $this->mailLocale,
                'isAdminInitiated' => $this->isAdminInitiated,
                'initiatorName' => $this->initiatorName,
                'support' => $this->support,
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
    public function localizedCopy(): array
    {
        return match ($this->mailLocale) {
            'fr' => [
                'badge' => 'JUPITER ERP • SÉCURITÉ DU COMPTE',
                'title' => 'Réinitialisation du mot de passe',
                'subtitle' => 'Accès sécurisé à votre espace maritime ERP',
                'greeting' => 'Bonjour',
                'admin_notice_title' => 'Envoyé par un administrateur',
                'admin_notice_body' => 'Un administrateur système a initié cette demande de récupération pour votre compte afin de vous permettre de définir un nouveau mot de passe en toute sécurité.',
                'admin_initiated_by' => 'Initié par',
                'intro' => 'Nous avons reçu une demande de réinitialisation du mot de passe associé à votre compte',
                'instruction' => 'Cliquez sur le bouton ci-dessous pour créer un nouveau mot de passe sécurisé :',
                'cta' => 'Créer un nouveau mot de passe',
                'expiry_prefix' => 'Lien valable pendant',
                'minutes' => 'min',
                'fallback_label' => 'Si le bouton ne fonctionne pas, copiez et collez ce lien dans votre navigateur :',
                'security_title' => 'Conseil de sécurité',
                'security_body' => 'Ce lien est à usage unique et expirera automatiquement. Une fois votre mot de passe mis à jour, toutes les sessions actives seront révoquées. Si vous n\'êtes pas à l\'origine de cette demande, ignorez cet e-mail ou contactez le support.',
                'support_title' => 'Besoin d\'assistance immédiate ?',
                'support_subtitle' => 'Notre responsable technique reste joignable directement par WhatsApp ou téléphone :',
                'whatsapp_cta' => 'Contacter via WhatsApp',
                'call_cta' => 'Appeler le support',
                'email_label' => 'E-mail support',
                'footer_rights' => 'Système de gestion ERP sécurisé — Tous droits réservés.',
            ],
            'es' => [
                'badge' => 'JUPITER ERP • SEGURIDAD DE CUENTA',
                'title' => 'Restablecimiento de contraseña',
                'subtitle' => 'Acceso seguro a su plataforma marítima ERP',
                'greeting' => 'Hola',
                'admin_notice_title' => 'Enviado por un administrador',
                'admin_notice_body' => 'Un administrador del sistema ha enviado este enlace de recuperación para que pueda crear una nueva contraseña de forma segura.',
                'admin_initiated_by' => 'Enviado por',
                'intro' => 'Hemos recibido una solicitud para restablecer la contraseña asociada a su cuenta',
                'instruction' => 'Haga clic en el siguiente botón para establecer una nueva contraseña segura:',
                'cta' => 'Crear nueva contraseña',
                'expiry_prefix' => 'Enlace válido durante',
                'minutes' => 'min',
                'fallback_label' => 'Si el botón no funciona, copie y pegue este enlace en su navegador:',
                'security_title' => 'Aviso de seguridad',
                'security_body' => 'Este enlace es de un solo uso y caducará automáticamente. Al cambiar su contraseña, se cerrarán todas las sesiones activas. Si no solicitó este cambio, ignore este correo o contacte con soporte.',
                'support_title' => '¿Necesita ayuda inmediata?',
                'support_subtitle' => 'Puede contactar directamente con nuestro responsable de soporte técnico:',
                'whatsapp_cta' => 'Contactar por WhatsApp',
                'call_cta' => 'Llamar a soporte',
                'email_label' => 'Correo de soporte',
                'footer_rights' => 'Sistema ERP empresarial seguro — Todos los derechos reservados.',
            ],
            default => [
                'badge' => 'JUPITER ERP • ACCOUNT SECURITY',
                'title' => 'Password Recovery',
                'subtitle' => 'Secure access to your maritime ERP workspace',
                'greeting' => 'Hello',
                'admin_notice_title' => 'Sent by Administrator',
                'admin_notice_body' => 'A system administrator initiated this password recovery link so you can securely set a new password for your account.',
                'admin_initiated_by' => 'Initiated by',
                'intro' => 'We received a request to reset the password for your account',
                'instruction' => 'Click the button below to choose a new password and regain access:',
                'cta' => 'Create New Password',
                'expiry_prefix' => 'Expires in',
                'minutes' => 'min',
                'fallback_label' => 'If the button does not work, copy and paste this link into your browser:',
                'security_title' => 'Security Notice',
                'security_body' => 'This link is single-use and expires automatically. Updating your password revokes all existing active sessions. If you did not request this reset, you can safely ignore this email or reach out to support.',
                'support_title' => 'Need Immediate Assistance?',
                'support_subtitle' => 'Reach our technical support coordinator directly via WhatsApp or phone:',
                'whatsapp_cta' => 'Message on WhatsApp',
                'call_cta' => 'Call Support',
                'email_label' => 'Support email',
                'footer_rights' => 'Secure Enterprise ERP Platform — All rights reserved.',
            ],
        };
    }
}
