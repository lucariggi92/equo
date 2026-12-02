<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * Issue #7: il comando equo:confronta-prezzi confronta ogni voce di prezzo con le rilevazioni
 * del nuovo metodo e scrive un Excel. Si prova solo da fuori: si lancia il comando con un file
 * di rilevazioni scritto apposta e si leggono le righe dell'Excel.
 */
class ConfrontaPrezziTest extends TestCase
{
    private string $cartella;

    /** @var array<string, list<array<string, mixed>>> fogli letti dall'ultimo Excel, riga per riga per intestazione */
    private array $fogli = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cartella = sys_get_temp_dir().DIRECTORY_SEPARATOR.'equo-confronto-'.bin2hex(random_bytes(4));
        mkdir($this->cartella);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cartella.DIRECTORY_SEPARATOR.'*') as $file) {
            unlink($file);
        }
        rmdir($this->cartella);
        parent::tearDown();
    }

    private const INTESTAZIONE_RILEVAZIONI = 'tipo;chiave;fonte;gruppo;url;data;valore;iva_inclusa;canale;promozione;precisione;note';

    private const INTESTAZIONE_FONTI = 'fonte;gruppo;tipi;url;costo;stato;account;note';

    /** @param list<string> $rilevazioni  @param list<string> $fonti */
    private function confronta(array $rilevazioni, array $fonti = [], string $intestazione = self::INTESTAZIONE_RILEVAZIONI): void
    {
        $fileRilevazioni = $this->cartella.DIRECTORY_SEPARATOR.'rilevazioni.csv';
        $fileFonti = $this->cartella.DIRECTORY_SEPARATOR.'fonti.csv';
        $excel = $this->cartella.DIRECTORY_SEPARATOR.'confronto.xlsx';
        file_put_contents($fileRilevazioni, implode("\n", [$intestazione, ...$rilevazioni])."\n");
        file_put_contents($fileFonti, implode("\n", [self::INTESTAZIONE_FONTI, ...$fonti])."\n");

        $esito = Artisan::call('equo:confronta-prezzi', [
            'rilevazioni' => $fileRilevazioni,
            '--fonti' => $fileFonti,
            '--uscita' => $excel,
            '--data' => '2026-12-02',
        ]);
        $this->assertSame(0, $esito, Artisan::output());
        $this->fogli = $this->leggi($excel);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function leggi(string $excel): array
    {
        $reader = new Reader;
        $reader->open($excel);
        $fogli = [];
        foreach ($reader->getSheetIterator() as $foglio) {
            $intestazione = null;
            $righe = [];
            foreach ($foglio->getRowIterator() as $riga) {
                $valori = array_map(fn ($v) => $v === '' ? null : $v, $riga->toArray());   // cella vuota = nessun valore
                if ($intestazione === null) {
                    $intestazione = $valori;

                    continue;
                }
                $righe[] = array_combine($intestazione, array_pad($valori, count($intestazione), null));
            }
            $fogli[$foglio->getName()] = $righe;
        }
        $reader->close();

        return $fogli;
    }

    /** @return array<string, mixed> */
    private function riga(string $foglio, string $colonna, string $valore): array
    {
        foreach ($this->fogli[$foglio] as $riga) {
            if ((string) $riga[$colonna] === $valore) {
                return $riga;
            }
        }
        $this->fail("Nel foglio {$foglio} nessuna riga con {$colonna} = {$valore}");
    }

    public function test_il_file_ha_tutti_i_fogli_e_una_riga_per_voce(): void
    {
        $this->confronta([]);

        $this->assertSame(['Riepilogo', 'Ricambi', 'Ore di lavoro', 'Tariffe orarie', 'Ricarichi', 'Effetto sulle stime', 'Fonti', 'Legenda'],
            array_keys($this->fogli));
        $this->assertCount(DB::table('part_prices')->whereNull('valido_al')->count(), $this->fogli['Ricambi']);
        $this->assertCount(DB::table('labor_hours')->count(), $this->fogli['Ore di lavoro']);
        $this->assertCount(DB::table('labor_rates')->whereNull('valido_al')->count(), $this->fogli['Tariffe orarie']);
        $this->assertCount(DB::table('markups')->whereNull('valido_al')->count(), $this->fogli['Ricarichi']);
    }

    public function test_ricambio_con_due_gruppi_concordi_ha_un_valore_nuovo_che_passa_le_regole(): void
    {
        // filtro olio Panda: oggi 8.06 netti (rilevato). Due gruppi diversi, prezzi IVA inclusa.
        $this->confronta([
            'ricambio;MANN-FILTER|W 610/3;Negozio A;Gruppo A;https://a.example;2026-12-01;10,00;si;pubblico;no;;',
            'ricambio;MANN-FILTER|W 610/3;Negozio B;Gruppo B;https://b.example;2026-12-01;10,50;si;pubblico;no;;',
        ]);

        $r = $this->riga('Ricambi', 'Codice', 'W 610/3');
        $this->assertSame('8.06', $this->euro($r['Valore oggi']));
        $this->assertSame('8.40', $this->euro($r['Valore nuovo']));     // mediana di 8.20 e 8.61 netti
        $this->assertSame(2, (int) $r['Gruppi']);
        $this->assertSame('sì', $r['Passerebbe le regole']);
        $this->assertNotEmpty($r['Motivo']);
    }

    public function test_due_siti_dello_stesso_gruppo_non_bastano(): void
    {
        $this->confronta([
            'ricambio;MANN-FILTER|W 610/3;Autodoc;Autodoc SE;https://a.example;2026-12-01;9,00;si;pubblico;no;;',
            'ricambio;MANN-FILTER|W 610/3;Autoparti;Autodoc SE;https://b.example;2026-12-01;9,20;si;pubblico;no;;',
        ]);

        $r = $this->riga('Ricambi', 'Codice', 'W 610/3');
        $this->assertNull($r['Valore nuovo']);
        $this->assertStringContainsString('un solo gruppo', $r['Motivo']);
    }

    public function test_un_prezzo_oltre_il_cinquanta_per_cento_viene_scartato(): void
    {
        $this->confronta([
            'ricambio;MANN-FILTER|W 610/3;Negozio A;Gruppo A;;2026-12-01;10,00;no;pubblico;no;;',
            'ricambio;MANN-FILTER|W 610/3;Negozio B;Gruppo B;;2026-12-01;10,40;no;pubblico;no;;',
            'ricambio;MANN-FILTER|W 610/3;Negozio C;Gruppo C;;2026-12-01;30,00;no;pubblico;no;;',
        ]);

        $r = $this->riga('Ricambi', 'Codice', 'W 610/3');
        $this->assertSame('10.20', $this->euro($r['Valore nuovo']));
        $this->assertSame(2, (int) $r['Gruppi']);
        $this->assertSame(1, (int) $r['Scartati']);
    }

    public function test_tariffa_nazionale_vale_per_tutte_le_aree(): void
    {
        $this->confronta([
            'tariffa;nazionale|generica;Indagine;Gruppo I;;2026-06-01;40,00;no;;;nazionale;',
        ]);

        $tariffe = array_filter($this->fogli['Tariffe orarie'], fn ($r) => $r['Tipo officina'] === 'generica');
        $this->assertCount(20, $tariffe);
        foreach ($tariffe as $r) {
            $this->assertSame('40.00', $this->euro($r['Valore nuovo']));
            $this->assertStringContainsString('nazionale', $r['Motivo']);
        }
    }

    public function test_il_dato_di_zona_vale_piu_di_quello_nazionale(): void
    {
        $this->confronta([
            'tariffa;nord|concessionaria;Indagine;Gruppo I;;2026-06-01;61,00;no;;;area;',
            'tariffa;nazionale|concessionaria;Rivista A;Gruppo A;;2026-06-01;105,00;no;;;nazionale;',
            'tariffa;nazionale|concessionaria;Rivista B;Gruppo B;;2026-06-01;75,00;no;;;nazionale;',
        ]);

        $nord = $this->rigaTariffa('Lombardia', 'concessionaria');
        $this->assertSame('61.00', $this->euro($nord['Valore nuovo']));
        $this->assertSame('in linea', $nord['Motivo']);
        $centro = $this->rigaTariffa('Lazio', 'concessionaria');     // al centro non c'è un dato di zona
        $this->assertSame('90.00', $this->euro($centro['Valore nuovo']));
        $this->assertStringContainsString('nazionale', $centro['Motivo']);
    }

    public function test_prezzo_straniero_con_la_sua_iva(): void
    {
        // 12,19 con IVA tedesca 19% = 10,24 netti; 12,49 con IVA italiana = 10,24 netti
        $this->confronta([
            'ricambio;MANN-FILTER|W 610/3;Negozio DE;Gruppo DE;;2026-12-01;12,19;si;pubblico;no;;;19',
            'ricambio;MANN-FILTER|W 610/3;Negozio IT;Gruppo IT;;2026-12-01;12,49;si;pubblico;no;;;',
        ], [], self::INTESTAZIONE_RILEVAZIONI.';iva_pct');

        $this->assertSame('10.24', $this->euro($this->riga('Ricambi', 'Codice', 'W 610/3')['Valore nuovo']));
    }

    public function test_ricarico_che_oggi_vale_zero(): void
    {
        $this->confronta([
            'ricarico;generica|ufficiale;Indagine;Gruppo I;;2026-06-01;0,10;no;;;;',
        ]);

        $r = array_values(array_filter($this->fogli['Ricarichi'],
            fn ($x) => $x['Tipo officina'] === 'generica' && $x['Tipo di prezzo'] === 'listino ufficiale'))[0];
        $this->assertSame('0.10', $this->euro($r['Valore nuovo']));
        $this->assertNull($r['Differenza %']);
        $this->assertNotSame('in linea', $r['Motivo']);
    }

    public function test_riga_con_troppe_colonne_rifiutata(): void
    {
        $file = $this->cartella.DIRECTORY_SEPARATOR.'rilevazioni.csv';
        file_put_contents($file, self::INTESTAZIONE_RILEVAZIONI."\n".'ore;1|Batteria;X;X;;2026-11-01;0,5;;;;modello;nota; con punto e virgola'."\n");

        $this->assertSame(1, Artisan::call('equo:confronta-prezzi', ['rilevazioni' => $file, '--uscita' => $this->cartella.DIRECTORY_SEPARATOR.'x.xlsx']));
        $this->assertStringContainsString('più colonne', Artisan::output());
    }

    public function test_ricarico_senza_fonti(): void
    {
        $this->confronta([]);

        foreach ($this->fogli['Ricarichi'] as $r) {
            $this->assertNull($r['Valore nuovo']);
            $this->assertStringContainsString('nessuna fonte pubblica', $r['Motivo']);
        }
    }

    public function test_fonte_solo_con_account_e_scritta_nel_motivo(): void
    {
        $this->confronta([], [
            'Awin;Autodoc SE;ricambio;https://www.awin.com;gratis;account;Awin (affiliati);',
        ]);

        $r = $this->riga('Ricambi', 'Codice', 'W 610/3');
        $this->assertNull($r['Valore nuovo']);
        $this->assertStringContainsString('Awin (affiliati)', $r['Motivo']);
        $this->assertSame('da provare con account', $this->riga('Fonti', 'Fonte', 'Awin')['Esito']);
    }

    public function test_ore_solo_per_modello_non_bastano(): void
    {
        $this->confronta([
            'ore;1|Tagliando completo;Sito X;Gruppo X;;2026-11-01;1,5;;;;modello;',
        ]);

        $r = $this->rigaOre('Panda (319)', 'Tagliando completo');
        $this->assertNull($r['Valore nuovo']);
        $this->assertStringContainsString('non abbastanza precisa', $r['Motivo']);
    }

    public function test_dato_troppo_vecchio(): void
    {
        $this->confronta([
            'tariffa;nord|concessionaria;Rivista;Gruppo R;;2020-01-01;70,00;no;;;area;',
        ]);

        $lombardia = array_values(array_filter($this->fogli['Tariffe orarie'],
            fn ($x) => $x['Regione'] === 'Lombardia' && $x['Tipo officina'] === 'concessionaria'))[0];
        $this->assertNull($lombardia['Valore nuovo']);
        $this->assertStringContainsString('più vecchio di 3 anni', $lombardia['Motivo']);
    }

    public function test_effetto_sulle_stime_senza_rilevazioni_resta_uguale(): void
    {
        $this->confronta([]);

        $r = $this->rigaEffetto('Panda (319)', 'Tagliando completo', 'generica', 'Lombardia');
        $this->assertSame('242.84', $this->euro($r['Stima oggi']));
        $this->assertSame('242.84', $this->euro($r['Stima nuova']));
    }

    public function test_effetto_sulle_stime_con_una_tariffa_nuova(): void
    {
        // Panda tagliando, generica Lombardia: 1.41 ore fatturate × 54 €/h oggi. Con 44 €/h la manodopera
        // scende di 1.41 × 10 = 14.10 netti, cioè 17.20 IVA inclusa: 242.84 → 225.64.
        $this->confronta([
            'tariffa;nord|generica;Indagine;Gruppo I;;2026-06-01;44,00;no;;;area;',
        ]);

        $r = $this->rigaEffetto('Panda (319)', 'Tagliando completo', 'generica', 'Lombardia');
        $this->assertSame('225.64', $this->euro($r['Stima nuova']));
    }

    public function test_il_database_non_cambia(): void
    {
        $prima = $this->impronta();
        $this->confronta([
            'tariffa;nazionale|generica;Indagine;Gruppo I;;2026-06-01;40,00;no;;;nazionale;',
            'ricambio;MANN-FILTER|W 610/3;Negozio A;Gruppo A;;2026-12-01;10,00;si;pubblico;no;;',
            'ricambio;MANN-FILTER|W 610/3;Negozio B;Gruppo B;;2026-12-01;10,50;si;pubblico;no;;',
        ]);
        $this->assertSame($prima, $this->impronta());
    }

    /** @return array<string, string> */
    private function impronta(): array
    {
        $impronta = [];
        foreach (['part_prices', 'price_samples', 'labor_hours', 'labor_rates', 'markups', 'sources', 'market_benchmarks'] as $tabella) {
            $impronta[$tabella] = md5(json_encode(DB::table($tabella)->get()));
        }

        return $impronta;
    }

    /** @return array<string, mixed> */
    private function rigaTariffa(string $regione, string $officina): array
    {
        foreach ($this->fogli['Tariffe orarie'] as $r) {
            if ($r['Regione'] === $regione && $r['Tipo officina'] === $officina) {
                return $r;
            }
        }
        $this->fail("Tariffe: nessuna riga per {$regione} / {$officina}");
    }

    /** @return array<string, mixed> */
    private function rigaOre(string $modello, string $intervento): array
    {
        foreach ($this->fogli['Ore di lavoro'] as $r) {
            if ($r['Modello'] === $modello && $r['Intervento'] === $intervento) {
                return $r;
            }
        }
        $this->fail("Ore: nessuna riga per {$modello} / {$intervento}");
    }

    /** @return array<string, mixed> */
    private function rigaEffetto(string $modello, string $intervento, string $officina, string $regione): array
    {
        foreach ($this->fogli['Effetto sulle stime'] as $r) {
            if ($r['Modello'] === $modello && $r['Intervento'] === $intervento && $r['Tipo officina'] === $officina && $r['Regione'] === $regione) {
                return $r;
            }
        }
        $this->fail("Effetto: nessuna riga per {$modello} / {$intervento} / {$officina} / {$regione}");
    }

    private function euro(mixed $valore): ?string
    {
        return $valore === null || $valore === '' ? null : number_format((float) $valore, 2, '.', '');
    }
}
