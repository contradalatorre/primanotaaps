<?php

namespace App;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * La chiamata ad Anthropic con il tetto di spesa mensile, comune ai suggerimenti di classificazione (#66) e ai pareri sui test (#67): prenota la spesa stimata sul mese
 * (a riga bloccata, così due richieste insieme non passano entrambe il tetto), chiama con l'output strutturato, e chiude con il consumo vero. Chi chiama sa fare la stima
 * (`SuggerimentiAi::costo`) e non tiene la chiamata dentro una transazione. Gli errori tornano in parole nostre: il messaggio dell'API può portare dati.
 */
final class ClienteAi
{
    private const URL = 'https://api.anthropic.com/v1/messages';

    /**
     * @param  array<string,mixed>  $corpo  il corpo della richiesta (modello, messaggi, `output_config.format`)
     * @param  int  $stima  i centesimi da prenotare sul mese: la stima per eccesso della chiamata
     * @param  int  $timeout  secondi
     * @param  string  $chiave  la chiave dell'oggetto JSON della risposta che deve essere un elenco
     * @return array{0: ?array<string,mixed>, 1: ?string} la risposta decodificata (o null) e l'errore (o null)
     */
    public static function chiama(array $corpo, int $stima, string $chiave, int $timeout = 90): array
    {
        $mese = now()->format('Y-m'); // lo stesso per prenotare e chiudere, anche a cavallo della mezzanotte di fine mese
        if (! self::riserva($mese, $stima)) {
            return [null, 'Raggiunto il tetto di spesa mensile dell’AI ('.Euro::formatta(SuggerimentiAi::tetto()).' €): lo alza un Amministratore dalle impostazioni.'];
        }
        [$dati, $errore, $usage] = self::invia($corpo, $chiave, $timeout);
        self::chiudi($mese, $stima, $usage);

        return [$dati, $errore];
    }

    /** @return array{0: ?array<string,mixed>, 1: ?string, 2: array<string,mixed>} la risposta decodificata, l'errore e il consumo */
    private static function invia(array $corpo, string $chiave, int $timeout): array
    {
        try {
            $risposta = Http::withHeaders(['x-api-key' => (string) config('services.anthropic.key'), 'anthropic-version' => config('services.anthropic.versione_api')])
                ->acceptJson()->timeout($timeout)->post(self::URL, $corpo);
        } catch (Throwable $e) {
            return [null, 'Non sono riuscito a contattare l’AI ('.class_basename($e).').', []];
        }
        [$dati, $errore] = self::leggi($risposta, $chiave);

        return [$dati, $errore, (array) $risposta->json('usage', [])];
    }

    /** @return array{0: ?array<string,mixed>, 1: ?string} */
    private static function leggi(Response $risposta, string $chiave): array
    {
        if ($risposta->failed()) {
            return [null, 'L’AI ha risposto con un errore (HTTP '.$risposta->status().').'];
        }
        if (in_array($risposta->json('stop_reason'), ['refusal', 'max_tokens'], true)) {
            return [null, 'L’AI non ha dato una risposta completa ('.$risposta->json('stop_reason').').'];
        }
        $testo = collect($risposta->json('content', []))->firstWhere('type', 'text')['text'] ?? null; // prima del testo può esserci un blocco di ragionamento
        $dati = is_string($testo) ? json_decode($testo, true) : null;
        if (! is_array($dati) || ! is_array($dati[$chiave] ?? null)) {
            return [null, 'La risposta dell’AI non è nel formato previsto.'];
        }

        return [$dati, null];
    }

    /** Prenota la spesa stimata di una chiamata sul mese, a riga bloccata: due richieste insieme non passano entrambe il tetto. */
    private static function riserva(string $mese, int $centesimi): bool
    {
        DB::table('consumi_ai')->insertOrIgnore(['mese' => $mese, 'created_at' => now(), 'updated_at' => now()]); // fuori dalla transazione, come altrove

        return DB::transaction(function () use ($mese, $centesimi) {
            $riga = DB::table('consumi_ai')->where('mese', $mese)->lockForUpdate()->first();
            // Una chiamata dura al più `$timeout` secondi: una prenotazione ferma da molto di più è di un processo morto a metà. Non è più in corso, ma la chiamata può essere partita
            // e pagata: diventa spesa, al massimo stimato (#95). shortcut: la stima si scrive come token d'uscita (il prezzo più alto) per non aggiungere una colonna; i token di quel
            // mese sono quindi per eccesso, quando serviranno veri si separa la colonna.
            if ($riga->riservato > 0 && now()->subMinutes(10)->greaterThan($riga->updated_at)) {
                $prezzo = (int) config('services.anthropic.prezzi.output');
                $equivalenti = intdiv($riga->riservato * 1_000_000 + $prezzo - 1, $prezzo);
                DB::table('consumi_ai')->where('mese', $mese)->update(['token_output' => DB::raw('token_output + '.$equivalenti), 'riservato' => 0]);
                $riga->token_output += $equivalenti;
                $riga->riservato = 0;
            }
            if (SuggerimentiAi::costo($riga) + $riga->riservato + $centesimi > SuggerimentiAi::tetto()) {
                return false;
            }
            DB::table('consumi_ai')->where('mese', $mese)->increment('riservato', $centesimi, ['updated_at' => now()]); // la data dice da quando è ferma la prenotazione

            return true;
        });
    }

    /** Toglie la prenotazione e scrive il consumo vero (zero token se la chiamata non è andata). */
    private static function chiudi(string $mese, int $riservato, array $usage): void
    {
        DB::transaction(function () use ($mese, $riservato, $usage) {
            DB::table('consumi_ai')->where('mese', $mese)->lockForUpdate()->first();
            DB::table('consumi_ai')->where('mese', $mese)->update([
                'token_input' => DB::raw('token_input + '.(int) ($usage['input_tokens'] ?? 0)),
                'token_output' => DB::raw('token_output + '.(int) ($usage['output_tokens'] ?? 0)),
                'token_cache_scritti' => DB::raw('token_cache_scritti + '.(int) ($usage['cache_creation_input_tokens'] ?? 0)),
                'token_cache_letti' => DB::raw('token_cache_letti + '.(int) ($usage['cache_read_input_tokens'] ?? 0)),
                'riservato' => DB::raw('riservato - '.$riservato), 'updated_at' => now(),
            ]);
        });
    }
}
