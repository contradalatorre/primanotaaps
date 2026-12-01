<?php

namespace App\Mail;

use App\Models\Passaggio;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Un passaggio di stato del passaggio di consegne (#70): avvio, consegna firmata, presa in carico, annullamento. Nomi e link, mai il testo della lettera né le riserve. */
class PassaggioDiConsegne extends Mailable
{
    public const OGGETTI = [
        'avviato' => 'avviato un passaggio di consegne',
        'consegnato' => 'consegna firmata',
        'preso_in_carico' => 'presa in carico della tesoreria',
        'annullato' => 'passaggio di consegne annullato',
    ];

    public function __construct(public Passaggio $passaggio, public string $evento) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Prima nota: '.self::OGGETTI[$this->evento]);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.passaggio-di-consegne');
    }
}
