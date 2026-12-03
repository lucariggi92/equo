<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * N1: un preventivo con più lavori (2 o 3).
 * Con un lavoro solo tutto resta in quote_requests, come prima. Con più lavori intervento_id resta vuoto,
 * numero_interventi dice quanti sono e i lavori stanno in quote_request_interventions: così il totale di più lavori
 * non si confonde mai, nelle statistiche, con il prezzo di un lavoro solo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
ALTER TABLE quote_requests
  ADD COLUMN numero_interventi TINYINT UNSIGNED NOT NULL DEFAULT 1
    COMMENT 'Lavori nel preventivo; da 2 in su stanno in quote_request_interventions' AFTER intervento_id,
  DROP CHECK ck_quote_requests_intervento,
  ADD CONSTRAINT ck_quote_requests_intervento CHECK (
    (numero_interventi = 1 AND (intervento_id IS NOT NULL OR altro_intervento IS NOT NULL))
    OR (numero_interventi BETWEEN 2 AND 3 AND intervento_id IS NULL AND altro_intervento IS NULL))
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE quote_request_interventions (
  richiesta_id   INT UNSIGNED NOT NULL,
  intervento_id  TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (richiesta_id, intervento_id),
  KEY idx_quote_request_interventions_intervento (intervento_id),
  CONSTRAINT fk_quote_request_interventions_richiesta  FOREIGN KEY (richiesta_id)  REFERENCES quote_requests (id),
  CONSTRAINT fk_quote_request_interventions_intervento FOREIGN KEY (intervento_id) REFERENCES interventions (id)
) ENGINE=InnoDB COMMENT='I lavori delle richieste con più di un lavoro (una riga per lavoro)'
SQL);
    }

    public function down(): void
    {
        // se esistono richieste con più lavori il vincolo vecchio non le accetta: meglio fermarsi che perderle
        if (DB::table('quote_requests')->where('numero_interventi', '>', 1)->exists()) {
            throw new RuntimeException('Ci sono richieste con più lavori: la migration non si annulla senza perderle.');
        }
        DB::statement('DROP TABLE quote_request_interventions');
        DB::statement(<<<'SQL'
ALTER TABLE quote_requests
  DROP CHECK ck_quote_requests_intervento,
  DROP COLUMN numero_interventi,
  ADD CONSTRAINT ck_quote_requests_intervento CHECK (intervento_id IS NOT NULL OR altro_intervento IS NOT NULL)
SQL);
    }
};
