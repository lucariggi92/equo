import { readFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';

// Risposte dell'API vera (Panda 1.2, tagliando, Lombardia, ricambi equivalenti, officina generica, 250 € IVA inclusa),
// salvate il 30/11/2026: è l'esempio del README, stima 242,84 €, verdetto equo.
const leggi = (nome) => JSON.parse(readFileSync(new URL(`./dati/${nome}`, import.meta.url), 'utf-8'));
const OPZIONI = leggi('opzioni.json');
const PANDA = leggi('verifica-panda.json');

// stessa verifica, ma senza il prezzo delle candele: niente verdetto, solo la stima parziale
function senzaCandele() {
  const r = structuredClone(PANDA);
  const candela = r.dettaglio.find((d) => d.voce === 'Candela');
  Object.assign(candela, { prezzo_unitario_netto: null, totale_netto: null, metodo: null, da: null, a: null });
  Object.assign(r.riepilogo, { completo: false, mancanti: ['Candela'], ricambi_con_prezzo: 4 });
  Object.assign(r.verdetto, { esito: 'dati_insufficienti', scostamento_pct: null });
  return r;
}

// L'API finta: risponde alle due chiamate del sito e registra la richiesta di verifica.
async function api(page, { verifica = PANDA, opzioniGuaste = false } = {}) {
  const inviate = [];
  await page.route('**/api/opzioni', (route) => (opzioniGuaste
    ? route.fulfill({ status: 500, json: { message: 'errore' } })
    : route.fulfill({ json: OPZIONI })));
  await page.route('**/api/verifica', (route) => {
    inviate.push(route.request().postDataJSON());
    return route.fulfill({ json: verifica });
  });
  return inviate;
}

const avanti = (page) => page.getByRole('button', { name: 'Avanti', exact: true }).click();
const domanda = (page, testo) => expect(page.getByRole('heading', { level: 1 })).toHaveText(testo);

// Tutte le domande, dalla regione al riepilogo, con le risposte dell'esempio del README.
async function compila(page) {
  await page.goto('/');
  await page.getByRole('button', { name: 'Inizia la verifica' }).click();

  await domanda(page, 'Qual è la tua Regione?');
  await page.getByPlaceholder('Cerca regione…').fill('Lombardia');
  await expect(page.getByRole('option', { name: 'Lombardia' })).toHaveAttribute('aria-selected', 'true');
  await avanti(page);

  await domanda(page, 'Di che marca è la tua auto?');
  await page.getByPlaceholder('Cerca marca…').fill('Fiat');
  await expect(page.getByRole('option', { name: 'Fiat' })).toHaveAttribute('aria-selected', 'true');
  await avanti(page);

  await domanda(page, 'Quale Fiat guidi?');
  await page.getByPlaceholder('Cerca modello o motore…').fill('Panda');
  await expect(page.getByRole('option', { name: /Panda/ })).toHaveAttribute('aria-selected', 'true');
  await avanti(page);

  await domanda(page, 'In che anno è stata immatricolata?');
  await avanti(page); // facoltativo: la Panda ha una sola versione, si va dritti all'intervento

  await domanda(page, 'Che intervento devi fare?');
  await page.getByRole('button', { name: /Tagliando completo/ }).click();
  await avanti(page);

  await domanda(page, "Che ricambi monterà l'officina?");
  await page.getByRole('button', { name: /Equivalent/ }).click();
  await avanti(page);

  await domanda(page, "Dove fai l'intervento?");
  await page.getByRole('button', { name: /Officina generica|Generica/ }).click();
  await avanti(page);

  await domanda(page, 'Quanto ti ha chiesto il meccanico?');
  await page.getByLabel('Importo del preventivo').fill('250');
  await page.getByRole('radio', { name: 'IVA inclusa' }).click();
  await avanti(page);

  await domanda(page, 'Controlla i dati');
}

test('tagliando della Panda: dalla prima domanda al verdetto equo', async ({ page }) => {
  const inviate = await api(page);
  await compila(page);
  await page.getByRole('button', { name: 'Verifica', exact: true }).click();

  await expect(page.getByRole('heading', { name: 'Preventivo Equo' })).toBeVisible({ timeout: 10_000 });
  // la stima in grande e lo scarto in euro, subito sotto il verdetto
  await expect(page.locator('.stima .amount')).toContainText('242,84');
  await expect(page.locator('.scarto-valore')).toContainText('7,16');
  await expect(page.getByRole('button', { name: 'Copia messaggio per il meccanico' })).toBeVisible();

  // all'API sono arrivate le risposte date, con gli identificativi giusti
  const lombardia = OPZIONI.regioni.find((r) => r.nome === 'Lombardia');
  expect(inviate).toHaveLength(1);
  expect(inviate[0]).toMatchObject({
    regione_id: lombardia.id, qualita: 'equivalente', tipo_officina: 'generica',
    importo_preventivo: 250, iva_inclusa: true, anno_immatricolazione: null,
  });
});

test('dati insufficienti: nessun verdetto, si dice cosa manca', async ({ page }) => {
  await api(page, { verifica: senzaCandele() });
  await compila(page);
  await page.getByRole('button', { name: 'Verifica', exact: true }).click();

  await expect(page.getByRole('heading', { name: 'Dati insufficienti per un verdetto' })).toBeVisible({ timeout: 10_000 });
  await expect(page.getByText('Mancano: Candela.')).toBeVisible();
  await expect(page.getByText('Stima parziale (solo voci con prezzo)')).toBeVisible();
  // senza una stima completa non si propone il messaggio per il meccanico
  await expect(page.getByRole('button', { name: 'Copia messaggio per il meccanico' })).toHaveCount(0);
});

test('il tasto indietro del browser torna alla domanda precedente, senza uscire dal sito', async ({ page }) => {
  await api(page);
  await compila(page);

  await page.goBack();
  await domanda(page, 'Quanto ti ha chiesto il meccanico?');
  // la risposta data resta
  await expect(page.getByLabel('Importo del preventivo')).toHaveValue('250');
  await page.goBack();
  await domanda(page, "Dove fai l'intervento?");
  await page.goForward();
  await domanda(page, 'Quanto ti ha chiesto il meccanico?');

  // dal risultato, la freccia in alto riporta al riepilogo
  await avanti(page);
  await page.getByRole('button', { name: 'Verifica', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Preventivo Equo' })).toBeVisible({ timeout: 10_000 });
  await page.getByRole('button', { name: 'Torna alla domanda precedente' }).click();
  await domanda(page, 'Controlla i dati');
  expect(new URL(page.url()).host).toBe('127.0.0.1:5174');
});

test('tema chiaro e scuro: il pulsante cambia i colori e la scelta resta', async ({ page }) => {
  await api(page);
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.goto('/');
  const sfondo = () => page.evaluate(() => getComputedStyle(document.body).backgroundColor);
  const scuro = await sfondo();

  await page.getByRole('button', { name: 'Passa alla versione chiara' }).click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
  await expect.poll(sfondo).not.toBe(scuro);

  // ricaricando la pagina resta chiaro, anche se il telefono è impostato su scuro
  await page.reload();
  await expect(page.getByRole('button', { name: 'Passa alla versione scura' })).toBeVisible();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
});

test('ogni domanda sta nello schermo: Avanti sempre visibile, niente scorrimento di lato', async ({ page }) => {
  await api(page);
  // controllo fatto a ogni schermata del percorso, sia su computer sia sul telefono piccolo
  const controlla = async () => {
    const avantiVisibile = page.getByRole('button', { name: /^(Avanti|Verifica)$/ });
    await expect(avantiVisibile).toBeInViewport({ ratio: 1 });
    const largo = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(largo, 'la pagina scorre di lato').toBeLessThanOrEqual(0);
  };
  await page.route('**/api/verifica', (route) => route.fulfill({ json: PANDA }));
  await page.goto('/');
  await page.getByRole('button', { name: 'Inizia la verifica' }).click();
  const passi = [
    ['Cerca regione…', 'Lombardia'], ['Cerca marca…', 'Fiat'], ['Cerca modello o motore…', 'Panda'],
  ];
  for (const [campo, testo] of passi) {
    await page.getByPlaceholder(campo).fill(testo);
    await controlla();
    await avanti(page);
  }
  await controlla(); // anno
  await avanti(page);
  await page.getByRole('button', { name: /Tagliando completo/ }).click();
  await controlla();
  await avanti(page);
  await page.getByRole('button', { name: /Equivalent/ }).click();
  await controlla();
  await avanti(page);
  await page.getByRole('button', { name: /Officina generica|Generica/ }).click();
  await controlla();
  await avanti(page);
  await page.getByLabel('Importo del preventivo').fill('250');
  await page.getByRole('radio', { name: 'IVA inclusa' }).click();
  await controlla();
  await avanti(page);
  await controlla(); // riepilogo
});

test("se l'API non risponde si può riprovare", async ({ page }) => {
  await api(page, { opzioniGuaste: true });
  await page.goto('/');
  await page.getByRole('button', { name: 'Inizia la verifica' }).click();
  const riprova = page.getByRole('button', { name: 'Riprova' });
  await expect(riprova).toBeVisible();

  // il servizio torna: "Riprova" carica le regioni
  await page.unroute('**/api/opzioni');
  await page.route('**/api/opzioni', (route) => route.fulfill({ json: OPZIONI }));
  await riprova.click();
  await expect(page.getByPlaceholder('Cerca regione…')).toBeVisible();
});
