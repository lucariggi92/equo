// N1: più lavori nello stesso preventivo. Regole approvate dal PM (3/12/2026); le controlla anche l'API.
export const LAVORI_MASSIMI = 3;

// "a", "a e b", "a, b e c"
export function elencoNomi(nomi) {
  return nomi.length < 2 ? nomi.join('') : `${nomi.slice(0, -1).join(', ')} e ${nomi.at(-1)}`;
}

// il lavoro è già dentro un altro, su questa versione dell'auto (lo dice l'API: lavori_compresi)
function compreso(variante, piccolo, grande) {
  return (variante?.lavori_compresi || []).some((c) => c.intervento_id === piccolo && c.compreso_in.includes(grande));
}

// il lavoro già scelto che comprende questo, se c'è
export const compresoIn = (variante, lavoro, scelti) => scelti.find((s) => compreso(variante, lavoro.id, s.id));

// aggiunge un lavoro togliendo quelli che comprende; tolti: i lavori tolti, da dire all'utente
export function aggiungi(variante, scelti, nuovo) {
  const tolti = scelti.filter((s) => compreso(variante, s.id, nuovo.id));
  return { lavori: [...scelti.filter((s) => !tolti.includes(s)), nuovo], tolti };
}

// cambiando versione restano solo i lavori previsti e non compresi in un altro già scelto
export function validiPer(variante, scelti) {
  const previsti = scelti.filter((s) => !(variante?.interventi_non_previsti || []).includes(s.id));
  return previsti.filter((s, i) => !previsti.some((a, j) => j !== i
    && compreso(variante, s.id, a.id)
    && !(compreso(variante, a.id, s.id) && i < j)));
}
