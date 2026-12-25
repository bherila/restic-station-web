<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class TestMail extends PlainMail
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Restic Station: a test email');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.test');
    }
}
