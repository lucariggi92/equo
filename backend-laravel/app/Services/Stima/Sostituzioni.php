<?php

namespace App\Services\Stima;

/**
 * Valori da usare al posto di quelli del database, solo in memoria (issue #7): servono a vedere
 * come cambierebbe una stima con valori nuovi senza scriverli. Senza sostituzioni il calcolo è identico.
 * Tutti i valori sono stringhe decimali nette di IVA.
 */
final class Sostituzioni
{
    /**
     * @param  array<int, string>  $prezziRicambi  ricambio_id => prezzo netto
     * @param  array<string, string>  $ore  "variante_id|intervento_id" => ore
     * @param  array<string, string>  $tariffe  "regione_id|tipo_officina" => tariffa oraria netta
     * @param  array<string, string>  $ricarichi  "tipo_officina|tipo_fonte" => fattore (0.25 = +25%)
     */
    public function __construct(
        public readonly array $prezziRicambi = [],
        public readonly array $ore = [],
        public readonly array $tariffe = [],
        public readonly array $ricarichi = [],
    ) {}

    public function prezzoRicambio(int $ricambioId): ?string
    {
        return $this->prezziRicambi[$ricambioId] ?? null;
    }

    public function ore(int $varianteId, int $interventoId): ?string
    {
        return $this->ore["{$varianteId}|{$interventoId}"] ?? null;
    }

    public function tariffa(int $regioneId, string $officina): ?string
    {
        return $this->tariffe["{$regioneId}|{$officina}"] ?? null;
    }

    public function ricarico(string $officina, string $tipoFonte): ?string
    {
        return $this->ricarichi["{$officina}|{$tipoFonte}"] ?? null;
    }
}
