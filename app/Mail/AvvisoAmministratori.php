<?php

namespace App\Mail;

use App\Models\User;
use App\Onboarding\Prova;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Un avviso agli Amministratori che riguarda gli accessi (#65): un'esportazione completa, un accesso con l'assegnazione scaduta.
 * Si manda dopo aver scritto il registro e senza mai fermare chi lo chiede: se la posta non risponde, l'errore si segnala e basta.
 */
class AvvisoAmministratori extends Mailable
{
    /** @param  list<string>  $righe */
    public function __construct(public string $oggetto, public array $righe) {}

    /**
     * Chi, da dove e quando le compone da sé; `$dettagli` sono le righe in più di quell'avviso.
     *
     * @param  list<string>  $dettagli
     */
    public static function invia(string $oggetto, Request $request, User $utente, array $dettagli = []): void
    {
        $righe = ['Chi: '.$utente->name.' ('.$utente->email.')'.($utente->esterno ? ', account esterno' : ''), ...$dettagli, 'Da: '.($request->ip() ?? 'indirizzo sconosciuto'), 'Quando: '.now()->format('d/m/Y H:i')];
        // In prova (ADR 0003) nessuna email parte: gli utenti e le esportazioni sono finti.
        $destinatari = User::destinatariDegliAvvisi();
        if ($destinatari->isEmpty() || app(Prova::class)->attiva()) {
            return;
        }

        try {
            Mail::to($destinatari->all())->send(new self($oggetto, $righe));
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Prima nota: '.$this->oggetto);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.avviso-amministratori');
    }
}
