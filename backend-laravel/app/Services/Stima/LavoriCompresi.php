<?php

namespace App\Services\Stima;

use App\Models\Intervention;
use App\Models\InterventionComponent;
use App\Models\Variant;

/**
 * N1: lavori che non si possono mettere nello stesso preventivo, perché un ricambio si conterebbe due volte.
 * Un lavoro è "compreso" in un altro se tutti i suoi ricambi, su quella versione, sono anche nell'altro
 * (es. filtro aria nel tagliando). Si ricava dalla composizione: nessuna coppia è scritta nel codice.
 */
final class LavoriCompresi
{
    /** @var array<int, array<int, list<int>>>|null versione → intervento → componenti */
    private ?array $composizione = null;

    public function __construct(private readonly InterventiPrevisti $previsti) {}

    /** @return list<array{intervento_id: int, compreso_in: list<int>}> solo tra lavori proponibili nel form */
    public function perVersione(Variant $variante): array
    {
        $proponibili = Intervention::where('visibile_nel_form', true)->orderBy('id')->pluck('id')
            ->diff($this->previsti->nonPrevisti($variante));

        $elenco = [];
        foreach ($proponibili as $piccolo) {
            $in = $proponibili->filter(fn (int $grande) => $grande !== $piccolo && $this->compreso($variante->id, $piccolo, $grande))
                ->values()->all();
            if ($in !== []) {
                $elenco[] = ['intervento_id' => $piccolo, 'compreso_in' => $in];
            }
        }

        return $elenco;
    }

    public function compreso(int $varianteId, int $piccolo, int $grande): bool
    {
        $pezzi = $this->componenti($varianteId, $piccolo);

        return $pezzi !== [] && array_diff($pezzi, $this->componenti($varianteId, $grande)) === [];
    }

    /** Almeno un ricambio in comune: anche una sovrapposizione parziale farebbe contare un pezzo due volte. */
    public function ricambiInComune(int $varianteId, int $a, int $b): bool
    {
        return array_intersect($this->componenti($varianteId, $a), $this->componenti($varianteId, $b)) !== [];
    }

    /** @return list<int> */
    private function componenti(int $varianteId, int $interventoId): array
    {
        if ($this->composizione === null) {
            $this->composizione = [];
            foreach (InterventionComponent::get(['variante_id', 'intervento_id', 'componente_id']) as $c) {
                $this->composizione[$c->variante_id][$c->intervento_id][] = $c->componente_id;
            }
        }

        return $this->composizione[$varianteId][$interventoId] ?? [];
    }
}
