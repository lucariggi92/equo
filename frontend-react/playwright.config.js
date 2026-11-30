import { defineConfig, devices } from '@playwright/test';

// Test del sito nel browser (task F7): percorsi completi come li farebbe un utente.
// L'API non serve: le sue risposte sono in tests/dati (copiate dall'API vera) e le restituisce il test stesso.
// Il browser è Edge, già presente su Windows; altrove: npx playwright install chromium, poi EQUO_BROWSER=chromium.
const browser = process.env.EQUO_BROWSER || 'msedge';

export default defineConfig({
  testDir: 'tests',
  // tempi larghi: un percorso completo passa da 10 schermate e dall'attesa minima di 3 secondi della verifica
  timeout: 90_000,
  expect: { timeout: 10_000 },
  fullyParallel: true,
  workers: 2,
  reporter: [['list']],
  use: {
    baseURL: 'http://127.0.0.1:5174',
    ...(browser === 'chromium' ? {} : { channel: browser }),
    // senza finestra, con l'accelerazione grafica Edge disegna circa 8 fotogrammi al secondo e ogni clic aspetta;
    // senza, circa 50 (misurato il 30/11/2026): i test passano da minuti a secondi
    launchOptions: { args: ['--disable-gpu'] },
    // niente traccia: registrare ogni azione rallentava i test di molte volte; per un errore: --trace on
    trace: 'off',
  },
  projects: [
    { name: 'computer', use: { viewport: { width: 1280, height: 800 } } },
    // telefono piccolo (iPhone SE di prima generazione): la misura più stretta da reggere
    { name: 'telefono', use: { ...devices['iPhone SE'], defaultBrowserType: 'chromium' } },
  ],
  webServer: {
    // si prova il sito compilato, come andrà online (e si apre in un attimo, il server di sviluppo no), in una cartella
    // a parte e su una porta diversa da quella di sviluppo (5173): i test girano anche con il sito già aperto.
    // L'indirizzo dell'API non esiste: una chiamata non prevista dal test fallisce invece di toccare dati veri.
    command: 'npx vite build --outDir dist-test --emptyOutDir && npx vite preview --outDir dist-test --port 5174 --strictPort --host 127.0.0.1',
    url: 'http://127.0.0.1:5174',
    timeout: 300_000, // la compilazione può richiedere un minuto
    reuseExistingServer: false,
    env: { VITE_API_URL: 'http://api.finta.test/api' },
  },
});
