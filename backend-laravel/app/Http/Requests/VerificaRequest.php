<?php

namespace App\Http\Requests;

use App\Models\Intervention;
use App\Models\Variant;
use App\Services\Stima\CalcoloStima;
use App\Services\Stima\InterventiPrevisti;
use App\Services\Stima\LavoriCompresi;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Controlli di POST /api/verifica (strato 2 della decisione D8): ogni campo deve esistere, essere del tipo giusto
 * e nell'intervallo ammesso. I campi non previsti vengono ignorati (il controller usa solo validated()).
 */
class VerificaRequest extends FormRequest
{
    /** N1: lavori al massimo in un preventivo (lo stesso limite è nel vincolo di quote_requests). */
    public const LAVORI_MASSIMI = 3;

    /** @return list<int> i lavori scelti, da intervento_id oppure da intervento_ids; vuoto con "altro intervento" */
    public function lavori(): array
    {
        $ids = $this->input('intervento_ids') ?? array_filter([$this->input('intervento_id')], fn ($id) => $id !== null);

        return array_map(intval(...), array_values($ids));
    }

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $annoMax = now()->year + 1;

        return [
            'variante_id' => ['required', 'integer', 'min:1', 'exists:variants,id'],
            'intervento_id' => ['required_without_all:altro_intervento,intervento_ids', 'nullable', 'integer', 'min:1', 'prohibits:altro_intervento',
                Rule::exists('interventions', 'id')->where('visibile_nel_form', true)],
            'intervento_ids' => ['bail', 'nullable', 'array', 'list', 'min:1', 'max:'.self::LAVORI_MASSIMI,
                'prohibits:intervento_id,altro_intervento'],
            'intervento_ids.*' => ['bail', 'required', 'integer', 'min:1', 'distinct',
                Rule::exists('interventions', 'id')->where('visibile_nel_form', true)],
            'altro_intervento' => ['required_without_all:intervento_id,intervento_ids', 'nullable', 'string', 'min:3', 'max:120'],
            'qualita' => ['required', Rule::in(CalcoloStima::QUALITA)],
            'regione_id' => ['required', 'integer', 'min:1', 'exists:regions,id'],
            'tipo_officina' => ['required', Rule::in(CalcoloStima::OFFICINE)],
            'importo_preventivo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.config('equo.preventivo_massimo')],
            'iva_inclusa' => ['required', 'boolean'],
            'anno_immatricolazione' => ['nullable', 'integer', 'between:1980,'.$annoMax],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'variante_id.required' => 'Scegli la versione dell\'auto.',
            'variante_id.*' => 'Versione dell\'auto non valida.',
            'intervento_id.required_without_all' => 'Scegli l\'intervento o descrivilo.',
            'intervento_id.prohibits' => 'Scegli un intervento dall\'elenco oppure descrivilo, non entrambi.',
            'intervento_ids.prohibits' => 'Scegli gli interventi dall\'elenco oppure descrivine uno, non entrambi.',
            'intervento_ids.max' => 'Puoi scegliere al massimo '.self::LAVORI_MASSIMI.' interventi.',
            'intervento_ids.*.distinct' => 'Lo stesso intervento è scelto due volte.',
            'intervento_ids' => 'Interventi non validi.',
            'intervento_ids.*' => 'Intervento non valido.',
            'intervento_id.*' => 'Intervento non valido.',
            'altro_intervento.required_without_all' => 'Scegli l\'intervento o descrivilo.',
            'altro_intervento.*' => 'Descrivi l\'intervento in 3-120 caratteri.',
            'qualita.*' => 'Scegli la qualità del ricambio.',
            'regione_id.*' => 'Scegli la regione.',
            'tipo_officina.*' => 'Scegli il tipo di officina.',
            'importo_preventivo.required' => 'Scrivi l\'importo del preventivo.',
            'importo_preventivo.*' => 'L\'importo deve essere un numero maggiore di zero, con al massimo 2 decimali, fino a '
                .config('equo.preventivo_massimo').' euro.',
            'iva_inclusa.*' => 'Indica se l\'importo comprende l\'IVA.',
            'anno_immatricolazione.*' => 'L\'anno di immatricolazione deve essere tra 1980 e il prossimo anno.',
        ];
    }

    /** Controlli che dipendono da più campi insieme. */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $variante = Variant::with('modello')->find($this->input('variante_id'));
            if (config('equo.solo_modelli_completi') && ! $variante->modello->info_completed) {
                $validator->errors()->add('variante_id', 'Questo modello non è ancora disponibile.');

                return;
            }
            $lavori = $this->lavori();
            $campo = $this->input('intervento_ids') !== null ? 'intervento_ids' : 'intervento_id';
            $nomi = Intervention::whereIn('id', $lavori)->pluck('nome', 'id');
            foreach ($lavori as $n => $lavoro) {
                if (! app(InterventiPrevisti::class)->previsto($variante, $lavoro)) {
                    $validator->errors()->add($campo, "{$nomi[$lavoro]}: intervento non previsto per questa versione dell'auto.");
                }
                foreach (array_slice($lavori, $n + 1) as $altro) {
                    $this->controllaCoppia($validator, $variante->id, $lavoro, $altro, $nomi->all());
                }
            }
            $anno = $this->input('anno_immatricolazione');
            if ($anno !== null && ($anno < $variante->anno_produzione_inizio
                    || ($variante->anno_produzione_fine !== null && $anno > $variante->anno_produzione_fine))) {
                $validator->errors()->add('anno_immatricolazione', 'Questa versione non era in produzione in quell\'anno: controlla la versione scelta.');
            }
        }];
    }

    /**
     * N1: due lavori con ricambi in comune non stanno nello stesso preventivo (il pezzo si conterebbe due volte).
     *
     * @param  array<int, string>  $nomi
     */
    private function controllaCoppia(Validator $validator, int $varianteId, int $a, int $b, array $nomi): void
    {
        $compresi = app(LavoriCompresi::class);
        $messaggio = match (true) {
            $compresi->compreso($varianteId, $a, $b) => "{$nomi[$a]}: già compreso in {$nomi[$b]}.",
            $compresi->compreso($varianteId, $b, $a) => "{$nomi[$b]}: già compreso in {$nomi[$a]}.",
            $compresi->ricambiInComune($varianteId, $a, $b) => "{$nomi[$a]} e {$nomi[$b]} hanno ricambi in comune: verificali uno alla volta.",
            default => null,
        };
        if ($messaggio !== null) {
            $validator->errors()->add('intervento_ids', $messaggio);
        }
    }
}
