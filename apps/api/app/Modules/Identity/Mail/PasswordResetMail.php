<?php

namespace App\Modules\Identity\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Plain text mail with the reset link (BR-NOT-10: no sensitive data beyond the one-time link). */
class PasswordResetMail extends Mailable
{
    public function __construct(public readonly string $link, public readonly int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Redefinição de senha do ServiceFlow');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.password-reset');
    }
}
