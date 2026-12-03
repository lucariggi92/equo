<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\VerificaRequest;
use App\Models\Intervention;
use App\Models\QuoteRequest;
use App\Models\QuoteRequestIntervention;
use App\Models\Setting;
use App\Services\Stima\CalcoloStima;
use App\Services\Stima\Decimale;
use App\Services\Stima\Stima;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/verifica — calcola stima e verdetto e salva la richiesta in forma anonima (quote_requests).
 * Con 2 o 3 lavori (intervento_ids) la risposta aggiunge la stima di ognuno; il verdetto è uno solo, sul totale.
 * Se l'intervento non è in elenco (altro_intervento), salva solo la richiesta: serve a capire cosa aggiungere.
 */
class VerificaController extends Controller
{
    public function __invoke(VerificaRequest $request, CalcoloStima $calcolo): JsonResponse
    {
        $dati = $request->validated();
        $lavori = $request->lavori();
        $importo = Decimale::arrotonda((string) $dati['importo_preventivo'], 2);
        $ivaInclusa = (bool) $dati['iva_inclusa'];
        $richiesta = [
            'variante_id' => $dati['variante_id'],
            'anno_immatricolazione' => $dati['anno_immatricolazione'] ?? null,
            'intervento_id' => count($lavori) === 1 ? $lavori[0] : null,
            'numero_interventi' => max(1, count($lavori)),
            'altro_intervento' => $lavori === [] ? $dati['altro_intervento'] : null,
            'qualita' => $dati['qualita'],
            'regione_id' => $dati['regione_id'],
            'tipo_officina' => $dati['tipo_officina'],
            'importo_preventivo' => $importo,
            'iva_inclusa' => $ivaInclusa,
        ];

        if ($lavori === []) {
            QuoteRequest::create($richiesta + ['esito' => 'non_calcolabile']);

            return response()->json([
                'esito' => 'non_calcolabile',
                'messaggio' => 'Questo intervento non è ancora tra quelli che sappiamo stimare. La richiesta è registrata, '
                    .'in forma anonima, e ci aiuta a decidere cosa aggiungere.',
            ]);
        }

        // il verdetto confronta importi IVA inclusa: un preventivo senza IVA si porta al lordo
        $preventivoLordo = $ivaInclusa ? $importo : Decimale::arrotonda(
            Decimale::per($importo, Decimale::somma('1', Decimale::diviso(Setting::findOrFail('iva_pct')->valore, '100', 2))), 2);

        $auto = (int) $dati['variante_id'];
        $regione = (int) $dati['regione_id'];
        $perLavoro = [];
        if (count($lavori) === 1) {
            $stima = $calcolo->calcola($auto, $lavori[0], $dati['qualita'], $regione, $dati['tipo_officina'], $preventivoLordo);
        } else {
            $insieme = $calcolo->calcolaLavori($auto, $lavori, $dati['qualita'], $regione, $dati['tipo_officina'], $preventivoLordo);
            $stima = $insieme->totale;
            $perLavoro = ['lavori' => $this->elencoLavori($insieme->lavori)];
        }

        // la richiesta e i suoi lavori si salvano insieme, oppure non si salva niente
        DB::transaction(function () use ($richiesta, $stima, $lavori) {
            $salvata = QuoteRequest::create($richiesta + [
                'stima_calcolata' => $stima->stimaIvaInclusa,
                'scostamento_pct' => $stima->scostamentoPct,
                'esito' => $stima->esito,
            ]);
            if (count($lavori) > 1) {
                QuoteRequestIntervention::insert(array_map(
                    fn (int $id) => ['richiesta_id' => $salvata->id, 'intervento_id' => $id], $lavori));
            }
        });

        return response()->json($stima->toArray() + ['preventivo_iva_inclusa' => $preventivoLordo] + $perLavoro);
    }

    /**
     * @param  array<int, Stima>  $stime
     * @return list<array<string, mixed>>
     */
    private function elencoLavori(array $stime): array
    {
        $nomi = Intervention::whereIn('id', array_keys($stime))->pluck('nome', 'id');

        return array_map(fn (int $id, Stima $s) => ['intervento_id' => $id, 'nome' => $nomi[$id]]
            + array_intersect_key($s->toArray(), ['dettaglio' => 1, 'riepilogo' => 1]), array_keys($stime), $stime);
    }
}
