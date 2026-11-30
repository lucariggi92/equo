# Frontend React

App web mobile-first di EQUO: React 19 + Vite + Tailwind CSS. Una domanda per schermata, con una barra di avanzamento sotto l'intestazione ("Domanda 3 di 8"): regione, auto (un solo elenco come nella V1: modello sopra, motore sotto), anno di immatricolazione (facoltativo, da un menù a tendina con i soli anni di produzione della versione scelta), intervento (pacchetti e pezzi singoli, o descritto a parole), qualità dei ricambi, tipo di officina, importo, IVA. Per tornare indietro: la freccia in alto a sinistra, il pulsante "Indietro" in basso o il gesto "indietro" del telefono (ogni domanda è un passo della cronologia del browser, le risposte restano). Poi l'attesa con la rotellina (almeno 3 secondi, anche se l'API risponde prima) e il report con il prezzo calcolato in grande e, subito sotto, lo scarto in euro (in più o in meno) con i colori del semaforo.

**Stato:** stile della V1, collegata all'API di [`../backend-laravel`](../backend-laravel/README.md) (fase React del pilota, passi R2-R7). Tutti gli elenchi arrivano dall'API; nessun dato è scritto nel sito.

## Avvio

Requisiti: Node.js 20+ e l'API Laravel avviata (`C:\php85\php.exe artisan serve` in `backend-laravel`, porta 8000).

```bash
npm install
npm run dev
```

L'app si apre su http://localhost:5173. Per fermarla: Ctrl + C nel terminale.

Altri comandi: `npm run build` (versione di produzione in `dist/`), `npm run lint`, `npm run preview`.

## Test nel browser

`npm run test:browser` prova sei percorsi completi, come li farebbe un utente, sia su computer sia su un telefono piccolo (iPhone SE): 12 prove in tutto, circa 3 minuti.

| Percorso | Cosa controlla |
|---|---|
| Tagliando della Panda | dalla prima domanda al verdetto: «Preventivo Equo», 242,84 €, +7,16 €, e i dati giusti inviati all'API |
| Dati insufficienti | niente verdetto, «Mancano: Candela», stima parziale, niente messaggio per il meccanico |
| Tasto indietro | il gesto indietro del browser torna alla domanda precedente (le risposte restano) senza uscire dal sito; dal risultato la freccia riporta al riepilogo |
| Tema chiaro e scuro | il pulsante cambia i colori e la scelta resta dopo aver ricaricato la pagina |
| Tutto nello schermo | a ogni domanda il pulsante Avanti è visibile per intero e la pagina non scorre di lato |
| API che non risponde | compare «Riprova» e, quando il servizio torna, le regioni si caricano |

Non servono l'API né il database: le risposte dell'API sono in `tests/dati/` (copiate dall'API vera il 30/11/2026) e le restituisce il test. Si prova il sito compilato, su una porta a parte (5174): i test girano anche con il sito di sviluppo aperto. Il browser è Edge, già presente su Windows; su un altro sistema: `npx playwright install chromium`, poi `EQUO_BROWSER=chromium npm run test:browser`.

## Configurazione

`VITE_API_URL` è l'indirizzo dell'API. In sviluppo può restare vuoto: il sito usa http://localhost:8000/api. Online va impostato (copia `.env.example` in `.env`) e l'indirizzo del sito va messo in `FRONTEND_URL` del backend, altrimenti il browser blocca le risposte. `.env` non va su git.

Se l'API non risponde, il sito lo dice e mostra il pulsante Riprova; gli errori sui dati arrivano dall'API già in italiano.

## Struttura

| Cartella | Contenuto |
|---|---|
| `src/screens/` | benvenuto, le domande (`SceltaSingola` serve per qualità, officina e IVA), attesa, report |
| `src/components/` | componenti riusabili (Button, Keypad, Semaforo, StickyFooter…) |
| `src/api/` | `client.js`: le tre chiamate all'API Laravel (opzioni, varianti, verifica) e i messaggi di errore; `verifica.js`: testo del messaggio per il meccanico |
| `src/lib/` | formattazione (euro, percentuali, date, nome dell'auto) e copia del messaggio |

## Report

Disposizione della V1: semaforo, verdetto e una sola scheda (manodopera, ricambi e materiali, IVA, totale); tutto il resto è dietro il pulsante "Vedi il dettaglio della stima". Mostra il verdetto dell'API (equo, sopra la media, anomalo) oppure "dati insufficienti" quando manca un prezzo: in quel caso niente verdetto, l'elenco di cosa manca e la stima indicata come parziale. Nel dettaglio: ricambi, ricarico, manodopera con ore e tariffa, forbice, i ricambi considerati con l'affidabilità di ognuno (verificato, indicativo, stimato), la data dei prezzi e il messaggio per il meccanico. Il preventivo senza IVA viene portato al lordo dall'API prima del confronto.

