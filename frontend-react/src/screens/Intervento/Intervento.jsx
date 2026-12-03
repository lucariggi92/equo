import { useState } from 'react';
import Domanda from '../../components/Domanda/Domanda.jsx';
import SearchBar from '../../components/SearchBar/SearchBar.jsx';
import ListRow from '../../components/ListRow/ListRow.jsx';
import StatoCaricamento from '../../components/StatoCaricamento/StatoCaricamento.jsx';
import { aggiungi, compresoIn, elencoNomi, LAVORI_MASSIMI } from '../../lib/lavori.js';
import '../Welcome/Welcome.css';
import './Intervento.css';

// Un solo elenco con pacchetti e pezzi singoli (decisione D1); per la versione scelta non compaiono
// gli interventi non previsti (es. frizione con il cambio automatico). Se manca, si descrive a parole.
// Si scelgono da 1 a 3 lavori (N1): un lavoro già compreso in un altro è spento, con il motivo scritto. La ricerca resta fissa in alto, scorre solo l'elenco.
export default function Intervento({ interventi, errore, onRiprova, nonPrevisti = [], variante, lavori, altro, onLavori, onAltro, onNext, onBack }) {
  const [q, setQ] = useState('');
  const [alfabetico, setAlfabetico] = useState(false);
  const previsti = (interventi || []).filter((i) => !nonPrevisti.includes(i.id));
  const trovati = previsti.filter((i) => `${i.nome} ${i.descrizione || ''}`.toLowerCase().includes(q.toLowerCase()));
  const list = alfabetico ? [...trovati].sort((a, b) => a.nome.localeCompare(b.nome, 'it')) : trovati;
  const [tolti, setTolti] = useState(null); // avviso: lavori tolti perché compresi in quello appena scelto
  const altroValido = altro.trim().length >= 3;
  const pieno = lavori.length >= LAVORI_MASSIMI;

  function tocca(i) {
    setTolti(null);
    onAltro('');
    if (lavori.some((l) => l.id === i.id)) {
      onLavori(lavori.filter((l) => l.id !== i.id));
      return;
    }
    const r = aggiungi(variante, lavori, i);
    if (r.tolti.length) setTolti(`${elencoNomi(r.tolti.map((l) => l.nome))}: già compreso in ${i.nome}, quindi non serve più.`);
    onLavori(r.lavori);
  }

  return (
    <Domanda
      titolo="Che intervento devi fare?"
      fisso={(
        <>
          <SearchBar value={q} onChange={setQ} placeholder="Cerca intervento…" />
          <p className="interventi-scelti" aria-live="polite">
            {lavori.length === 0
              ? `Scegli fino a ${LAVORI_MASSIMI} lavori`
              : <><strong className="numeric">{lavori.length} di {LAVORI_MASSIMI}</strong>{pieno ? ' · massimo raggiunto' : ''}</>}
            {tolti && <span className="interventi-tolti">{tolti}</span>}
          </p>
        </>
      )}
      onBack={onBack}
      onNext={onNext}
      avantiDisabilitato={lavori.length === 0 && !altroValido}
    >
      {!interventi && <StatoCaricamento errore={errore} onRiprova={onRiprova} />}
      {interventi && (
        <div className="interventi-testa">
          <span className="interventi-conta">
            {q.trim() ? `Trovati (${list.length})` : `Interventi (${list.length})`}
          </span>
          <button
            type="button"
            className={`interventi-ordine${alfabetico ? ' is-attivo' : ''}`}
            aria-pressed={alfabetico}
            onClick={() => setAlfabetico((a) => !a)}
          >
            A-Z
          </button>
        </div>
      )}
      {list.length > 0 && (
        <div className="lista-schede">
          {list.map((i) => {
            const scelto = lavori.some((l) => l.id === i.id);
            const dentro = scelto ? null : compresoIn(variante, i, lavori);
            const troppi = !scelto && aggiungi(variante, lavori, i).lavori.length > LAVORI_MASSIMI;
            return (
              <ListRow
                key={i.id}
                scheda
                multipla
                label={i.nome}
                sub={dentro ? `già compreso in: ${dentro.nome}` : i.descrizione}
                selected={scelto}
                spenta={Boolean(dentro) || troppi}
                onClick={() => tocca(i)}
              />
            );
          })}
        </div>
      )}
      {interventi && q.trim() && list.length === 0 && <p className="muted interventi-nessuno">Nessun intervento per "{q.trim()}".</p>}

      {/* non è in elenco: lo si descrive a parole */}
      <section className="interventi-aiuto" aria-labelledby="interventi-aiuto-titolo">
        <div className="interventi-aiuto-testa">
          <span className="interventi-aiuto-icona" aria-hidden="true">?</span>
          <div>
            <h2 id="interventi-aiuto-titolo" className="interventi-aiuto-titolo">Non trovi l'intervento?</h2>
            <p className="interventi-aiuto-testo">Descrivilo con parole tue: registriamo la richiesta.</p>
          </div>
        </div>
        <textarea
          className="note-input"
          value={altro}
          maxLength={120}
          onChange={(e) => { onAltro(e.target.value); if (e.target.value) { onLavori([]); setTolti(null); } }}
          placeholder="Es. sostituzione ammortizzatori"
          aria-label="Descrivi l'intervento se non è in elenco"
        />
        {altro && !altroValido && <p className="muted">Scrivi almeno 3 caratteri.</p>}
      </section>
    </Domanda>
  );
}
