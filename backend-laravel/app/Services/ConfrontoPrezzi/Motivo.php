<?php

namespace App\Services\ConfrontoPrezzi;

/**
 * Elenco fisso dei motivi (issue #7): perché un valore nuovo è diverso da quello di oggi,
 * oppure perché un valore nuovo non c'è. Il foglio Legenda dell'Excel è generato da qui.
 */
enum Motivo: string
{
    // differenza
    case InLinea = 'in linea';
    case FontePiuRecente = 'fonte più recente';
    case CampioneControIpotesi = 'fonte misurata contro una nostra ipotesi';
    case RilevatoControStima = 'prezzo rilevato contro una stima statistica';
    case NazionaleControZona = 'dato nazionale contro ipotesi per zona';
    case MotoreControIpotesi = 'tempo per motore contro ipotesi generica';
    case AltroTempario = 'altro tempario per lo stesso motore';
    case Professionale = 'prezzo professionale contro prezzo al pubblico';
    case Promozione = 'prezzo in promozione';

    // mancanza
    case Account = 'fonte con account non ancora aperto';
    case Bloccata = 'fonte bloccata o vietata dalle regole del sito';
    case NessunaFontePubblica = 'nessuna fonte pubblica questo dato';
    case NessunaFonteLeggibile = 'nessuna fonte leggibile per questa voce';
    case UnSoloGruppo = 'un solo gruppo proprietario';
    case Discordanti = 'rilevazioni troppo discordanti';
    case CodiceNonTrovato = 'codice non trovato nelle fonti leggibili';
    case Vecchio = 'dato più vecchio di 3 anni';
    case Imprecisa = 'fonte non abbastanza precisa (solo per modello, non per motore)';
    case Generico = 'ricambio generico: non ha un codice da cercare';

    public function eDifferenza(): bool
    {
        return in_array($this, [self::InLinea, self::FontePiuRecente, self::CampioneControIpotesi, self::RilevatoControStima,
            self::NazionaleControZona, self::MotoreControIpotesi, self::AltroTempario, self::Professionale, self::Promozione], true);
    }

    public function spiegazione(): string
    {
        return match ($this) {
            self::InLinea => 'Il valore nuovo differisce meno del 5% da quello di oggi.',
            self::FontePiuRecente => 'La fonte nuova è più recente di quella usata oggi.',
            self::CampioneControIpotesi => 'Oggi il valore è una nostra ipotesi; quello nuovo viene da un\'indagine o da fonti pubblicate.',
            self::RilevatoControStima => 'Oggi il prezzo è stimato dai pezzi simili (o da un solo negozio); quello nuovo viene da negozi di almeno 2 gruppi diversi.',
            self::NazionaleControZona => 'La fonte dà una media nazionale; la nostra ipotesi è per zona (nord, centro, sud). Il valore nuovo è lo stesso in tutte le regioni.',
            self::MotoreControIpotesi => 'Oggi le ore sono un\'ipotesi uguale per tutte le auto; quelle nuove vengono da un tempario per questo motore.',
            self::AltroTempario => 'Oggi le ore vengono già da un tempario; la fonte nuova ne dà un altro per lo stesso motore.',
            self::Professionale => 'Almeno un prezzo è riservato alle officine: di solito più basso di quello al pubblico.',
            self::Promozione => 'Almeno un prezzo era in promozione: può essere più basso del normale.',
            self::Account => 'Ci sarebbe una fonte ufficiale, ma serve un account che va aperto dal PM (il nome è nel dettaglio).',
            self::Bloccata => 'L\'unica fonte trovata blocca o vieta la lettura automatica: non è stata letta.',
            self::NessunaFontePubblica => 'Nessuna fonte, gratuita o a pagamento, pubblica questo dato (per esempio il ricarico delle officine sui ricambi).',
            self::NessunaFonteLeggibile => 'Nessuna fonte leggibile ha dato un valore per questa voce.',
            self::UnSoloGruppo => 'I prezzi trovati vengono da negozi dello stesso gruppo proprietario: contano come una fonte sola, ne servono almeno 2.',
            self::Discordanti => 'C\'erano almeno 2 gruppi, ma dopo aver tolto i prezzi oltre il 50% dalla mediana ne resta uno solo.',
            self::CodiceNonTrovato => 'Il codice del ricambio non compare nelle fonti leggibili senza account.',
            self::Vecchio => 'Le uniche rilevazioni sono di più di 3 anni fa: non valgono come valore nuovo.',
            self::Imprecisa => 'La fonte dà il tempo per il modello, non per il motore: serve solo come controllo.',
            self::Generico => 'Il prezzo è un segnaposto di categoria (per esempio «pastiglie equivalenti»): diventa verificabile solo quando il componente avrà un codice preciso per quell\'auto.',
        };
    }
}
