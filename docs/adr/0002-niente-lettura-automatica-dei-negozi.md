---
status: accepted
---

# Niente lettura automatica (scraping) dei negozi: i prezzi arrivano solo da canali ufficiali

Il 2 dicembre 2026 abbiamo cercato un metodo già pronto per leggere in automatico i prezzi, perché la maggior parte dei valori di EQUO è un'ipotesi. Ne abbiamo misurato il risultato su tutte le 261 voci, con il comando `equo:confronta-prezzi` (issue #7).

Il tentativo è fallito:
- i programmi pronti (Apify, Bright Data, Oxylabs) funzionano solo perché leggono siti che bloccano la lettura automatica, come Autodoc, Mister-Auto e idealo;
- le fonti leggibili senza account hanno dato 0 valori nuovi su 81 ricambi, 0 su 114 ore di lavoro e 0 su 6 ricarichi;
- per le tariffe orarie sono arrivati 40 valori su 60, ma l'unico cambio grande (le concessionarie del Centro, da 56 a 90 €/h) allontana la stima dal prezzo pubblicato.

Abbiamo deciso di non aggirare i blocchi dei siti e di non usare servizi che lo fanno. I prezzi dei ricambi arriveranno solo da canali ufficiali: i cataloghi per affiliati di Awin, Adtraction e Tradedoubler, e l'interfaccia per sviluppatori di eBay. Gli account li apre il PM. Il repository è pubblico e la credibilità di EQUO dipende da dati presi in modo pulito (decisione del PM del 2 dicembre 2026).

## Considered Options

- **Usare un servizio di lettura pronto (circa 1-5 $ ogni 1.000 prezzi)**: scartato. Il servizio aggira i blocchi al posto nostro, ma il rischio sulle condizioni d'uso dei siti resta di EQUO.
- **Comprare dati già raccolti (Bright Data, da 250 $ ogni 100.000 righe)**: scartato. Sono nati dalla stessa lettura che aggira i blocchi, e riguardano soprattutto negozi americani.
- **Leggere i tempi per versione di idGarages**: non possibile. Arrivano da un indirizzo (`/api/`) che le regole del sito vietano di leggere. Restano leggibili solo i tempi medi per modello, che usiamo come controllo.

## Consequences

- Finché gli account non sono aperti, i prezzi dei ricambi restano stime. Il resoconto del confronto indica, voce per voce, quale account sbloccherebbe ciascuna.
- Awin da solo non basta: i negozi di ricambi italiani che ha sono quasi tutti del gruppo Autodoc e contano come una fonte sola. Serve anche Adtraction (Autoricambi Seccia).
- Le reti di affiliazione potrebbero approvare EQUO solo dopo la messa online del sito.
- Per riprovare dopo aver aperto un account, si rilancia `equo:confronta-prezzi` e si confrontano i numeri con quelli di questo tentativo.
