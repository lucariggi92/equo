<?php

namespace App\Services\Stima;

/**
 * N1: la stima di un preventivo con più lavori: il totale (con il verdetto) e la stima di ogni lavoro.
 * Le stime dei lavori non comprendono il minimo dell'officina, che si applica una volta sola sul totale.
 */
final readonly class StimaLavori
{
    /** @param  array<int, Stima>  $lavori  id dell'intervento → stima, senza verdetto */
    public function __construct(
        public Stima $totale,
        public array $lavori,
    ) {}
}
