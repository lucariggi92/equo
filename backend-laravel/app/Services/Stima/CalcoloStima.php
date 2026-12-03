<?php

namespace App\Services\Stima;

use App\Models\Intervention;
use App\Models\InterventionComponent;
use App\Models\LaborHour;
use App\Models\LaborRate;
use App\Models\Markup;
use App\Models\PartQuality;
use App\Models\Setting;
use InvalidArgumentException;

/**
 * Calcolo della stima e del verdetto (task L4): stessa logica della procedura MySQL
 * calcola_stima / prepara_stima (database-mysql/queries/calcolo_stima.sql), provata nella fase 1.
 *
 * Regole:
 *  - importi netti di IVA; l'IVA (settings.iva_pct) si applica una volta sola, alla fine;
 *  - ricarico solo sui ricambi, riga per riga, da markups(tipo di officina, tipo di prezzo);
 *  - ore fatturate = la maggiore tra ore stimate e settings.ore_minime;
 *  - manca un prezzo, la tariffa, le ore, o l'olio in tagliando/cambio olio: completo = false,
 *    verdetto "dati_insufficienti";
 *  - verdetto: equo fino a +10%, sopra_media fino a +25%, oltre anomalo; sotto -25% resta equo con avviso.
 * Gli arrotondamenti sono quelli di MySQL (vedi Decimale).
 */
final class CalcoloStima
{
    public const QUALITA = ['originale', 'equivalente', 'economico'];

    public const OFFICINE = ['concessionaria', 'generica', 'catena'];

    /** Riga che porta le ore di un preventivo con più lavori al minimo fatturato. */
    public const MINIMO_OFFICINA = "Minimo dell'officina";

    /** Interventi che senza olio motore non sono completi. */
    public const INTERVENTI_CON_OLIO = ['Tagliando completo', 'Cambio olio e filtro'];

    public function calcola(int $varianteId, int $interventoId, string $qualita, int $regioneId, string $officina, ?string $preventivo = null, ?Sostituzioni $sostituzioni = null): Stima
    {
        $this->controlla($qualita, $officina);
        $impostazioni = $this->impostazioni();
        [$righe, $olioMancante] = $this->righeLavoro($varianteId, $interventoId, $qualita, $regioneId, $officina,
            $impostazioni['ore_minime'], $sostituzioni ?? new Sostituzioni);

        return $this->riassumi($righe, $olioMancante, $preventivo, $impostazioni);
    }

    /**
     * N1: più lavori nello stesso preventivo. Le righe si sommano senza arrotondarle, l'IVA si applica una volta alla fine;
     * le ore si sommano e il minimo dell'officina vale una volta sola, come riga a parte. Se un lavoro non è completo
     * non c'è verdetto. I lavori con ricambi in comune vanno esclusi prima (LavoriCompresi).
     *
     * @param  list<int>  $interventiId  da 2 in su, tutti diversi; l'ordine non conta
     */
    public function calcolaLavori(int $varianteId, array $interventiId, string $qualita, int $regioneId, string $officina, ?string $preventivo = null): StimaLavori
    {
        $this->controlla($qualita, $officina);
        if (count($interventiId) < 2 || count(array_unique($interventiId)) !== count($interventiId)) {
            throw new InvalidArgumentException('Servono almeno due lavori, tutti diversi');
        }
        $impostazioni = $this->impostazioni();
        $nomi = Intervention::whereIn('id', $interventiId)->pluck('nome', 'id');
        sort($interventiId);

        $lavori = [];
        $righe = [];
        $mancanti = [];
        $completo = true;
        foreach ($interventiId as $id) {
            [$righeLavoro, $olioMancante] = $this->righeLavoro($varianteId, $id, $qualita, $regioneId, $officina, '0', new Sostituzioni);
            $lavori[$id] = $stima = $this->riassumi($righeLavoro, $olioMancante, null, $impostazioni);
            $righe = [...$righe, ...$righeLavoro];
            $completo = $completo && $stima->completo;
            foreach ($stima->mancanti as $voce) {
                $mancanti[] = "{$nomi[$id]}: {$voce}";
            }
            if ($stima->manodoperaPresente !== true) {
                $mancanti[] = "{$nomi[$id]}: tempo di lavoro";
            }
        }

        $manodopera = array_values(array_filter($righe, fn (RigaStima $r) => ! $r->eRicambio()));
        $manodoperaPresente = count($manodopera) === count($interventiId);
        if ($manodoperaPresente) {
            $ore = Decimale::somma(...array_map(fn (RigaStima $r) => $r->quantita, $manodopera));
            $differenza = Decimale::meno($impostazioni['ore_minime'], $ore);
            if (Decimale::confronta($differenza, '0') > 0) {
                $tariffa = $manodopera[0]->prezzoNetto;
                $totale = Decimale::arrotonda(Decimale::per($differenza, $tariffa), 4);
                $righe[] = new RigaStima(
                    tipo: 'manodopera',
                    voce: self::MINIMO_OFFICINA,
                    quantita: Decimale::arrotonda($differenza, 2),
                    prezzoNetto: $tariffa,
                    metodo: 'assunzione',
                    totaleNetto: $totale,
                    totaleMin: $totale,
                    totaleMax: $totale,
                );
            }
        }

        return new StimaLavori(
            $this->riassumi($righe, false, $preventivo, $impostazioni, $completo, $mancanti, $manodoperaPresente),
            $lavori,
        );
    }

    private function controlla(string $qualita, string $officina): void
    {
        if (! in_array($qualita, self::QUALITA, true)) {
            throw new InvalidArgumentException("Qualità non valida: {$qualita}");
        }
        if (! in_array($officina, self::OFFICINE, true)) {
            throw new InvalidArgumentException("Tipo di officina non valido: {$officina}");
        }
    }

    /** @return array<string, string> */
    private function impostazioni(): array
    {
        return Setting::whereIn('chiave', ['iva_pct', 'ore_minime', 'soglia_sopra_media', 'soglia_anomalo', 'soglia_molto_sotto'])
            ->pluck('valore', 'chiave')->all();
    }

    /** @return array{0: list<RigaStima>, 1: bool} le righe di un lavoro e se manca l'olio */
    private function righeLavoro(int $varianteId, int $interventoId, string $qualita, int $regioneId, string $officina, string $oreMinime, Sostituzioni $sostituzioni): array
    {
        $righe = [...$this->righeRicambi($varianteId, $interventoId, $qualita, $officina, $sostituzioni)];
        $manodopera = $this->rigaManodopera($varianteId, $interventoId, $regioneId, $officina, $oreMinime, $sostituzioni);
        if ($manodopera !== null) {
            $righe[] = $manodopera;
        }
        // stesso ordine della procedura: prima i ricambi per nome, poi la manodopera
        usort($righe, fn (RigaStima $a, RigaStima $b) => [$b->tipo, $a->voce] <=> [$a->tipo, $b->voce]);

        $nomeIntervento = Intervention::whereKey($interventoId)->value('nome');
        $olioMancante = in_array($nomeIntervento, self::INTERVENTI_CON_OLIO, true)
            && ! collect($righe)->contains(fn (RigaStima $r) => $r->eRicambio() && $r->voce === 'Olio motore');

        return [$righe, $olioMancante];
    }

    /**
     * Somme, IVA, completezza e verdetto. Con più lavori completezza, mancanti e manodopera arrivano già decisi lavoro per lavoro.
     *
     * @param  list<RigaStima>  $righe
     * @param  array<string, string>  $impostazioni
     * @param  list<string>|null  $mancanti
     */
    private function riassumi(array $righe, bool $olioMancante, ?string $preventivo, array $impostazioni,
        ?bool $completo = null, ?array $mancanti = null, ?bool $manodoperaPresente = null): Stima
    {
        $iva = Decimale::diviso($impostazioni['iva_pct'], '100', 2);      // 22.00 / 100 = 0.220000
        $ricambi = array_values(array_filter($righe, fn (RigaStima $r) => $r->eRicambio()));
        $mancanti ??= array_values(array_map(fn (RigaStima $r) => $r->voce, array_filter($ricambi, fn (RigaStima $r) => $r->totaleNetto === null)));
        if ($olioMancante) {
            $mancanti[] = 'Olio motore (quantità non nota)';
        }

        $ciSonoRighe = $righe !== [];
        $somma = fn (callable $valore) => $ciSonoRighe ? Decimale::sommaSql(array_map($valore, $righe)) : null;
        $r2 = fn (?string $x) => $x === null ? null : Decimale::arrotonda($x, 2);

        $totale = $somma(fn (RigaStima $r) => $r->totaleNetto);
        $totaleMin = $somma(fn (RigaStima $r) => $r->totaleMin);
        $totaleMax = $somma(fn (RigaStima $r) => $r->totaleMax);
        $valoreRicambi = $somma(fn (RigaStima $r) => $r->eRicambio() ? $r->totaleNetto : '0');
        $quota = function (callable $condizione) use ($somma, $valoreRicambi): ?string {
            if ($valoreRicambi === null || Decimale::confronta($valoreRicambi, '0') === 0) {
                return null;
            }
            $parte = $somma(fn (RigaStima $r) => $r->eRicambio() && $condizione($r) ? $r->totaleNetto : '0');

            return $parte === null ? null : Decimale::arrotonda(Decimale::diviso(Decimale::per('100', $parte), $valoreRicambi, 4), 0);
        };

        $manodoperaPresente ??= $ciSonoRighe ? count($ricambi) < count($righe) : null;
        $completo ??= count($ricambi) > 0
            && count($mancanti) === 0
            && $manodoperaPresente === true
            && ! $olioMancante;
        $stima = $r2($totale === null ? null : Decimale::per($totale, Decimale::somma('1', $iva)));

        [$scostamento, $esito, $avviso] = $this->verdetto($preventivo, $stima, $completo, $impostazioni);

        return new Stima(
            righe: $righe,
            ricambiNetto: $r2($somma(fn (RigaStima $r) => $r->eRicambio() ? $r->ricambioNetto : '0')),
            ricaricoNetto: $r2($somma(fn (RigaStima $r) => $r->eRicambio() ? $r->ricaricoNetto : '0')),
            manodoperaNetto: $r2($somma(fn (RigaStima $r) => $r->eRicambio() ? '0' : $r->totaleNetto)),
            imponibile: $r2($totale),
            iva: $r2($totale === null ? null : Decimale::per($totale, $iva)),
            stimaIvaInclusa: $stima,
            stimaDa: $r2($totaleMin === null ? null : Decimale::per($totaleMin, Decimale::somma('1', $iva))),
            stimaA: $r2($totaleMax === null ? null : Decimale::per($totaleMax, Decimale::somma('1', $iva))),
            ricambiRichiesti: $ciSonoRighe ? count($ricambi) : null,
            ricambiConPrezzo: $ciSonoRighe ? count($ricambi) - count(array_filter($ricambi, fn (RigaStima $r) => $r->totaleNetto === null)) : null,
            ricambiVerificatiPct: $quota(fn (RigaStima $r) => $r->metodo === 'rilevato'),
            ricambiIndicativiPct: $quota(fn (RigaStima $r) => $r->metodo === 'indicativo'),
            ricambiStimatiPct: $quota(fn (RigaStima $r) => $r->daAvvalorare === true && $r->metodo !== 'indicativo'),
            manodoperaPresente: $manodoperaPresente,
            completo: $completo,
            mancanti: $mancanti,
            preventivo: $preventivo === null ? null : Decimale::arrotonda($preventivo, 2),
            scostamentoPct: $scostamento,
            esito: $esito,
            avviso: $avviso,
        );
    }

    /** @return iterable<RigaStima> */
    private function righeRicambi(int $varianteId, int $interventoId, string $qualita, string $officina, Sostituzioni $sostituzioni): iterable
    {
        $composizione = InterventionComponent::with('componente')
            ->where('variante_id', $varianteId)
            ->where('intervento_id', $interventoId)
            ->get();

        foreach ($composizione as $voce) {
            $ricambio = PartQuality::where('variante_id', $varianteId)
                ->where('componente_id', $voce->componente_id)
                ->where('qualita', $qualita)
                ->first()?->ricambio;
            $prezzo = $ricambio?->prezzoCorrente;
            $sostituto = $ricambio === null ? null : $sostituzioni->prezzoRicambio($ricambio->id);
            $tipoFonte = $prezzo?->tipo_fonte ?? ($sostituto === null ? null : 'media');
            $ricarico = $tipoFonte === null ? null : ($sostituzioni->ricarico($officina, $tipoFonte) ?? Markup::correnti()
                ->where('tipo_officina', $officina)
                ->where('tipo_fonte', $tipoFonte)
                ->value('fattore'));

            $q = $voce->quantita;
            $p = $sostituto ?? $prezzo?->prezzo_netto;
            $pMin = $sostituto ?? $prezzo?->prezzo_min ?? $p;
            $pMax = $sostituto ?? $prezzo?->prezzo_max ?? $p;
            $r4 = fn (string $x) => Decimale::arrotonda($x, 4);
            $conRicarico = $p !== null && $ricarico !== null;
            $uno = $conRicarico ? Decimale::somma('1', $ricarico) : null;

            yield new RigaStima(
                tipo: 'ricambio',
                voce: $voce->componente->descrizione,
                quantita: $q,
                produttore: $ricambio?->produttore,
                codice: $ricambio?->codice,
                generico: $ricambio?->generico,
                prezzoNetto: $p,
                tipoFonte: $tipoFonte,
                metodo: $sostituto === null ? $prezzo?->metodo : 'rilevato',
                daAvvalorare: $sostituto === null ? $prezzo?->da_avvalorare : false,
                ricarico: $ricarico,
                ricambioNetto: $p === null ? null : $r4(Decimale::per($q, $p)),
                ricaricoNetto: $conRicarico ? $r4(Decimale::per($q, $p, $ricarico)) : null,
                totaleNetto: $conRicarico ? $r4(Decimale::per($q, $p, $uno)) : null,
                totaleMin: $conRicarico ? $r4(Decimale::per($q, $pMin, $uno)) : null,
                totaleMax: $conRicarico ? $r4(Decimale::per($q, $pMax, $uno)) : null,
            );
        }
    }

    private function rigaManodopera(int $varianteId, int $interventoId, int $regioneId, string $officina, string $oreMinime, Sostituzioni $sostituzioni): ?RigaStima
    {
        $ore = LaborHour::where('variante_id', $varianteId)->where('intervento_id', $interventoId)->first();
        $tariffa = LaborRate::correnti()->where('regione_id', $regioneId)->where('tipo_officina', $officina)->first();
        $oreNuove = $sostituzioni->ore($varianteId, $interventoId);
        $tariffaNuova = $sostituzioni->tariffa($regioneId, $officina);
        $valoreOre = $oreNuove ?? $ore?->ore;
        $valoreTariffa = $tariffaNuova ?? $tariffa?->tariffa_oraria_netta;
        if ($valoreOre === null || $valoreTariffa === null) {
            return null;
        }
        // un valore sostituito conta come rilevato: serve solo a vedere l'effetto di valori nuovi
        $origineOre = $oreNuove === null ? $ore->origine : 'reale';
        $origineTariffa = $tariffaNuova === null ? $tariffa->origine : 'reale';

        $oreFatturate = Decimale::max($valoreOre, $oreMinime);
        $totale = Decimale::arrotonda(Decimale::per($oreFatturate, $valoreTariffa), 4);

        return new RigaStima(
            tipo: 'manodopera',
            voce: "Manodopera ({$origineOre}, tariffa {$origineTariffa})",
            quantita: Decimale::arrotonda($oreFatturate, 2),
            prezzoNetto: $valoreTariffa,
            metodo: $origineOre === 'reale' && $origineTariffa === 'reale' ? 'rilevato' : 'assunzione',
            totaleNetto: $totale,
            totaleMin: $totale,
            totaleMax: $totale,
        );
    }

    /**
     * @param  array<string, string>  $impostazioni
     * @return array{0: ?string, 1: ?string, 2: ?string} scostamento %, esito, avviso
     */
    private function verdetto(?string $preventivo, ?string $stima, bool $completo, array $impostazioni): array
    {
        if ($preventivo === null) {
            return [null, null, null];
        }
        $preventivo = Decimale::arrotonda($preventivo, 2);
        if ($stima === null || Decimale::confronta($stima, '0') === 0) {
            return [null, $completo ? null : 'dati_insufficienti', null];
        }

        $rapporto = Decimale::diviso(Decimale::meno($preventivo, $stima), $stima, 2);    // (preventivo - stima) / stima
        $scostamento = Decimale::arrotonda(Decimale::per($rapporto, '100'), 1);

        $esito = match (true) {
            ! $completo => 'dati_insufficienti',
            Decimale::confronta($rapporto, $impostazioni['soglia_sopra_media']) <= 0 => 'equo',
            Decimale::confronta($rapporto, $impostazioni['soglia_anomalo']) <= 0 => 'sopra_media',
            default => 'anomalo',
        };
        $avviso = $completo && Decimale::confronta($rapporto, $impostazioni['soglia_molto_sotto']) < 0
            ? 'molto sotto la stima: verifica cosa è incluso'
            : null;

        return [$scostamento, $esito, $avviso];
    }
}
