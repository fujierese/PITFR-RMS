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
        return new Envelope(subject: 'PITFR email verification code');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.registration-otp');
    }
}