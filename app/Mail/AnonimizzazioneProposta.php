<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** L'avviso di anonimizzazione (#69, #27): ci sono esercizi finiti da dieci anni da anonimizzare; la conferma è dell'Amministratore. */
class AnonimizzazioneProposta extends Mailable
{
    /** @param  list<int>  $anni */
    public function __construct(public array $anni) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Prima nota: esercizi da anonimizzare');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.anonimizzazione-proposta');
    }
}
