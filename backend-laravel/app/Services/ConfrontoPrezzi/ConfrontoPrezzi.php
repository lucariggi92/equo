<?php

namespace App\Services\ConfrontoPrezzi;

use App\Services\Stima\CalcoloStima;
use App\Services\Stima\Decimale;
use App\Services\Stima\Sostituzioni;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Issue #7: confronta ogni voce di prezzo di EQUO (ricambi, ore, tariffe, ricarichi) con le rilevazioni
 * del nuovo metodo. Solo letture: i valori nuovi restano in memoria (Sostituzioni) e finiscono nell'Excel.
 *
 * Regole per il valore nuovo:
 *  - si scartano le rilevazioni di più di 3 anni prima della data del confronto;
 *  - ricambi (come la raccolta mensile, #6): mediana per gruppo proprietario, si tolgono i gruppi oltre
 *    il 50% dalla mediana, servono almeno 2 gruppi; passa le regole se cambia entro il 20%;
 *  - ore: solo rilevazioni per motore; basta un tempario (D7);
 *  - tariffe: mediana delle fonti dell'area e di quelle nazionali; passa le regole con almeno 3 gruppi
 *    e scarto tra fonti entro il 25% (D7);
 *  - ricarichi: mediana; passa le regole con almeno 2 gruppi.
 */
final class ConfrontoPrezzi
{
    public const INTERVENTI_EFFETTO = ['Tagliando completo', 'Pastiglie freno anteriori', 'Cinghia distribuzione'];

    public const REGIONI_EFFETTO = ['Lombardia', 'Lazio', 'Campania'];

    private const SOGLIA_IN_LINEA = 5.0;

    /** @var array<string, list<Rilevazione>> rilevazioni per "tipo#chiave" */
    private array $perChiave = [];

    /** @var array<string, array<int, true>> rilevazioni usate (per identità) per fonte */
    private array $usate = [];

    private CarbonImmutable $limiteVecchie;

    /**
     * @param  list<Rilevazione>  $rilevazioni
     * @param  list<Fonte>  $fonti
     */
    public function __construct(
        private readonly array $rilevazioni,
        private readonly array $fonti,
        private readonly CarbonImmutable $data,
        private readonly CalcoloStima $calcolo,
    ) {
        foreach ($rilevazioni as $r) {
            $this->perChiave[$r->tipo.'#'.$r->chiave][] = $r;
        }
        $this->limiteVecchie = $data->subYears(3);
    }

    /** @return array<string, list<array<string, mixed>>> fogli => righe (chiave = intestazione di colonna) */
    public function esegui(): array
    {
        $ricambi = $this->ricambi();
        $ore = $this->ore();
        $tariffe = $this->tariffe();
        $ricarichi = $this->ricarichi();

        $sostituzioni = new Sostituzioni(
            prezziRicambi: $ricambi['sostituzioni'],
            ore: $ore['sostituzioni'],
            tariffe: $tariffe['sostituzioni'],
            ricarichi: $ricarichi['sostituzioni'],
        );
        $effetto = $this->effetto($sostituzioni);

        $fogli = [
            'Ricambi' => $ricambi['righe'],
            'Ore di lavoro' => $ore['righe'],
            'Tariffe orarie' => $tariffe['righe'],
            'Ricarichi' => $ricarichi['righe'],
        ];

        return [
            'Riepilogo' => $this->riepilogo($fogli, $effetto),
            ...$fogli,
            'Effetto sulle stime' => $effetto,
            'Fonti' => $this->foglioFonti(),
            'Legenda' => $this->legenda(),
        ];
    }

    /** @return array{righe: list<array<string, mixed>>, sostituzioni: array<int, string>} */
    private function ricambi(): array
    {
        $prezzi = DB::table('part_prices as p')
            ->join('spare_parts as s', 's.id', '=', 'p.ricambio_id')
            ->whereNull('p.valido_al')
            ->orderBy('s.produttore')->orderBy('s.codice')
            ->get(['p.ricambio_id', 'p.prezzo_netto', 'p.metodo', 'p.n_campioni', 'p.data_rilevazione', 's.produttore', 's.codice', 's.descrizione', 's.generico']);
        $usi = DB::table('part_qualities as q')
            ->join('variants as v', 'v.id', '=', 'q.variante_id')
            ->join('car_models as m', 'm.id', '=', 'v.modello_id')
            ->join('components as c', 'c.id', '=', 'q.componente_id')
            ->get(['q.ricambio_id', 'q.qualita', 'm.nome as modello', 'c.descrizione as componente'])
            ->groupBy('ricambio_id');

        $righe = [];
        $sostituzioni = [];
        foreach ($prezzi as $p) {
            $usiRicambio = $usi->get($p->ricambio_id, collect());
            $rilevazioni = $this->recenti('ricambio', "{$p->produttore}|{$p->codice}");
            $esito = $this->valoreRicambio($rilevazioni['valide'], $p->prezzo_netto);
            if ($esito['valore'] !== null) {
                $sostituzioni[$p->ricambio_id] = $esito['valore'];
            }
            [$motivo, $dettaglio] = $esito['valore'] === null
                ? $this->motivoMancanza('ricambio', $rilevazioni, $p->generico ? Motivo::Generico : $esito['motivo'])
                : $this->motivoDifferenza($esito, $p->prezzo_netto, function () use ($esito, $p) {
                    $usate = $esito['usate'];

                    return match (true) {
                        collect($usate)->contains(fn (Rilevazione $r) => $r->promozione) => Motivo::Promozione,
                        collect($usate)->contains(fn (Rilevazione $r) => $r->canale === 'professionale') => Motivo::Professionale,
                        $p->metodo !== 'rilevato' => Motivo::RilevatoControStima,
                        default => Motivo::FontePiuRecente,
                    };
                });

            $righe[] = [
                'Produttore' => $p->produttore,
                'Codice' => $p->codice,
                'Componente' => $usiRicambio->pluck('componente')->unique()->implode(', '),
                'Qualità' => $usiRicambio->pluck('qualita')->unique()->implode(', '),
                'Usato da' => $usiRicambio->pluck('modello')->unique()->sort()->implode(', '),
                'Valore oggi' => (float) $p->prezzo_netto,
                'Come è calcolato oggi' => $this->metodoLeggibile($p->metodo),
                ...$this->colonneConfronto($esito, $p->prezzo_netto, $esito['valore'] === null ? null : $this->passaRicambio($esito, $p->prezzo_netto)),
                'Motivo' => $motivo,
                'Dettaglio' => $dettaglio,
            ];
        }

        return ['righe' => $righe, 'sostituzioni' => $sostituzioni];
    }

    /**
     * @param  list<Rilevazione>  $rilevazioni
     * @return array{valore: ?string, usate: list<Rilevazione>, gruppi: int, scartati: int, motivo: ?Motivo}
     */
    private function valoreRicambio(array $rilevazioni, string $oggi): array
    {
        $vuoto = ['valore' => null, 'usate' => [], 'gruppi' => 0, 'scartati' => 0, 'motivo' => null];
        if ($rilevazioni === []) {
            return $vuoto;
        }
        $perGruppo = collect($rilevazioni)->groupBy(fn (Rilevazione $r) => mb_strtolower($r->gruppo));
        if ($perGruppo->count() < 2) {
            return [...$vuoto, 'gruppi' => 1, 'motivo' => Motivo::UnSoloGruppo];
        }
        $valoriGruppo = $perGruppo->map(fn ($g) => self::mediana($g->map(fn (Rilevazione $r) => $r->netto())->all()));
        $mediana = self::mediana($valoriGruppo->values()->all());
        $soglia = Decimale::per($mediana, '0.5');
        $tenuti = $valoriGruppo->filter(fn (string $v) => Decimale::confronta(self::assoluto(Decimale::meno($v, $mediana)), $soglia) <= 0);
        $scartati = $perGruppo->except($tenuti->keys()->all())->flatten(1)->count();
        if ($tenuti->count() < 2) {
            return [...$vuoto, 'gruppi' => $tenuti->count(), 'scartati' => $scartati, 'motivo' => Motivo::Discordanti];
        }
        $usate = $perGruppo->only($tenuti->keys()->all())->flatten(1)->values()->all();

        return [
            'valore' => Decimale::arrotonda(self::mediana($tenuti->values()->all()), 4),
            'usate' => $usate,
            'gruppi' => $tenuti->count(),
            'scartati' => $scartati,
            'motivo' => null,
        ];
    }

    /** @param array{valore: ?string, gruppi: int} $esito */
    private function passaRicambio(array $esito, string $oggi): bool
    {
        $percentuale = $this->percentuale($esito['valore'], $oggi);

        return $esito['gruppi'] >= 2 && $percentuale !== null && abs($percentuale) <= 20.0;
    }

    /** @return array{righe: list<array<string, mixed>>, sostituzioni: array<string, string>} */
    private function ore(): array
    {
        $ore = DB::table('labor_hours as h')
            ->join('variants as v', 'v.id', '=', 'h.variante_id')
            ->join('car_models as m', 'm.id', '=', 'v.modello_id')
            ->join('interventions as i', 'i.id', '=', 'h.intervento_id')
            ->leftJoin('sources as s', 's.id', '=', 'h.fonte_id')
            ->orderBy('m.nome')->orderBy('v.id')->orderBy('i.nome')
            ->get(['h.variante_id', 'h.intervento_id', 'h.ore', 'h.origine', 'v.etichetta', 'v.codice_motore', 'm.nome as modello', 'i.nome as intervento', 's.riferimento as fonte']);

        $righe = [];
        $sostituzioni = [];
        foreach ($ore as $h) {
            $rilevazioni = $this->recenti('ore', "{$h->variante_id}|{$h->intervento}");
            $perMotore = array_values(array_filter($rilevazioni['valide'], fn (Rilevazione $r) => $r->precisione !== 'modello'));
            $esito = $this->mediana1($perMotore);
            if ($esito['valore'] !== null) {
                $sostituzioni["{$h->variante_id}|{$h->intervento_id}"] = $esito['valore'];
            }
            $soloModello = $perMotore === [] && $rilevazioni['valide'] !== [];
            // il valore per modello non si usa, ma si mostra: è un controllo utile per il PM
            $controllo = $soloModello ? 'letto per il modello, non per il motore: '.collect($rilevazioni['valide'])
                ->map(fn (Rilevazione $r) => number_format((float) $r->valore, 2, ',', '').' h ('.$r->fonte.')')->implode('; ')
                .'; oggi '.number_format((float) $h->ore, 2, ',', '').' h' : null;
            [$motivo, $dettaglio] = $esito['valore'] === null
                ? $this->motivoMancanza('ore', $rilevazioni, $soloModello ? Motivo::Imprecisa : null, $controllo)
                : $this->motivoDifferenza($esito, $h->ore, fn () => $h->origine === 'assunzione' ? Motivo::MotoreControIpotesi : Motivo::AltroTempario);

            $righe[] = [
                'Modello' => $h->modello,
                'Versione' => $h->etichetta,
                'Codice motore' => $h->codice_motore,
                'Intervento' => $h->intervento,
                'Valore oggi' => (float) $h->ore,
                'Come è calcolato oggi' => $h->origine === 'assunzione' ? 'ipotesi' : $h->origine.($h->fonte ? " ({$h->fonte})" : ''),
                ...$this->colonneConfronto($esito, $h->ore, $esito['valore'] === null ? null : true),
                'Motivo' => $motivo,
                'Dettaglio' => $dettaglio,
            ];
        }

        return ['righe' => $righe, 'sostituzioni' => $sostituzioni];
    }

    /** @return array{righe: list<array<string, mixed>>, sostituzioni: array<string, string>} */
    private function tariffe(): array
    {
        $tariffe = DB::table('labor_rates as l')
            ->join('regions as r', 'r.id', '=', 'l.regione_id')
            ->whereNull('l.valido_al')
            ->orderByRaw("FIELD(r.area, 'nord', 'centro', 'sud')")->orderBy('r.nome')
            ->orderByRaw("FIELD(l.tipo_officina, 'concessionaria', 'generica', 'catena')")
            ->get(['l.regione_id', 'l.tipo_officina', 'l.tariffa_oraria_netta', 'l.origine', 'r.nome as regione', 'r.area']);

        $righe = [];
        $sostituzioni = [];
        foreach ($tariffe as $t) {
            $diArea = $this->recenti('tariffa', "{$t->area}|{$t->tipo_officina}");
            $nazionali = $this->recenti('tariffa', "nazionale|{$t->tipo_officina}");
            // un dato della zona vale più di uno nazionale: le fonti nazionali si usano solo se manca quello di zona
            $soloNazionali = $diArea['valide'] === [] && $nazionali['valide'] !== [];
            $rilevazioni = [
                'valide' => $soloNazionali ? $nazionali['valide'] : $diArea['valide'],
                'vecchie' => [...$diArea['vecchie'], ...$nazionali['vecchie']],
            ];
            $esito = $this->mediana1($rilevazioni['valide']);
            if ($esito['valore'] !== null) {
                $sostituzioni["{$t->regione_id}|{$t->tipo_officina}"] = $esito['valore'];
            }
            [$motivo, $dettaglio] = $esito['valore'] === null
                ? $this->motivoMancanza('tariffa', $rilevazioni)
                : $this->motivoDifferenza($esito, $t->tariffa_oraria_netta, fn () => match (true) {
                    $soloNazionali => Motivo::NazionaleControZona,
                    $t->origine === 'assunzione' => Motivo::CampioneControIpotesi,
                    default => Motivo::FontePiuRecente,
                });

            $righe[] = [
                'Regione' => $t->regione,
                'Area' => $t->area,
                'Tipo officina' => $t->tipo_officina,
                'Valore oggi' => (float) $t->tariffa_oraria_netta,
                'Come è calcolato oggi' => $t->origine === 'assunzione' ? 'ipotesi per zona' : $t->origine,
                ...$this->colonneConfronto($esito, $t->tariffa_oraria_netta, $esito['valore'] === null ? null : $this->passaMercato($esito, 3)),
                'Motivo' => $motivo,
                'Dettaglio' => $dettaglio,
            ];
        }

        return ['righe' => $righe, 'sostituzioni' => $sostituzioni];
    }

    /** @return array{righe: list<array<string, mixed>>, sostituzioni: array<string, string>} */
    private function ricarichi(): array
    {
        $ricarichi = DB::table('markups')->whereNull('valido_al')
            ->orderByRaw("FIELD(tipo_officina, 'concessionaria', 'generica', 'catena')")->orderBy('tipo_fonte')
            ->get(['tipo_officina', 'tipo_fonte', 'fattore', 'origine']);

        $righe = [];
        $sostituzioni = [];
        foreach ($ricarichi as $m) {
            $rilevazioni = $this->recenti('ricarico', "{$m->tipo_officina}|{$m->tipo_fonte}");
            $esito = $this->mediana1($rilevazioni['valide']);
            if ($esito['valore'] !== null) {
                $sostituzioni["{$m->tipo_officina}|{$m->tipo_fonte}"] = $esito['valore'];
            }
            [$motivo, $dettaglio] = $esito['valore'] === null
                ? $this->motivoMancanza('ricarico', $rilevazioni, Motivo::NessunaFontePubblica)
                : $this->motivoDifferenza($esito, $m->fattore, fn () => Motivo::CampioneControIpotesi);

            $righe[] = [
                'Tipo officina' => $m->tipo_officina,
                'Tipo di prezzo' => $m->tipo_fonte === 'ufficiale' ? 'listino ufficiale' : 'prezzo medio di mercato',
                'Valore oggi' => (float) $m->fattore,
                'Come è calcolato oggi' => $m->origine === 'assunzione' ? 'ipotesi' : $m->origine,
                ...$this->colonneConfronto($esito, $m->fattore, $esito['valore'] === null ? null : $this->passaMercato($esito, 2)),
                'Motivo' => $motivo,
                'Dettaglio' => $dettaglio,
            ];
        }

        return ['righe' => $righe, 'sostituzioni' => $sostituzioni];
    }

    /** @return list<array<string, mixed>> */
    private function effetto(Sostituzioni $sostituzioni): array
    {
        $varianti = DB::table('variants as v')->join('car_models as m', 'm.id', '=', 'v.modello_id')
            ->orderBy('m.nome')->orderBy('v.id')->get(['v.id', 'v.etichetta', 'm.nome as modello']);
        $interventi = DB::table('interventions')->whereIn('nome', self::INTERVENTI_EFFETTO)->pluck('id', 'nome');
        $regioni = DB::table('regions')->whereIn('nome', self::REGIONI_EFFETTO)->pluck('id', 'nome');
        $pubblicati = DB::table('market_benchmarks as b')->join('sources as s', 's.id', '=', 'b.fonte_id')
            ->where('b.tipo_dato', 'prezzo_intervento')
            ->get(['b.variante_id', 'b.intervento_id', 'b.tipo_officina', 'b.valore_min', 'b.valore_max', 'b.iva_inclusa', 's.riferimento']);

        $righe = [];
        foreach ($varianti as $v) {
            foreach (self::INTERVENTI_EFFETTO as $nomeIntervento) {
                $interventoId = $interventi[$nomeIntervento] ?? null;
                if ($interventoId === null) {
                    continue;
                }
                foreach (CalcoloStima::OFFICINE as $officina) {
                    foreach (self::REGIONI_EFFETTO as $nomeRegione) {
                        if (! isset($regioni[$nomeRegione])) {
                            continue;
                        }
                        $prima = $this->calcolo->calcola($v->id, $interventoId, 'equivalente', $regioni[$nomeRegione], $officina);
                        if ($prima->ricambiRichiesti === null) {
                            continue 3;     // intervento che non esiste su questa auto
                        }
                        $dopo = $this->calcolo->calcola($v->id, $interventoId, 'equivalente', $regioni[$nomeRegione], $officina, null, $sostituzioni);
                        $differenza = $prima->stimaIvaInclusa !== null && $dopo->stimaIvaInclusa !== null
                            ? Decimale::meno($dopo->stimaIvaInclusa, $prima->stimaIvaInclusa) : null;

                        $righe[] = [
                            'Modello' => $v->modello,
                            'Versione' => $v->etichetta,
                            'Intervento' => $nomeIntervento,
                            'Tipo officina' => $officina,
                            'Regione' => $nomeRegione,
                            'Stima oggi' => $prima->stimaIvaInclusa === null ? null : (float) $prima->stimaIvaInclusa,
                            'Stima nuova' => $dopo->stimaIvaInclusa === null ? null : (float) $dopo->stimaIvaInclusa,
                            'Differenza' => $differenza === null ? null : (float) $differenza,
                            'Differenza %' => $differenza === null ? null : round($this->percentuale($dopo->stimaIvaInclusa, $prima->stimaIvaInclusa), 1),
                            'Stima completa' => $prima->completo ? 'sì' : 'no: mancano '.implode(', ', $prima->mancanti),
                            'Prezzi pubblicati (IVA inclusa)' => $this->pubblicati($pubblicati, $v->id, $interventoId, $nomeIntervento, $officina),
                        ];
                    }
                }
            }
        }

        return $righe;
    }

    /** @param Collection<int, object> $benchmark */
    private function pubblicati($benchmark, int $varianteId, int $interventoId, string $nomeIntervento, string $officina): ?string
    {
        $testi = [];
        foreach ($benchmark as $b) {
            if ((int) $b->variante_id === $varianteId && (int) $b->intervento_id === $interventoId
                && ($b->tipo_officina === null || $b->tipo_officina === $officina)) {
                $iva = $b->iva_inclusa ? '1' : '1.22';
                $testi[] = sprintf('%s–%s € (%s)', $this->euro(Decimale::per($b->valore_min, $iva)), $this->euro(Decimale::per($b->valore_max, $iva)), $b->riferimento);
            }
        }
        foreach (array_merge($this->perChiave["prezzo_finito#{$varianteId}|{$nomeIntervento}|{$officina}"] ?? [],
            $this->perChiave["prezzo_finito#{$varianteId}|{$nomeIntervento}|"] ?? []) as $r) {
            $lordo = $r->ivaInclusa ? $r->valore : Decimale::per($r->valore, '1.22');
            $testi[] = sprintf('%s € (%s)', $this->euro($lordo), $r->fonte);
        }

        return $testi === [] ? null : implode('; ', $testi);
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $fogli
     * @param  list<array<string, mixed>>  $effetto
     * @return list<array<string, mixed>>
     */
    private function riepilogo(array $fogli, array $effetto): array
    {
        $righe = [];
        foreach ($fogli as $nome => $voci) {
            $conNuovo = array_filter($voci, fn ($r) => $r['Valore nuovo'] !== null);
            $percentuali = array_filter(array_column($conNuovo, 'Differenza %'), fn ($x) => $x !== null);
            $motivi = fn (array $insieme) => collect($insieme)->countBy(fn ($r) => explode(':', $r['Motivo'])[0])
                ->sortDesc()->take(3)->map(fn ($n, $m) => "{$m} ({$n})")->implode('; ');
            $righe[] = [
                'Voci' => $nome,
                'Totale' => count($voci),
                'Con valore nuovo' => count($conNuovo),
                'Senza valore nuovo' => count($voci) - count($conNuovo),
                'Passerebbero le regole' => count(array_filter($voci, fn ($r) => $r['Passerebbe le regole'] === 'sì')),
                'Differenza media %' => $percentuali === [] ? null : round(array_sum($percentuali) / count($percentuali), 1),
                'Motivi delle differenze' => $motivi($conNuovo) ?: null,
                'Motivi dei valori mancanti' => $motivi(array_filter($voci, fn ($r) => $r['Valore nuovo'] === null)) ?: null,
            ];
        }
        $percentuali = array_filter(array_column($effetto, 'Differenza %'), fn ($x) => $x !== null);
        $cambiate = array_filter($percentuali, fn ($x) => abs($x) >= 0.05);
        $righe[] = [
            'Voci' => 'Effetto sulle stime',
            'Totale' => count($effetto),
            'Con valore nuovo' => count($cambiate),
            'Senza valore nuovo' => count($effetto) - count($cambiate),
            'Passerebbero le regole' => null,
            'Differenza media %' => $percentuali === [] ? null : round(array_sum($percentuali) / count($percentuali), 1),
            'Motivi delle differenze' => 'stime che cambiano con i valori nuovi (qualità equivalente)',
            'Motivi dei valori mancanti' => null,
        ];

        return $righe;
    }

    /** @return list<array<string, mixed>> */
    private function foglioFonti(): array
    {
        $lette = collect($this->rilevazioni)->countBy(fn (Rilevazione $r) => $r->fonte);
        // i prezzi finiti servono come controllo nel foglio Effetto: letti = usati
        foreach ($this->rilevazioni as $r) {
            if ($r->tipo === 'prezzo_finito') {
                $this->usate[$r->fonte][spl_object_id($r)] = true;
            }
        }
        $righe = [];
        $viste = [];
        foreach ($this->fonti as $f) {
            $viste[$f->nome] = true;
            $righe[] = [
                'Fonte' => $f->nome,
                'Gruppo proprietario' => $f->gruppo,
                'Copre' => implode(', ', $f->tipi),
                'URL' => $f->url,
                'Costo' => $f->costo,
                'Esito' => $f->esito(),
                'Account da aprire' => $f->account,
                'Rilevazioni lette' => $lette[$f->nome] ?? 0,
                'Rilevazioni usate' => count($this->usate[$f->nome] ?? []),
                'Note' => $f->note,
            ];
        }
        foreach (collect($this->rilevazioni)->unique(fn (Rilevazione $r) => $r->fonte) as $r) {
            if (! isset($viste[$r->fonte])) {
                $righe[] = [
                    'Fonte' => $r->fonte, 'Gruppo proprietario' => $r->gruppo, 'Copre' => collect($this->rilevazioni)->where('fonte', $r->fonte)->pluck('tipo')->unique()->implode(', '), 'URL' => $r->url,
                    'Costo' => null, 'Esito' => 'letta', 'Account da aprire' => null,
                    'Rilevazioni lette' => $lette[$r->fonte], 'Rilevazioni usate' => count($this->usate[$r->fonte] ?? []), 'Note' => null,
                ];
            }
        }

        return $righe;
    }

    /** @return list<array<string, mixed>> */
    private function legenda(): array
    {
        $righe = array_map(fn (Motivo $m) => [
            'Voce' => $m->value,
            'Tipo' => $m->eDifferenza() ? 'motivo della differenza' : 'motivo della mancanza',
            'Spiegazione' => $m->spiegazione(),
        ], Motivo::cases());
        $regole = [
            'Valore nuovo dei ricambi' => 'Prezzi dello stesso codice, senza IVA. Mediana per gruppo proprietario, si tolgono i gruppi oltre il 50% dalla mediana, servono almeno 2 gruppi diversi.',
            'Valore nuovo delle ore' => 'Mediana dei tempari per questo motore. Le fonti solo per modello non bastano.',
            'Valore nuovo delle tariffe' => 'Mediana delle fonti dell\'area e di quelle nazionali per quel tipo di officina.',
            'Valore nuovo dei ricarichi' => 'Mediana delle fonti per tipo di officina e tipo di prezzo.',
            'Rilevazioni vecchie' => 'Non si usano le rilevazioni di più di 3 anni prima della data del confronto.',
            'Passerebbe le regole (ricambi)' => 'Almeno 2 gruppi e cambio entro il 20%: la raccolta mensile (#6) lo aggiornerebbe da sola; altrimenti diventerebbe un prezzo da approvare.',
            'Passerebbe le regole (ore)' => 'Basta un tempario per motore (decisione D7).',
            'Passerebbe le regole (tariffe)' => 'Almeno 3 gruppi diversi e fonti entro il 25% l\'una dall\'altra (decisione D7).',
            'Passerebbe le regole (ricarichi)' => 'Almeno 2 gruppi diversi.',
            'Effetto sulle stime' => 'Stima con qualità equivalente, prima e dopo aver messo tutti i valori nuovi trovati (anche quelli che non passerebbero le regole). Nessun valore è scritto nel database.',
            'Valori' => 'Prezzi e tariffe in euro senza IVA; ore in ore; ricarichi come frazione (0,25 = +25%). Le stime finali sono con IVA.',
        ];
        foreach ($regole as $voce => $testo) {
            $righe[] = ['Voce' => $voce, 'Tipo' => 'regola', 'Spiegazione' => $testo];
        }

        return $righe;
    }

    // ---- aiuti comuni ----

    /** @return array{valide: list<Rilevazione>, vecchie: list<Rilevazione>} */
    private function recenti(string $tipo, string $chiave): array
    {
        $tutte = $this->perChiave["{$tipo}#{$chiave}"] ?? [];

        return [
            'valide' => array_values(array_filter($tutte, fn (Rilevazione $r) => $r->data->gte($this->limiteVecchie))),
            'vecchie' => array_values(array_filter($tutte, fn (Rilevazione $r) => $r->data->lt($this->limiteVecchie))),
        ];
    }

    /**
     * Mediana semplice di tutte le rilevazioni (ore, tariffe, ricarichi).
     *
     * @param  list<Rilevazione>  $rilevazioni
     * @return array{valore: ?string, usate: list<Rilevazione>, gruppi: int, scartati: int, motivo: ?Motivo}
     */
    private function mediana1(array $rilevazioni): array
    {
        if ($rilevazioni === []) {
            return ['valore' => null, 'usate' => [], 'gruppi' => 0, 'scartati' => 0, 'motivo' => null];
        }

        return [
            'valore' => Decimale::arrotonda(self::mediana(array_map(fn (Rilevazione $r) => $r->netto(), $rilevazioni)), 4),
            'usate' => $rilevazioni,
            'gruppi' => collect($rilevazioni)->unique(fn (Rilevazione $r) => mb_strtolower($r->gruppo))->count(),
            'scartati' => 0,
            'motivo' => null,
        ];
    }

    /** @param array{usate: list<Rilevazione>, gruppi: int} $esito */
    private function passaMercato(array $esito, int $gruppiMinimi): bool
    {
        if ($esito['gruppi'] < $gruppiMinimi) {
            return false;
        }
        $valori = array_map(fn (Rilevazione $r) => (float) $r->netto(), $esito['usate']);
        $mediana = (float) self::mediana(array_map(fn (Rilevazione $r) => $r->netto(), $esito['usate']));

        return $mediana > 0 && (max($valori) - min($valori)) / $mediana <= 0.25;
    }

    /**
     * @param  array{valore: ?string, usate: list<Rilevazione>, gruppi: int, scartati: int}  $esito
     * @return array<string, mixed>
     */
    private function colonneConfronto(array $esito, string $oggi, ?bool $passa): array
    {
        foreach ($esito['usate'] as $r) {
            $this->usate[$r->fonte][spl_object_id($r)] = true;
        }
        $nuovo = $esito['valore'];

        return [
            'Valore nuovo' => $nuovo === null ? null : (float) $nuovo,
            'Differenza' => $nuovo === null ? null : (float) Decimale::meno($nuovo, $oggi),
            'Differenza %' => $nuovo === null || $this->percentuale($nuovo, $oggi) === null ? null : round($this->percentuale($nuovo, $oggi), 1),
            'Gruppi' => $esito['gruppi'],
            'Scartati' => $esito['scartati'],
            'Fonti' => collect($esito['usate'])->map(fn (Rilevazione $r) => "{$r->fonte} ({$r->gruppo})")->unique()->implode('; ') ?: null,
            'Passerebbe le regole' => $passa === null ? null : ($passa ? 'sì' : 'no'),
        ];
    }

    /**
     * @param  array{valore: string}  $esito
     * @param  callable(): Motivo  $scegli
     * @return array{0: string, 1: ?string}
     */
    private function motivoDifferenza(array $esito, string $oggi, callable $scegli): array
    {
        $percentuale = $this->percentuale($esito['valore'], $oggi);
        $inLinea = $percentuale === null
            ? Decimale::confronta($esito['valore'], $oggi) === 0     // oggi 0: in linea solo se resta 0
            : abs($percentuale) < self::SOGLIA_IN_LINEA;
        $motivo = $inLinea ? Motivo::InLinea : $scegli();

        return [$motivo->value, $motivo->spiegazione()];
    }

    /**
     * @param  array{valide: list<Rilevazione>, vecchie: list<Rilevazione>}  $rilevazioni
     * @return array{0: string, 1: ?string}
     */
    private function motivoMancanza(string $tipo, array $rilevazioni, ?Motivo $giaNoto = null, ?string $nota = null): array
    {
        if ($giaNoto !== null && $giaNoto !== Motivo::NessunaFontePubblica) {
            return [$giaNoto->value, $nota ?? $giaNoto->spiegazione()];
        }
        if ($rilevazioni['valide'] === [] && $rilevazioni['vecchie'] !== []) {
            return [Motivo::Vecchio->value, Motivo::Vecchio->spiegazione()];
        }
        if ($giaNoto === Motivo::NessunaFontePubblica) {
            return [$giaNoto->value, $giaNoto->spiegazione()];
        }
        $conAccount = array_filter($this->fonti, fn (Fonte $f) => $f->stato === 'account' && $f->copre($tipo));
        if ($conAccount !== []) {
            $nomi = implode(', ', array_unique(array_map(fn (Fonte $f) => $f->account ?? $f->nome, $conAccount)));
            $resto = $tipo === 'ricambio' ? Motivo::CodiceNonTrovato : Motivo::NessunaFonteLeggibile;

            return [Motivo::Account->value.': '.$nomi, $nota ?? $resto->value.'; da provare con account: '.$nomi];
        }
        $bloccate = array_filter($this->fonti, fn (Fonte $f) => $f->stato === 'bloccata' && $f->copre($tipo));
        if ($bloccate !== []) {
            return [Motivo::Bloccata->value, $nota ?? implode(', ', array_map(fn (Fonte $f) => $f->nome, $bloccate))];
        }
        $motivo = $tipo === 'ricambio' ? Motivo::CodiceNonTrovato : Motivo::NessunaFonteLeggibile;

        return [$motivo->value, $nota ?? $motivo->spiegazione()];
    }

    /** Differenza percentuale; null se il valore di oggi è 0 (per esempio il ricarico sul listino ufficiale). */
    private function percentuale(string $nuovo, string $oggi): ?float
    {
        return (float) $oggi == 0.0 ? null : ((float) $nuovo - (float) $oggi) / (float) $oggi * 100;
    }

    private function metodoLeggibile(string $metodo): string
    {
        return match ($metodo) {
            'rilevato' => 'verificato (2+ negozi)',
            'indicativo' => 'indicativo (1 negozio)',
            'rapporto_qualita' => 'stimato (rapporto tra qualità)',
            'mediana_marca' => 'stimato (pezzi simili della stessa marca)',
            'mediana_categoria' => 'stimato (pezzi simili della categoria)',
            default => $metodo,
        };
    }

    private function euro(string $x): string
    {
        return number_format((float) $x, 2, ',', '.');
    }

    /** @param list<string> $valori */
    public static function mediana(array $valori): string
    {
        usort($valori, fn (string $a, string $b) => Decimale::confronta($a, $b));
        $n = count($valori);
        $meta = intdiv($n, 2);

        return $n % 2 === 1 ? $valori[$meta] : Decimale::diviso(Decimale::somma($valori[$meta - 1], $valori[$meta]), '2', 6);
    }

    private static function assoluto(string $x): string
    {
        return Decimale::confronta($x, '0') < 0 ? Decimale::meno('0', $x) : $x;
    }
}
