---
status: accepted
---

# I prezzi correnti dei ricambi nati da una raccolta li gestisce la raccolta, non l'Excel

L'import dall'Excel rispecchia il file: chiude ogni prezzo corrente che non trova nel file. Con la raccolta mensile automatica un prezzo aggiornato dalla raccolta verrebbe chiuso al primo import successivo. Abbiamo deciso che i prezzi correnti dei ricambi nati da una raccolta appartengono alla raccolta: l'import non li chiude più e nel suo resoconto elenca quelli che ha lasciato stare. L'Excel resta la fonte per auto, interventi, composizione, ore di lavoro e ipotesi (tariffe e ricarichi). Così la raccolta resta automatica e nessuna delle due strade cancella il lavoro dell'altra (decisione del PM del 2 dicembre 2026, issue #6).

## Considered Options

- **L'Excel comanda su tutto e la raccolta scrive nel file**: scartata, perché un programma che modifica un file Excel ogni mese è fragile e il file diventerebbe un secondo database.
- **La raccolta propone e basta, ogni prezzo si riporta a mano nell'Excel**: scartata, perché la raccolta non sarebbe più automatica.

## Consequences

- Chi legge l'import non deve «sistemare» il fatto che certi prezzi correnti non risultino nell'Excel: è voluto.
- Per riportare un ricambio sotto l'Excel bisogna prima chiuderne il prezzo nato dalla raccolta; non succede da solo.
