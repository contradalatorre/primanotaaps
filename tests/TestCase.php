<?php

namespace Tests;

use App\Models\Assegnazione;
use App\Models\Ruolo;
use App\Models\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;

abstract class TestCase extends BaseTestCase
{
    /** @var list<string> le richieste a Google che nessun `Socialite::fake` ha preso (#88) */
    protected array $richiesteGoogleNonSimulate = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Gli stili si compilano a parte (npm run build, in CI): i test HTTP non ne hanno bisogno.
        $this->withoutVite();

        // Lo storage non è quello vero (#95): un'anteprima di estratto lasciata in `storage/app/private/estratti` faceva fallire un altro test al giro dopo. Un test che
        // vuole un altro disco lo rifà da sé con `Storage::fake`.
        // `Storage::fake` svuota la cartella a ogni test e due processi dello stesso checkout (la suite e un singolo file lanciato a mano) se la cancellerebbero a vicenda:
        // il token di `Storage::fake` casuale per processo la tiene separata (non il pid: in due container diversi può essere lo stesso) (non attiva i test in parallelo, che vogliono anche `LARAVEL_PARALLEL_TESTING`).
        // shortcut: ogni processo lascia in `storage/framework/testing/disks` la sua cartella `local_test_<casuale>` (con i file dell'ultimo test), che nessuno toglie: da ripulire a mano se si accumulano.
        $_SERVER['TEST_TOKEN'] ??= bin2hex(random_bytes(4));
        Storage::fake('local');

        // Nessuna chiamata a servizi esterni nei test (#88): ogni richiesta HTTP va simulata con `Http::fake`.
        // Il token di Google è sempre valido: dopo uno spostamento dell'orologio `VerificaAccountGoogle` lo chiede, anche per
        // l'utente che `actingAs` porta in memoria con `google_verificato_il` vecchio. Un'altra risposta: `httpDaCapo`.
        $this->httpDaCapo();

        // Socialite ha il suo client Guzzle, che `Http::preventStrayRequests` non copre (#88): senza `Socialite::fake` una richiesta a Google non parte.
        // Il controller dell'accesso prende ogni eccezione e la trasforma in «Google non ha confermato l'accesso», quindi la richiesta si registra anche
        // e il test fallisce a fine corsa (`tearDown`), a meno che non la aspetti e la svuoti.
        config(['services.google.guzzle' => ['handler' => function (RequestInterface $richiesta) {
            $this->richiesteGoogleNonSimulate[] = $richiesta->getMethod().' '.$richiesta->getUri();

            // Una promessa respinta, non un'eccezione lanciata dall'handler: Guzzle la rilancia lui, senza lasciare in giro i suoi gestori d'errore.
            return Create::rejectionFor(new ConnectException('Richiesta a Google non simulata: nei test usa Socialite::fake.', $richiesta));
        }]]);
    }

    protected function tearDown(): void
    {
        $this->assertSame([], $this->richiesteGoogleNonSimulate, 'Il test ha chiamato Google senza Socialite::fake.');

        parent::tearDown();
    }

    /**
     * Un client HTTP nuovo: tra due `Http::fake` vince la prima risposta che corrisponde, e un test non potrebbe
     * cambiare quella di prima. Il divieto delle richieste non simulate resta; il token di Google è valido, salvo `$fake`
     * (o salvo `null`: nessuna risposta, il test simula da sé). Un `Http::fake` diretto sul token di Google non serve a nulla: la risposta
     * di default viene per prima e vince; per un'altra risposta si passa da qui.
     */
    protected function httpDaCapo(?array $fake = []): void
    {
        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstance(Factory::class);
        Http::preventStrayRequests();

        if ($fake !== null) {
            Http::fake($fake + ['oauth2.googleapis.com/token' => Http::response(['access_token' => 'token-di-accesso', 'expires_in' => 3600])]);
        }
    }

    /**
     * Un utente con un'assegnazione. `$ruolo` è il nome di un ruolo predefinito o un Ruolo; `$assegnazione`
     * accetta gli attributi di Assegnazione (scade_il, tutti_i_conti, nomina_firmata_il...) e `conti`.
     */
    protected function utenteCon(string|Ruolo $ruolo, array $assegnazione = [], array $utente = []): User
    {
        $utente = User::factory()->create($utente);
        $this->assegna($utente, $ruolo, $assegnazione);

        return $utente;
    }

    protected function assegna(User $utente, string|Ruolo $ruolo, array $attributi = []): Assegnazione
    {
        $ruolo = $ruolo instanceof Ruolo ? $ruolo : Ruolo::where('nome', $ruolo)->firstOrFail();
        $conti = $attributi['conti'] ?? null;
        unset($attributi['conti']);

        $assegnazione = Assegnazione::create($attributi + ['user_id' => $utente->id, 'ruolo_id' => $ruolo->id, 'tutti_i_conti' => $conti === null]);
        foreach ($conti ?? [] as $conto) {
            \DB::table('assegnazione_conto')->insert(['assegnazione_id' => $assegnazione->id, 'conto_id' => $conto]);
        }

        return $assegnazione;
    }
}
