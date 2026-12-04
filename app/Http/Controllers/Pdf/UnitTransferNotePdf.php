<?php

namespace App\Http\Controllers\Pdf;

use fpdf;
require(__DIR__.'/../CommonLaravel/fpdf/fpdf.php');

/**
 * PDF de los remitos de una transferencia entre unidades (mision transferencias-entre-unidades, c2): dibuja lo que arma
 * `UnitTransferNoteData` (titulo con el numero, origen y destino, renglones con lote y vencimiento y la firma de quien
 * entrego y de quien recibio). Termina en `Output(); exit;` como el resto de los PDF del sistema.
 */
class UnitTransferNotePdf extends fpdf
{
    /** @var array Datos del remito (`UnitTransferNoteData::build`). */
    protected $note;

    /** @var bool true si es el remito de recepcion (suma recibido, diferencia y destino). */
    protected $es_recepcion;

    /**
     * Arma y envia el PDF.
     *
     * @param array $note  Datos del remito.
     * @param bool $es_recepcion
     */
    public function __construct($note, $es_recepcion)
    {
        parent::__construct();

        $this->SetAutoPageBreak(true, 20);

        $this->note = $note;
        $this->es_recepcion = $es_recepcion;

        $this->AddPage();
        $this->cabecera();
        $this->renglones();
        $this->notas();
        $this->firmas();

        $this->Output();
        exit;
    }

    /**
     * Texto en latin1 (fpdf no maneja UTF-8).
     *
     * @param string $texto
     * @return string
     */
    protected function t($texto)
    {
        return utf8_decode((string) $texto);
    }

    /**
     * Titulo, fecha, origen y destino.
     *
     * @return void
     */
    protected function cabecera()
    {
        $this->SetFont('Arial', 'B', 16);
        $this->Cell(0, 10, $this->t($this->note['title']), 0, 1, 'L');

        $this->SetFont('Arial', '', 11);
        $this->Cell(0, 7, $this->t('Fecha: '.$this->note['date']), 0, 1, 'L');
        $this->Cell(0, 7, $this->t('Origen: '.$this->note['from']), 0, 1, 'L');
        $this->Cell(0, 7, $this->t('Destino: '.$this->note['to']), 0, 1, 'L');
        $this->Ln(4);
    }

    /**
     * Tabla de renglones.
     *
     * @return void
     */
    protected function renglones()
    {
        $columnas = $this->es_recepcion
            ? ['Articulo' => 60, 'Lote' => 22, 'Vence' => 24, 'Enviado' => 20, 'Recibido' => 20, 'Dif.' => 14, 'Destino' => 30]
            : ['Articulo' => 100, 'Lote' => 30, 'Vence' => 30, 'Enviado' => 30];

        $this->SetFont('Arial', 'B', 10);

        foreach ($columnas as $titulo => $ancho) {
            $this->Cell($ancho, 7, $this->t($titulo), 1, 0, 'C');
        }

        $this->Ln();
        $this->SetFont('Arial', '', 10);

        foreach ($this->note['lines'] as $renglon) {

            $this->Cell($columnas['Articulo'], 7, $this->t($renglon['article']), 1, 0, 'L');
            $this->Cell($columnas['Lote'], 7, $this->t($renglon['lot']), 1, 0, 'C');
            $this->Cell($columnas['Vence'], 7, $this->t($renglon['expires']), 1, 0, 'C');
            $this->Cell($columnas['Enviado'], 7, $this->t($renglon['sent']), 1, $this->es_recepcion ? 0 : 1, 'R');

            if ($this->es_recepcion) {
                $this->Cell($columnas['Recibido'], 7, $this->t($renglon['received']), 1, 0, 'R');
                $this->Cell($columnas['Dif.'], 7, $this->t($renglon['difference']), 1, 0, 'R');
                $this->Cell($columnas['Destino'], 7, $this->t($renglon['destination']), 1, 1, 'L');
            }
        }

        $this->Ln(4);
    }

    /**
     * Observaciones del remito.
     *
     * @return void
     */
    protected function notas()
    {
        if ($this->note['notes'] === '') {
            return;
        }

        $this->SetFont('Arial', 'B', 10);
        $this->Cell(0, 7, 'Observaciones', 0, 1, 'L');
        $this->SetFont('Arial', '', 10);
        $this->MultiCell(0, 6, $this->t($this->note['notes']));
    }

    /**
     * Pie con "Entrego" y "Recibio".
     *
     * @return void
     */
    protected function firmas()
    {
        $this->Ln(25);
        $this->SetFont('Arial', '', 10);
        $this->Cell(90, 7, 'Entrego: ____________________', 0, 0, 'L');
        $this->Cell(90, 7, 'Recibio: ____________________', 0, 1, 'L');
    }
}
