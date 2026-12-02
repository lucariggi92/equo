<?php

namespace App\Services\ConfrontoPrezzi;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Scrive i fogli del confronto (issue #7) in un file Excel: intestazione bloccata e con filtri,
 * colonne larghe quanto serve, numeri formattati, differenze grandi colorate.
 */
final class ReportExcel
{
    private const BLU = '1D4ED8';

    private const ROSSO = 'FEE2E2';

    private const GIALLO = 'FEF9C3';

    private const VERDE = 'DCFCE7';

    /** Formato per colonna; le altre restano come sono. */
    private const FORMATI = [
        'Valore oggi' => '#,##0.00',
        'Valore nuovo' => '#,##0.00',
        'Differenza' => '+#,##0.00;-#,##0.00;0.00',
        'Differenza %' => '+0.0"%";-0.0"%";0.0"%"',
        'Differenza media %' => '+0.0"%";-0.0"%";0.0"%"',
        'Stima oggi' => '#,##0.00 "€"',
        'Stima nuova' => '#,##0.00 "€"',
    ];

    private const LARGHEZZE = [
        'Motivo' => 42, 'Dettaglio' => 70, 'Spiegazione' => 110, 'Fonti' => 45, 'Usato da' => 40, 'Componente' => 28,
        'Prezzi pubblicati (IVA inclusa)' => 60, 'Motivi delle differenze' => 60, 'Motivi dei valori mancanti' => 60,
        'Note' => 50, 'URL' => 45, 'Stima completa' => 30, 'Versione' => 34, 'Come è calcolato oggi' => 34, 'Voce' => 34,
    ];

    /** @param array<string, list<array<string, mixed>>> $fogli */
    public function scrivi(array $fogli, string $percorso): void
    {
        $writer = new Writer;
        $writer->openToFile($percorso);
        $intestazione = (new Style)->setFontBold()->setFontColor(Color::WHITE)->setBackgroundColor(self::BLU)->setShouldWrapText();

        $primo = true;
        foreach ($fogli as $nome => $righe) {
            $foglio = $primo ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $primo = false;
            $foglio->setName($nome);

            $colonne = $righe === [] ? ['Nessuna riga'] : array_keys($righe[0]);
            foreach ($colonne as $i => $colonna) {
                $foglio->setColumnWidth(self::LARGHEZZE[$colonna] ?? max(12, min(30, mb_strlen($colonna) + 4)), $i + 1);
            }
            $foglio->setSheetView((new SheetView)->setFreezeRow(2));
            if ($righe !== []) {
                $foglio->setAutoFilter(new AutoFilter(0, 1, count($colonne) - 1, count($righe) + 1));
            }

            $writer->addRow(Row::fromValues($colonne, $intestazione));
            foreach ($righe as $riga) {
                $writer->addRow($this->riga($riga));
            }
        }
        $writer->close();
    }

    /** @param array<string, mixed> $riga */
    private function riga(array $riga): Row
    {
        $colore = $this->colore($riga);
        $celle = [];
        foreach ($riga as $colonna => $valore) {
            $stile = (new Style)->setCellVerticalAlignment('top');
            if (isset(self::FORMATI[$colonna]) && is_numeric($valore)) {
                $stile->setFormat(self::FORMATI[$colonna]);
            }
            if ($colore !== null && in_array($colonna, ['Valore nuovo', 'Differenza', 'Differenza %', 'Stima nuova'], true)) {
                $stile->setBackgroundColor($colore);
            }
            if (in_array($colonna, ['Dettaglio', 'Spiegazione', 'Prezzi pubblicati (IVA inclusa)', 'Motivi delle differenze', 'Motivi dei valori mancanti'], true)) {
                $stile->setShouldWrapText();
            }
            $celle[] = Cell::fromValue($valore, $stile);
        }

        return new Row($celle);
    }

    /** Rosso oltre il 20% di differenza, giallo oltre il 10%, verde se in linea. @param array<string, mixed> $riga */
    private function colore(array $riga): ?string
    {
        $percentuale = $riga['Differenza %'] ?? null;
        if (! is_numeric($percentuale)) {
            return null;
        }

        return match (true) {
            abs($percentuale) >= 20 => self::ROSSO,
            abs($percentuale) >= 10 => self::GIALLO,
            default => self::VERDE,
        };
    }
}
