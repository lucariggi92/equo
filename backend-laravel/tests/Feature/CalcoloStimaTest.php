<?php

namespace Tests\Feature;

use App\Models\Intervention;
use App\Models\LaborHour;
use App\Models\Region;
use App\Models\Variant;
use App\Services\Stima\CalcoloStima;
use App\Services\Stima\Decimale;
use App\Services\Stima\LavoriCompresi;
use App\Services\Stima\Stima;
use App\Services\Stima\StimaLavori;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * L4: il calcolo PHP dà gli stessi risultati della procedura MySQL calcola_stima.
 * I valori attesi sono quelli restituiti dalla procedura il 16/11/2026 sugli stessi dati
 * (il confronto completo, 14.202 casi, si rifà con: php artisan equo:confronta-stime).
 */
class CalcoloStimaTest extends TestCase
{
    private function stima(string $modello, string $intervento, string $qualita, string $officina, string $regione, ?string $preventivo = null): Stima
    {
        return app(CalcoloStima::class)->calcola(
            Variant::whereHas('modello', fn ($q) => $q->where('nome', $modello))->value('id'),
            Intervention::where('nome', $intervento)->value('id'),
            $qualita,
            Region::where('nome', $regione)->value('id'),
            $officina,
            $preventivo,
        );
    }

    public function test_tagliando_panda_riepilogo_completo(): void
    {
        $s = $this->stima('Panda (319)', 'Tagliando completo', 'equivalente', 'generica', 'Lombardia', '230');

        $this->assertSame('72.32', $s->ricambiNetto);
        $this->assertSame('18.08', $s->ricaricoNetto);
        $this->assertSame('76.14', $s->manodoperaNetto);
        $this->assertSame('166.53', $s->imponibile);
        $this->assertSame('36.64', $s->iva);
        $this->assertSame('203.17', $s->stimaIvaInclusa);
        $this->assertSame('189.85', $s->stimaDa);
        $this->assertSame('216.49', $s->stimaA);
        $this->assertSame([5, 5], [$s->ricambiRichiesti, $s->ricambiConPrezzo]);
        $this->assertSame(['100', '0', '0'], [$s->ricambiVerificatiPct, $s->ricambiIndicativiPct, $s->ricambiStimatiPct]);
        $this->assertTrue($s->completo);
        $this->assertSame([], $s->mancanti);
        $this->assertSame(['13.2', 'sopra_media', null], [$s->scostamentoPct, $s->esito, $s->avviso]);
    }

    public function test_dettaglio_tagliando_panda(): void
    {
        $righe = $this->stima('Panda (319)', 'Tagliando completo', 'equivalente', 'generica', 'Lombardia')->toArray()['dettaglio'];

        $this->assertSame(['Candela', 'Filtro abitacolo', 'Filtro aria', 'Filtro olio', 'Olio motore', 'Manodopera (tempario, tariffa assunzione)'],
            array_column($righe, 'voce'));
        $filtro = $righe[3];
        $this->assertSame(['MANN-FILTER', 'W 610/3', '4.34', 'rilevato', '25', '5.43', '5.34', '5.51'],
            [$filtro['produttore'], $filtro['codice'], $filtro['prezzo_unitario_netto'], $filtro['metodo'],
                $filtro['ricarico_pct'], $filtro['totale_netto'], $filtro['da'], $filtro['a']]);
        $manodopera = $righe[5];
        $this->assertSame(['1.41', '54.00', '76.14'], [$manodopera['quantita'], $manodopera['prezzo_unitario_netto'], $manodopera['totale_netto']]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: ?string}> */
    public static function verdetti(): array
    {
        return [
            'sopra la media' => ['250', '23.0', 'sopra_media', null],
            'anomalo' => ['310', '52.6', 'anomalo', null],
            'molto sotto, con avviso' => ['130', '-36.0', 'equo', 'molto sotto la stima: verifica cosa è incluso'],
        ];
    }

    #[DataProvider('verdetti')]
    public function test_verdetti_sul_tagliando_panda(string $preventivo, string $scostamento, string $esito, ?string $avviso): void
    {
        $s = $this->stima('Panda (319)', 'Tagliando completo', 'equivalente', 'generica', 'Lombardia', $preventivo);

        $this->assertSame([$scostamento, $esito, $avviso], [$s->scostamentoPct, $s->esito, $s->avviso]);
    }

    /**
     * Dal 14/12/2026 tutte le versioni hanno la quantità d'olio: per provare il caso "olio mancante" si toglie
     * per un momento la riga dell'olio del tagliando della Clio in equo_test e la si rimette subito dopo.
     */
    private function senzaOlioDellaClio(callable $calcolo): mixed
    {
        $olio = DB::connection('import')->table('intervention_components')
            ->where('variante_id', Variant::whereHas('modello', fn ($q) => $q->where('nome', 'Clio IV (BH)'))->value('id'))
            ->where('intervento_id', Intervention::where('nome', 'Tagliando completo')->value('id'))
            ->where('componente_id', DB::table('components')->where('descrizione', 'Olio motore')->value('id'));
        $riga = (array) $olio->clone()->first();
        $this->assertNotEmpty($riga, 'la Clio dovrebbe avere la riga dell\'olio');
        $olio->clone()->delete();
        try {
            return $calcolo();
        } finally {
            DB::connection('import')->table('intervention_components')->insert($riga);
        }
    }

    public function test_tagliando_senza_olio_non_e_completo(): void
    {
        $s = $this->senzaOlioDellaClio(fn () => $this->stima('Clio IV (BH)', 'Tagliando completo', 'equivalente', 'generica', 'Lombardia', '200'));

        $this->assertSame(['176.67', '163.06', '190.27'], [$s->stimaIvaInclusa, $s->stimaDa, $s->stimaA]);
        $this->assertFalse($s->completo);
        $this->assertSame(['Olio motore (quantità non nota)'], $s->mancanti);
        $this->assertSame(['13.2', 'dati_insufficienti'], [$s->scostamentoPct, $s->esito]);
    }

    public function test_qualita_originale_senza_prezzi(): void
    {
        $s = $this->stima('Panda (319)', 'Tagliando completo', 'originale', 'generica', 'Lombardia', '230');

        $this->assertSame('141.87', $s->stimaIvaInclusa);
        $this->assertFalse($s->completo);
        $this->assertEqualsCanonicalizing(['Filtro olio', 'Filtro aria', 'Filtro abitacolo', 'Candela'], $s->mancanti);
        $this->assertSame(['62.1', 'dati_insufficienti'], [$s->scostamentoPct, $s->esito]);
    }

    public function test_altra_regione_e_officina(): void
    {
        $s = $this->stima('Golf VII (5G1)', 'Freni anteriori', 'economico', 'concessionaria', 'Lazio');

        $this->assertSame(['269.49', '253.04', '285.94'], [$s->stimaIvaInclusa, $s->stimaDa, $s->stimaA]);
        $this->assertTrue($s->completo);
        $this->assertNull($s->esito);
    }

    public function test_intervento_che_non_esiste_su_quella_auto(): void
    {
        // la Yaris ibrida non ha frizione: nessuna riga, nessuna stima
        $s = $this->stima('Yaris III (XP13)', 'Frizione', 'equivalente', 'generica', 'Lombardia', '500');

        $this->assertSame([], $s->righe);
        $this->assertNull($s->stimaIvaInclusa);
        $this->assertFalse($s->completo);
        $this->assertSame('dati_insufficienti', $s->esito);
    }

    public function test_valori_non_ammessi_rifiutati(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->stima('Panda (319)', 'Tagliando completo', 'usato', 'generica', 'Lombardia');
    }

    // ---------------------------------------------------------------- più lavori (N1)

    /** @param  list<string>  $interventi */
    private function lavori(string $modello, array $interventi, ?string $preventivo = null): StimaLavori
    {
        return app(CalcoloStima::class)->calcolaLavori(
            Variant::whereHas('modello', fn ($q) => $q->where('nome', $modello))->value('id'),
            array_map(fn ($nome) => Intervention::where('nome', $nome)->value('id'), $interventi),
            'equivalente',
            Region::where('nome', 'Lombardia')->value('id'),
            'generica',
            $preventivo,
        );
    }

    public function test_il_minimo_dell_officina_vale_una_volta_sola(): void
    {
        // batteria 0,20 h + filtro abitacolo 0,20 h: il minimo porta a 0,50 h in tutto, non a 0,50 h per lavoro
        $s = $this->lavori('Panda (319)', ['Batteria', 'Filtro abitacolo']);

        $this->assertSame('27.00', $s->totale->manodoperaNetto);     // 0,50 x 54; con l'IVA 32,94
        $ore = array_values(array_filter($s->totale->righe, fn ($r) => ! $r->eRicambio()));
        $this->assertSame(['0.20', '0.20', '0.10'], array_column($ore, 'quantita'));
        $this->assertSame(CalcoloStima::MINIMO_OFFICINA, $ore[2]->voce);
    }

    public function test_sopra_il_minimo_la_somma_e_esatta_per_ogni_coppia_ammessa(): void
    {
        $panda = Variant::whereHas('modello', fn ($q) => $q->where('nome', 'Panda (319)'))->value('id');
        $compresi = app(LavoriCompresi::class);
        $calcolo = app(CalcoloStima::class);
        $regione = Region::where('nome', 'Lombardia')->value('id');
        $ids = Intervention::orderBy('id')->pluck('id')->all();
        $somma = fn ($s) => Decimale::somma(...array_map(fn ($r) => $r->totaleNetto, $s->righe));
        $provate = 0;
        foreach ($ids as $n => $a) {
            foreach (array_slice($ids, $n + 1) as $b) {
                if ($compresi->ricambiInComune($panda, $a, $b)) {
                    continue;
                }
                $singole = array_map(fn ($id) => $calcolo->calcola($panda, $id, 'equivalente', $regione, 'generica'), [$a, $b]);
                $insieme = $calcolo->calcolaLavori($panda, [$a, $b], 'equivalente', $regione, 'generica');
                $oreVere = array_map(fn ($id) => LaborHour::where('variante_id', $panda)->where('intervento_id', $id)->value('ore'), [$a, $b]);
                if (min($oreVere) < 0.5) {
                    continue;   // qui il minimo cambia la somma: lo prova il test precedente
                }
                $this->assertSame(Decimale::somma($somma($singole[0]), $somma($singole[1])), $somma($insieme->totale), "{$a}+{$b}");
                $provate++;
            }
        }
        $this->assertGreaterThan(20, $provate);
    }

    public function test_l_ordine_dei_lavori_non_conta(): void
    {
        $a = $this->lavori('Panda (319)', ['Batteria', 'Frizione', 'Freni anteriori'], '900');
        $b = $this->lavori('Panda (319)', ['Freni anteriori', 'Batteria', 'Frizione'], '900');

        $this->assertEquals($a, $b);
    }

    public function test_un_lavoro_incompleto_toglie_il_verdetto_e_dice_quale(): void
    {
        $s = $this->senzaOlioDellaClio(fn () => $this->lavori('Clio IV (BH)', ['Tagliando completo', 'Freni anteriori'], '500'));

        $this->assertFalse($s->totale->completo);
        $this->assertSame('dati_insufficienti', $s->totale->esito);
        $this->assertContains('Tagliando completo: Olio motore (quantità non nota)', $s->totale->mancanti);
    }

    public function test_meno_di_due_lavori_o_doppioni_non_si_calcolano(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->lavori('Panda (319)', ['Batteria', 'Batteria']);
    }
}
