<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Il promemoria mensile (#70, #28): ci sono riserve aperte o elementi esterni in sospeso dopo un passaggio di consegne. */
class PromemoriaPassaggio extends Mailable
{
    public function __construct(public int $riserve, public int $elementi) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Prima nota: promemoria sul passaggio di consegne');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.promemoria-passaggio');
    }
}
