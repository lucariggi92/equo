import './ListRow.css';

// Una voce da scegliere in un elenco.
// scheda: voce a scheda separata con il pallino di selezione a sinistra e la freccia sempre a destra
// multipla: se ne possono scegliere più di una (quadratino con la spunta, niente freccia)
// spenta: non si può scegliere; resta leggibile anche con il lettore di schermo
// (senza: riga semplice, con la spunta al posto della freccia quando è scelta).
export default function ListRow({ label, sub, selected, onClick, scheda = false, multipla = false, spenta = false }) {
  const spunta = selected && !scheda;
  return (
    <button
      type="button"
      onClick={spenta ? undefined : onClick}
      aria-disabled={spenta || undefined}
      aria-pressed={Boolean(selected)}
      className={`row${scheda ? ' row-scheda' : ''}${multipla ? ' row-multipla' : ''}${selected ? ' row-selected' : ''}${spenta ? ' row-spenta' : ''}`}
    >
      {scheda && <span className="row-radio" aria-hidden="true" />}
      <span className="row-main">
        <span className="row-label">{label}</span>
        {sub && <span className="row-sub">{sub}</span>}
      </span>
      {/* freccia, oppure la spunta se la voce è quella scelta */}
      {!multipla && <span className="row-arrow" aria-hidden="true">
        <svg width={spunta ? 16 : 20} height={spunta ? 16 : 20} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={spunta ? 3 : 2} strokeLinecap="round" strokeLinejoin="round">
          <path d={spunta ? 'M5 12l5 5 9-10' : 'M9 6l6 6-6 6'} />
        </svg>
      </span>}
    </button>
  );
}
