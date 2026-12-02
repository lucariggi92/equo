<?php

namespace App\Services\ConfrontoPrezzi;

use App\Services\Stima\Decimale;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Una rilevazione di prova del nuovo metodo (una riga del file CSV, separato da punto e virgola).
 * Colonne: tipo;chiave;fonte;gruppo;url;data;valore;iva_inclusa;canale;promozione;precisione;note
 * più una colonna facoltativa iva_pct (aliquota della fonte, predefinita 22: serve per i prezzi stranieri).
 *
 * Chiavi per tipo:
 *  - ricambio: "PRODUTTORE|CODICE"
 *  - ore: "variante_id|nome intervento"
 *  - tariffa: "area|tipo_officina", area = nazionale, nord, centro o sud
 *  - ricarico: "tipo_officina|tipo_fonte"
 *  - prezzo_finito: "variante_id|nome intervento|tipo_officina" (tipo_officina vuoto = non indicato)
 */
final class Rilevazione
{
    public const TIPI = ['ricambio', 'ore', 'tariffa', 'ricarico', 'prezzo_finito'];

    public function __construct(
        public readonly string $tipo,
        public readonly string $chiave,
        public readonly string $fonte,
        public readonly string $gruppo,
        public readonly ?string $url,
        public readonly CarbonImmutable $data,
        public readonly string $valore,
        public readonly bool $ivaInclusa,
        public readonly string $canale,
        public readonly bool $promozione,
        public readonly ?string $precisione,
        public readonly ?string $note,
        public readonly string $ivaPct = '22',
    ) {}

    /** @param array<string, string> $campi */
    public static function daCsv(array $campi, int $riga): self
    {
        $tipo = trim($campi['tipo'] ?? '');
        if (! in_array($tipo, self::TIPI, true)) {
            throw new InvalidArgumentException("Riga {$riga}: tipo non valido '{$tipo}'");
        }
        $valore = str_replace(',', '.', trim($campi['valore'] ?? ''));
        if (! is_numeric($valore) || (float) $valore <= 0) {
            throw new InvalidArgumentException("Riga {$riga}: valore non valido '{$campi['valore']}'");
        }
        foreach (['chiave', 'fonte', 'gruppo', 'data'] as $obbligatorio) {
            if (trim($campi[$obbligatorio] ?? '') === '') {
                throw new InvalidArgumentException("Riga {$riga}: manca {$obbligatorio}");
            }
        }
        $vuoto = fn (string $c) => trim($campi[$c] ?? '') === '' ? null : trim($campi[$c]);
        $ivaPct = str_replace(',', '.', $vuoto('iva_pct') ?? '22');
        if (! is_numeric($ivaPct) || (float) $ivaPct < 0 || (float) $ivaPct >= 100) {
            throw new InvalidArgumentException("Riga {$riga}: aliquota IVA non valida '{$ivaPct}'");
        }

        return new self(
            tipo: $tipo,
            chiave: trim($campi['chiave']),
            fonte: trim($campi['fonte']),
            gruppo: trim($campi['gruppo']),
            url: $vuoto('url'),
            data: CarbonImmutable::parse(trim($campi['data'])),
            valore: $valore,
            ivaInclusa: strtolower(trim($campi['iva_inclusa'] ?? '')) === 'si',
            canale: $vuoto('canale') ?? 'pubblico',
            promozione: strtolower(trim($campi['promozione'] ?? '')) === 'si',
            precisione: $vuoto('precisione'),
            note: $vuoto('note'),
            ivaPct: $ivaPct,
        );
    }

    /** Valore senza IVA (le ore non hanno IVA). */
    public function netto(): string
    {
        return $this->ivaInclusa
            ? Decimale::diviso($this->valore, Decimale::somma('1', Decimale::diviso($this->ivaPct, '100', 2)), 4)
            : $this->valore;
    }
}
