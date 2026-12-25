<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;

/** Only text: names in these come from computers, and must never become HTML or links with other words. */
abstract class PlainMail extends Mailable
{
    /** So that nobody's "I'm on holiday" comes back. */
    public function headers(): Headers
    {
        return new Headers(text: ['Auto-Submitted' => 'auto-generated']);
    }
}
