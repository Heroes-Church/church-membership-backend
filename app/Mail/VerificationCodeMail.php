<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class VerificationCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $otp,
        public readonly bool $visitorActivation = false,
        public readonly ?string $activationUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->visitorActivation
                ? 'Activate your Heroes Church visitor account'
                : 'Heroes Church email verification'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.verification-code'
        );
    }
}
