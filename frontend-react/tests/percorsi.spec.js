import { readFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';

// Risposte dell'API vera (Panda 1.2, tagliando, Lombardia, ricambi equivalenti, officina generica, 250 € IVA inclusa),
// salvate il 30/11/2026: è l'esempio del README, stima 242,84 €, verdetto equo.
const leggi = (nome) => JSON.parse(readFileSync(new URL(`./dati/${nome}`, import.meta.url), 'utf-8'));
const OPZIONI = leggi('opzioni.json');
const PANDA = leggi('verifica-panda.json');
// Tagliando + freni anteriori, 500 € (404,61 €) e batteria + filtro abitacolo, con il minimo dell'officina (3/12/2026)
const DUE_LAVORI = leggi('verifica-lavori.json');
const MINIMO = leggi('verifica-minimo.json');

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
async function compila(page, lavori = [/^Tagliando completo/]) {
  await finoAgliInterventi(page);
  for (const l of lavori) await page.getByRole('button', { name: l }).click();
  await avanti(page);
  await daiRicambi(page);
}

async function finoAgliInterventi(page) {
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
}

async function daiRicambi(page) {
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

// ---------- N1: più lavori nello stesso preventivo ----------

const scheda = (page, nome) => page.getByRole('button', { name: new RegExp(`^${nome}`) });
const id = (nome) => OPZIONI.interventi.find((i) => i.nome === nome).id;

test('due lavori: riepilogo, stima per lavoro, un solo verdetto e messaggio con i nomi', async ({ page }) => {
  const inviate = await api(page, { verifica: DUE_LAVORI });
  await compila(page, [/^Tagliando completo/, /^Freni anteriori/]);

  const riepilogo = page.locator('.riepilogo-voci');
  await expect(riepilogo).toContainText('Tagliando completo');
  await expect(riepilogo).toContainText('Freni anteriori');
  await expect(page.getByRole('button', { name: 'Verifica', exact: true })).toBeInViewport({ ratio: 1 });
  await page.getByRole('button', { name: 'Verifica', exact: true }).click();

  await expect(page.getByRole('heading', { name: 'Preventivo Sopra la Media' })).toBeVisible({ timeout: 10_000 });
  await expect(page.locator('.stima .amount')).toContainText('404,61');
  await expect(page.getByText('€ 242,84')).toBeVisible();
  await expect(page.getByText('€ 161,77')).toBeVisible();
  await expect(page.getByText(/Le ore dei lavori sono sommate/)).toBeVisible();
  await expect(page.getByText(/per Tagliando completo e Freni anteriori su/)).toBeVisible();
  await page.getByRole('button', { name: 'Vedi il dettaglio della stima' }).click();
  await expect(page.getByText('2,21 ore')).toBeVisible(); // 1,41 + 0,80

  expect(inviate[0].intervento_ids).toEqual([id('Tagliando completo'), id('Freni anteriori')]);
  expect(inviate[0]).not.toHaveProperty('intervento_id');
  expect(inviate[0]).not.toHaveProperty('altro_intervento');
});

test('il minimo dell\'officina è una riga a parte e i conti tornano', async ({ page }) => {
  await api(page, { verifica: MINIMO });
  await compila(page, [/^Batteria/, /^Filtro abitacolo/]);
  await page.getByRole('button', { name: 'Verifica', exact: true }).click();
  const carta = page.locator('.voci', { hasText: "Minimo dell'officina" });
  await expect(carta).toBeVisible({ timeout: 10_000 });
  // 0,15 ore x 54 € + IVA = 9,88 €; il centesimo in più viene dagli arrotondamenti, così le righe danno il totale
  const cifre = (await carta.locator('.voce-valore').allTextContents()).map((t) => Math.round(Number(t.replace('€', '').replace(',', '.')) * 100));
  expect(cifre).toEqual([15623, 3840, 989, 20452]);
  expect(cifre[0] + cifre[1] + cifre[2]).toBe(cifre[3]);
});

test('un lavoro già compreso è spento e dice perché; un lavoro piccolo lascia il posto al grande', async ({ page }) => {
  await api(page);
  await finoAgliInterventi(page);

  await scheda(page, 'Tagliando completo').click();
  const filtro = scheda(page, 'Filtro aria');
  await expect(filtro).toHaveAttribute('aria-disabled', 'true');
  await expect(filtro).toContainText('già compreso in: Tagliando completo');
  await filtro.click({ force: true });
  await expect(filtro).toHaveAttribute('aria-pressed', 'false');

  // al contrario: prima il filtro, poi il tagliando
  await scheda(page, 'Tagliando completo').click();
  await filtro.click();
  await expect(filtro).toHaveAttribute('aria-pressed', 'true');
  await scheda(page, 'Tagliando completo').click();
  await expect(page.locator('.interventi-tolti')).toHaveText('Filtro aria: già compreso in Tagliando completo, quindi non serve più.');
  await expect(filtro).toHaveAttribute('aria-pressed', 'false');
  await expect(page.locator('.interventi-scelti')).toContainText('1 di 3');
  await expect(page.getByRole('button', { name: 'Avanti', exact: true })).toBeInViewport({ ratio: 1 });
});

test('al massimo tre lavori; il tagliando può ancora sostituire ciò che comprende', async ({ page }) => {
  await api(page);
  await finoAgliInterventi(page);
  for (const nome of ['Batteria', 'Filtro aria', 'Filtro abitacolo']) await scheda(page, nome).click();
  await expect(page.locator('.interventi-scelti')).toContainText('3 di 3 · massimo raggiunto');
  await expect(scheda(page, 'Frizione')).toHaveAttribute('aria-disabled', 'true');
  await scheda(page, 'Tagliando completo').click();
  await expect(page.locator('.interventi-scelti')).toContainText('2 di 3');
});

test('"altro intervento" sta da solo', async ({ page }) => {
  await api(page);
  await finoAgliInterventi(page);
  await scheda(page, 'Batteria').click();
  await scheda(page, 'Frizione').click();
  const altro = page.getByLabel("Descrivi l'intervento se non è in elenco");
  await altro.fill('Ammortizzatori');
  await expect(scheda(page, 'Batteria')).toHaveAttribute('aria-pressed', 'false');
  await expect(page.locator('.interventi-scelti')).toContainText('Scegli fino a 3 lavori');
  await scheda(page, 'Frizione').click();
  await expect(altro).toHaveValue('');
});

test('cambiando auto si toglie il lavoro non previsto e restano gli altri', async ({ page }) => {
  await api(page);
  await finoAgliInterventi(page);
  await scheda(page, 'Batteria').click();
  await scheda(page, 'Frizione').click();
  for (let n = 0; n < 3; n += 1) await page.getByRole('button', { name: 'Indietro', exact: true }).click();
  await domanda(page, 'Di che marca è la tua auto?');
  await page.getByPlaceholder('Cerca marca…').fill('Toyota');
  await expect(page.getByRole('option', { name: 'Toyota' })).toHaveAttribute('aria-selected', 'true');
  await avanti(page);
  await domanda(page, 'Quale Toyota guidi?');
  await avanti(page);
  await avanti(page); // anno
  await domanda(page, 'Che intervento devi fare?');
  await expect(scheda(page, 'Batteria')).toHaveAttribute('aria-pressed', 'true');
  await expect(scheda(page, 'Frizione')).toHaveCount(0);
  await expect(page.locator('.interventi-scelti')).toContainText('1 di 3');
});
