<?php

namespace App\Console\Commands;

use App\Services\ConfrontoPrezzi\ConfrontoPrezzi as Confronto;
use App\Services\ConfrontoPrezzi\Fonte;
use App\Services\ConfrontoPrezzi\ReportExcel;
use App\Services\ConfrontoPrezzi\Rilevazione;
use App\Services\Stima\CalcoloStima;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Issue #7: confronta tutte le voci di prezzo con le rilevazioni di prova del nuovo metodo e scrive
 * un Excel con differenze e motivi. Solo letture: nessun valore del database viene cambiato.
 */
#[Signature('equo:confronta-prezzi
    {rilevazioni : file CSV delle rilevazioni di prova (tipo;chiave;fonte;gruppo;url;data;valore;iva_inclusa;canale;promozione;precisione;note)}
    {--fonti= : file CSV delle fonti usate o tentate (fonte;gruppo;tipi;url;costo;stato;account;note)}
    {--uscita= : file Excel da scrivere (predefinito: storage/app/confronto-prezzi-AAAA-MM-GG.xlsx, fuori da git)}
    {--data= : data del confronto, per scartare le rilevazioni di più di 3 anni prima (predefinito: oggi)}')]
#[Description('Confronta ogni voce di prezzo con le rilevazioni del nuovo metodo e scrive un Excel (solo letture)')]
class ConfrontaPrezzi extends Command
{
    public function handle(CalcoloStima $calcolo, ReportExcel $excel): int
    {
        $data = CarbonImmutable::parse($this->option('data') ?? 'today');
        $uscita = $this->option('uscita') ?? storage_path("app/confronto-prezzi-{$data->toDateString()}.xlsx");

        try {
            $rilevazioni = array_map(
                fn (array $campi) => Rilevazione::daCsv($campi[0], $campi[1]),
                $this->leggiCsv($this->argument('rilevazioni')),
            );
            $fonti = $this->option('fonti') === null ? [] : array_map(
                fn (array $campi) => Fonte::daCsv($campi[0]),
                $this->leggiCsv($this->option('fonti')),
            );
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $fogli = (new Confronto($rilevazioni, $fonti, $data, $calcolo))->esegui();
        $excel->scrivi($fogli, $uscita);

        foreach ($fogli['Riepilogo'] as $r) {
            $this->line(sprintf('%-22s %4d voci, %4d con valore nuovo', $r['Voci'], $r['Totale'], $r['Con valore nuovo']));
        }
        $this->info("Excel scritto: {$uscita}");

        return self::SUCCESS;
    }

    /** @return list<array{0: array<string, string>, 1: int}> campi per intestazione e numero di riga */
    private function leggiCsv(string $percorso): array
    {
        if (! is_file($percorso)) {
            throw new InvalidArgumentException("File non trovato: {$percorso}");
        }
        $file = fopen($percorso, 'r');
        $intestazione = null;
        $righe = [];
        $n = 0;
        while (($valori = fgetcsv($file, separator: ';', escape: '')) !== false) {
            $n++;
            if ($valori === [null] || trim(implode('', $valori)) === '') {
                continue;
            }
            if ($intestazione === null) {
                $intestazione = array_map(fn ($c) => trim(preg_replace('/^\xEF\xBB\xBF/', '', $c)), $valori);

                continue;
            }
            if (count($valori) > count($intestazione)) {
                throw new InvalidArgumentException("{$percorso}, riga {$n}: più colonne dell'intestazione (un punto e virgola nel testo?)");
            }
            $righe[] = [array_combine($intestazione, array_pad($valori, count($intestazione), '')), $n];
        }
        fclose($file);

        return $righe;
    }
}
