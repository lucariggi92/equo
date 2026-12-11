# Schema del database `equo`

Le 20 tabelle dei dati di EQUO e i loro collegamenti (dal 16/11/2026 lo schema sta nelle migration di Laravel; la tabella delle fatture `calibrations` è stata tolta). GitHub disegna il diagramma da solo; la versione in immagine è in [`../docs/architettura/schema-database-equo.png`](../docs/architettura/schema-database-equo.png).
Nomi delle tabelle in inglese, nomi delle colonne in italiano (revisione PM del 2026-11-12).

```mermaid
erDiagram
  brands ||--o{ car_models : "ha"
  car_models ||--o{ variants : "ha"
  variants ||--o{ intervention_components : "richiede"
  interventions ||--o{ intervention_components : "composto da"
  components ||--o{ intervention_components : "pezzo"
  variants ||--o{ part_qualities : "monta"
  components ||--o{ part_qualities : "pezzo"
  spare_parts ||--o{ part_qualities : "codice"
  spare_parts ||--o{ part_prices : "prezzo nel tempo"
  part_prices ||--o{ price_samples : "mediana di"
  sources ||--o{ price_samples : "prova"
  sources ||--o{ reference_prices : "prova"
  components ||--o{ reference_prices : "categoria"
  variants ||--o{ labor_hours : "tempo"
  interventions ||--o{ labor_hours : "tempo"
  sources |o--o{ labor_hours : "prova"
  regions ||--o{ labor_rates : "tariffa"
  sources |o--o{ labor_rates : "prova"
  sources ||--o{ market_benchmarks : "prova"
  variants |o--o{ market_benchmarks : "auto"
  interventions |o--o{ market_benchmarks : "intervento"
  variants |o--o{ quote_requests : "auto"
  interventions |o--o{ quote_requests : "scelto"
  regions ||--o{ quote_requests : "dove"
  quote_requests ||--o{ quote_request_interventions : "più lavori"
  interventions ||--o{ quote_request_interventions : "scelto"

  brands { smallint id PK
    varchar nome UK }
  car_models { smallint id PK
    smallint marca_id FK
    varchar nome
    varchar segmento
    bool info_completed }
  variants { smallint id PK
    smallint modello_id FK
    varchar etichetta
    enum alimentazione
    enum distribuzione
    enum cambio "manuale, robotizzato, automatico"
    varchar olio_specifica
    smallint anno_produzione_inizio
    smallint anno_produzione_fine }
  interventions { tinyint id PK
    varchar nome UK
    enum tipo "pacchetto o singolo"
    bool visibile_nel_form }
  components { smallint id PK
    varchar descrizione UK
    enum categoria
    enum unita "pezzo set kit litro" }
  intervention_components { smallint variante_id PK,FK
    tinyint intervento_id PK,FK
    smallint componente_id PK,FK
    decimal quantita }
  spare_parts { int id PK
    varchar produttore UK
    varchar codice UK
    varchar descrizione
    bool generico }
  part_qualities { smallint variante_id PK,FK
    smallint componente_id PK,FK
    enum qualita PK
    int ricambio_id FK }
  part_prices { int id PK
    int ricambio_id FK
    decimal prezzo_netto
    enum tipo_fonte "ufficiale o media"
    enum metodo "scala D5"
    bool da_avvalorare
    decimal prezzo_stimato "stima D5 senza questo prezzo"
    decimal scarto_stima_pct "negozi contro stima, %"
    tinyint n_campioni
    date valido_dal
    date valido_al }
  price_samples { int id PK
    int prezzo_id FK
    int fonte_id FK
    decimal prezzo_fonte
    bool iva_inclusa
    decimal prezzo_netto
    bool scartato }
  reference_prices { int id PK
    smallint componente_id FK
    enum qualita
    varchar produttore
    varchar codice
    decimal prezzo_netto
    int fonte_id FK }
  sources { int id PK
    enum tipo
    varchar riferimento
    enum affidabilita "basso medio elevato"
    varchar url
    date data_rilevazione }
  labor_hours { smallint variante_id PK,FK
    tinyint intervento_id PK,FK
    decimal ore
    enum origine
    int fonte_id FK }
  regions { tinyint id PK
    varchar nome UK
    enum area }
  labor_rates { int id PK
    tinyint regione_id FK
    enum tipo_officina
    decimal tariffa_oraria_netta
    enum origine
    date valido_dal
    date valido_al
    int fonte_id FK }
  markups { int id PK
    enum tipo_officina
    enum tipo_fonte
    decimal fattore
    enum origine
    date valido_dal
    date valido_al }
  market_benchmarks { int id PK
    int fonte_id FK
    enum tipo_dato
    enum tipo_officina
    enum area
    smallint variante_id FK
    tinyint intervento_id FK
    decimal valore_min
    decimal valore_max
    boolean iva_inclusa
    smallint anno_riferimento
  }
  quote_requests { int id PK
    datetime creata_il
    smallint variante_id FK
    smallint anno_immatricolazione
    tinyint intervento_id FK
    tinyint numero_interventi
    varchar altro_intervento
    enum qualita
    tinyint regione_id FK
    enum tipo_officina
    decimal importo_preventivo
    decimal stima_calcolata
    enum esito }
  quote_request_interventions { int richiesta_id FK
    tinyint intervento_id FK }
  settings { varchar chiave PK
    varchar valore }
```

## Corrispondenza con i nomi vecchi

| Prima | Ora | | Prima | Ora |
|---|---|---|---|---|
| impostazioni | `settings` | | ricambi | `spare_parts` |
| regioni | `regions` | | applicazioni | `part_qualities` |
| fonti | `sources` | | prezzi_ricambi | `part_prices` |
| marche | `brands` | | prezzi_campioni | `price_samples` |
| modelli | `car_models` | | ore_stimate | `labor_hours` |
| varianti | `variants` | | tariffe_manodopera | `labor_rates` |
| interventi | `interventions` | | ricarichi | `markups` |
| componenti | `components` | | tarature | `calibrations` *(tolta il 16/11/2026)* |
| distinta_base | `intervention_components` | | interventi_esclusi | *(eliminata)* |
| — | `quote_requests` *(nuova)* | | — | `reference_prices` *(nuova, D5)* |
| — | `market_benchmarks` *(nuova, M8)* | | | |

`car_models` e non `models`: in Laravel una classe `Model` andrebbe in conflitto con la classe base di Eloquent.

## Tabelle senza collegamenti diretti

- **`markups`**: si legge con la coppia (`tipo_officina`, `tipo_fonte`). `tipo_fonte` arriva dal prezzo del ricambio, `tipo_officina` dalla scelta dell'utente. Il valore è un'assunzione dichiarata (D6), confrontata con i valori pubblicati di `market_benchmarks` (D7).
- **`settings`**: parametri globali (IVA, soglie del verdetto, ore minime, regole della taratura M8).
- **`market_benchmarks`**: valori di mercato pubblicati (tariffe orarie per tipo di officina e area, prezzi al cliente per variante e intervento), con fonte e anno di riferimento. La procedura `taratura` li confronta con i valori EQUO.
- **`labor_hours.origine`**: `assunzione` (D6), `tempario` (tempo pubblicato per la versione), `reale` (fatture, officine).

## Come si legge una stima

1. L'utente sceglie **variante**, **intervento**, **qualità**, **regione** e **tipo officina**.
2. `intervention_components` elenca i componenti e le quantità per quella variante e quell'intervento.
3. `part_qualities` trova il codice in `spare_parts` per ogni componente nella qualità scelta.
4. `part_prices` dà il prezzo corrente del codice (`valido_al` vuoto), e il suo `tipo_fonte`.
5. `markups` dà il fattore per (`tipo_officina`, `tipo_fonte`).
6. `labor_hours` × `labor_rates` (regione + tipo officina) dà la manodopera.
7. Alla somma si applica `settings.iva_pct`.
8. La richiesta e il verdetto si salvano, anonimi, in `quote_requests`; se i lavori sono 2 o 3, ognuno ha una riga in `quote_request_interventions`.
