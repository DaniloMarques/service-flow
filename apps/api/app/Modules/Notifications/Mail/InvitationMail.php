<?php

namespace App\Modules\Notifications\Mail;

use App\Modules\Notifications\InvitationEmail;
use App\Modules\Notifications\MailMode;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Plain text invitation (BR-NOT-10: the one time link and nothing else sensitive). The language is the one of the company;
 * in demonstration mode (no provider) the subject and a header say so, so a log or a Mailpit page is never taken for a send.
 */
class InvitationMail extends Mailable
{
    private const ROLES = [
        'pt-BR' => ['administrator' => 'Administrador', 'dispatcher' => 'Despachante', 'technician' => 'Técnico'],
        'en' => ['administrator' => 'Administrator', 'dispatcher' => 'Dispatcher', 'technician' => 'Technician'],
    ];

    public function __construct(public readonly InvitationEmail $invitation, public readonly string $link) {}

    public function envelope(): Envelope
    {
        $english = $this->invitation->locale === 'en';
        $subject = $english
            ? "You were invited to {$this->invitation->companyName} on ServiceFlow"
            : "Você foi convidado para {$this->invitation->companyName} no ServiceFlow";

        return new Envelope(subject: (MailMode::isDemo() ? ($english ? '[Demo] ' : '[Demonstração] ') : '').$subject);
    }

    public function headers(): Headers
    {
        return new Headers(text: ['X-ServiceFlow-Mode' => MailMode::deliveryMode()]);
    }

    public function content(): Content
    {
        $locale = $this->invitation->locale === 'en' ? 'en' : 'pt-BR';

        return new Content(
            text: $locale === 'en' ? 'mail.invitation-en' : 'mail.invitation',
            with: [
                'company' => $this->invitation->companyName,
                'inviter' => $this->invitation->inviterName,
                'role' => self::ROLES[$locale][$this->invitation->roleKey] ?? $this->invitation->roleKey,
                'link' => $this->link,
                'days' => max(1, (int) round(now()->diffInDays($this->invitation->expiresAt, false))),
                'demo' => MailMode::isDemo(),
            ],
        );
    }
}
