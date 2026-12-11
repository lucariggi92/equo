# import/

Carica nel database i dati della raccolta prezzi (task M4).

| File | Cosa è | Su git |
|---|---|---|
| `importa_dati.py` | lo script di import | sì |
| `elenco-fonti.xlsx` | le fonti con il rating di affidabilità | no |
| `ultimo-import.sql`, `report-import.txt` | SQL generato e report dell'ultimo import | no |

Il file con i dati raccolti (`dati-disponibili.xlsx`) sta fuori dal repository, in `_v2/LISTINI PREZZI/`.

## Uso

Dalla cartella `database-mysql` (serve Python con `openpyxl`):

```powershell
python import/importa_dati.py "..\_v2\LISTINI PREZZI\dati-disponibili.xlsx" --prova   # controlla e annulla
python import/importa_dati.py "..\_v2\LISTINI PREZZI\dati-disponibili.xlsx"           # carica
```

Il report elenca le righe accettate e quelle scartate, con il motivo.

## Regole applicate

- Ogni riga deve avere una fonte presente nel foglio Fonti, l'URL o il documento e la data.
- **Varianti**: la colonna **Cambio** accetta `manuale`, `robotizzato` o `automatico` (vuota = non noto). Con `automatico` la frizione non si propone.
- Fonte **basso**: la riga non entra mai.
- **Prezzi**: basta un campione da fonte **elevato**; altrimenti servono almeno **2 campioni medio** da **negozi di gruppi diversi** (colonna "Gruppo societario" del foglio Fonti: tre siti dello stesso gruppo valgono uno). Si scartano quelli oltre ±50% dalla mediana e si usa la mediana dei restanti. Il netto si calcola togliendo l'IVA della fonte.
- **Prezzi mancanti (D5)**: se c'è un solo negozio indipendente il prezzo è `indicativo`. Altrimenti lo script stima: mediana dei prezzi dello stesso produttore e categoria (prima nello stesso sottotipo, es. disco ventilato), poi rapporto tra qualità (stesso pezzo, altra qualità × rapporto mediano), 5 mediana della categoria nella stessa qualità (5b: dell'altra qualità × rapporto). Servono almeno 3 riferimenti. I componenti senza codice ricevono un ricambio `GENERICO` di categoria. Tutte le stime sono `da_avvalorare`.
- **Scarto dalla stima** (decisione PM 2026-12-11): per ogni prezzo dei negozi (rilevato o indicativo) lo script calcola anche la stima D5 come se quel prezzo non ci fosse e la salva in `part_prices.prezzo_stimato`; la colonna `scarto_stima_pct` dice di quanto il negozio si discosta. Il report elenca tutti gli scarti e segnala da ricontrollare quelli oltre ±50%. Il prezzo usato resta sempre quello del negozio.
- **Riferimenti**: il foglio Riferimenti alimenta `reference_prices`, la base statistica (anche codici di altre auto).
- **Backtest**: il report nasconde ogni prezzo reale, lo ristima e riporta l'errore medio per metodo.
- **Ore, Tariffe, Ricarichi**: le righe con fonte di tipo `fattura` o `officina` sono `reale`/`taratura`; le ore da fonte di tipo `tempario` sono `tempario`; tutte le altre `assunzione` (i valori della decisione D6). Il foglio Ricarichi alimenta `markups` finché non ci sono abbastanza fatture per la taratura.
- **Mercato** (taratura M8 senza fatture): tariffe orarie (`tariffa_oraria`, per tipo di officina e area) e prezzi al cliente (`prezzo_intervento`, per variante e intervento), con IVA sì/no e anno di riferimento. La tabella `market_benchmarks` si svuota e si ricarica a ogni import.
- Tutto in una transazione: se qualcosa va storto nel database, non si salva niente.
- Rieseguibile: un prezzo uguale non crea righe nuove; un prezzo diverso chiude il vecchio (`valido_al`) e apre il nuovo.
- **Righe cancellate dall'Excel**: il database riflette sempre l'Excel. Quello che non c'è più si toglie: composizione, codici, ricambi che nessuna auto usa (con i loro prezzi), riferimenti, ore, versioni, modelli, marche e fonti non più usate. Prezzi, tariffe e ricarichi correnti si chiudono con `valido_al`, così resta lo storico. Una versione con richieste degli utenti non si cancella: resta senza dati e il report la segnala. Se un foglio manca o non ha nessuna riga valida, le sue righe nel database non si toccano (un file sbagliato non svuota il database). Il report elenca quante righe sono state tolte; con `--prova` si vede prima cosa verrebbe tolto.

## Dall'area riservata (task L8)

L'area riservata di Laravel lancia questo stesso script dalla pagina Import dati, con tre opzioni in più: `--cnf=<file>` (credenziali di `equo_import` in un file temporaneo), `--database=<nome>` (di default `equo`) e `--mysql=<programma>`. Prima della prova senza salvare, poi, alla conferma, backup automatico e import vero.
