<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RegistrationOtp extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $otp, public int $minutes = 10, public ?string $recipientName = null)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'PITFR Email Verification Code');
    }

    public function content(): Content
    {
        // DEC15-001 §2: the standard PITFR mail layout (vendor/mail), like every notification.
        return new Content(markdown: 'emails.registration-otp');
    }
}