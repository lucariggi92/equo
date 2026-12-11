<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Fonte unica (decisione PM 2026-12-11): un prezzo letto da un solo negozio si usa, ma accanto si tiene sempre
 * la stima statistica D5 dello stesso ricambio, calcolata come se il prezzo non ci fosse. Lo scarto dice quanto
 * il negozio si discosta dalla stima: serve a vedere quali prezzi ricontrollare e quanto sono affidabili le stime.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
ALTER TABLE part_prices
  ADD COLUMN prezzo_stimato DECIMAL(10,4) NULL
    COMMENT 'Stima D5 dello stesso ricambio calcolata senza questo prezzo; NULL per le stime e quando non si può stimare' AFTER nota_stima,
  ADD COLUMN scarto_stima_pct DECIMAL(7,1) AS (ROUND((prezzo_netto - prezzo_stimato) / prezzo_stimato * 100, 1)) STORED
    COMMENT 'Quanto il prezzo dei negozi si discosta dalla stima D5, in %: positivo = negozio più caro della stima' AFTER prezzo_stimato
SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE part_prices DROP COLUMN scarto_stima_pct, DROP COLUMN prezzo_stimato');
    }
};
