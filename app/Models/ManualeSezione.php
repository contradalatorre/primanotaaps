<?php

namespace App\Models;

use Closure;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Una sezione del manuale di classificazione (glossario: Manuale di classificazione). Il `codice` è il suo numero, quello di
 * «manuale § 9»: lo dà l'app alla creazione e non cambia più.
 */
#[Fillable(['titolo', 'corpo'])]
class ManualeSezione extends Model
{
    protected $table = 'manuale_sezioni';

    /** Il browser manda CRLF: si salva sempre con LF, così salvare senza cambiare nulla non risulta una modifica. */
    protected function corpo(): Attribute
    {
        return Attribute::set(fn (string $v) => preg_replace('/\r\n?/', "\n", $v));
    }

    /** Il testo è Markdown scritto da chi ha `gestire_regole`: l'HTML grezzo e i link `javascript:` non passano. */
    public function html(): string
    {
        return Str::markdown($this->corpo, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }

    public function istantanea(): array
    {
        return $this->only(['codice', 'titolo', 'corpo']);
    }

    /** Un'impronta del testo visto: chi salva rimanda quella che ha letto, e se nel frattempo è cambiata non sovrascrive. */
    public function versione(): string
    {
        return hash('sha256', json_encode($this->only(['titolo', 'corpo'])));
    }

    /**
     * Il manuale intero in Markdown, con le spiegazioni delle tipologie attive: l'esportazione, e il testo che riceve l'AI (#66).
     *
     * @param  ?Closure  $maschera  per l'AI: ogni testo (titoli, corpi e spiegazioni, non i nomi delle tipologie nelle intestazioni: devono restare uguali a quelli dello schema)
     *                              passa dallo stesso trattamento della pagina (`html()`: HTML grezzo e link `javascript:` tolti), diventa testo semplice e poi va alla funzione,
     *                              così un tag o un commento scritto nel manuale non arriva al prompt
     */
    public static function testo(?Closure $maschera = null): string
    {
        $pulisci = fn (string $markdown) => $maschera ? $maschera(self::inTesto($markdown)) : $markdown;
        $testo = "# Manuale di classificazione\n\n";
        foreach (static::orderBy('id')->get() as $s) {
            $testo .= "## § {$s->codice} {$pulisci($s->titolo)}\n\n{$pulisci($s->corpo)}\n\n";
        }
        $testo .= "## § tipologie Le tipologie\n\n";
        foreach (Tipologia::attive()->orderBy('verso')->orderBy('nome')->get() as $t) {
            $testo .= "### {$t->nome} (".Tipologia::VERSI[$t->verso].")\n\n{$pulisci((string) $t->spiegazione)}\n\n";
        }

        return rtrim($testo)."\n";
    }

    private static function inTesto(string $markdown): string
    {
        $html = Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]);

        return trim(html_entity_decode(strip_tags(preg_replace('#</(p|h[1-6]|li|pre|blockquote|tr)>#i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
