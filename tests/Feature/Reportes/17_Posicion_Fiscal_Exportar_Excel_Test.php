<?php

namespace Tests\Feature\Reportes;

use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\EscenariosPosicionFiscalPv;
use Tests\EmpresaTestCase;

/**
 * Misión iva-posicion-fiscal-pv — CA8 y la parte de Excel de CA12: `GET api/reportes/posicion-fiscal/exportar`
 * baja un libro de Excel con los mismos parámetros que la pantalla (rango, moneda y punto de venta) y
 * una hoja por concepto de IVA con el detalle de cada comprobante.
 *
 * Hoy la ruta no existe (404). El archivo se abre de verdad con PhpSpreadsheet (`IOFactory::load`), no
 * con `Excel::fake()`: lo que se mide es lo que el contador va a ver en las celdas.
 *
 * Los renglones se buscan por su rótulo y las columnas por el nombre de su encabezado (los de §2.7 del
 * plan), no por posición, para que el test no dependa del orden exacto de las columnas.
 *
 * Escenario de junio de 2031 (ver `sembrar_escenario_pv_junio()`): PV 3 vende 12100 (IVA 2100), PV 7
 * vende 2420 (IVA 420) con una NC de 605 (IVA 105), compra con IVA 630 y percepción 50, retención 30.
 *
 * @group reportes
 * @group iva-posicion-fiscal-pv
 */
class Posicion_Fiscal_Exportar_Excel_Test extends EmpresaTestCase
{
    use EscenariosPosicionFiscalPv;

    /** Tolerancia para comparar importes. */
    const DELTA = 0.01;

    /** Hojas del libro, en este orden. */
    const HOJAS = ['Resumen', 'IVA débito', 'NC emitidas', 'IVA crédito', 'Percepciones IVA', 'Retenciones IVA'];

    /** Rango del escenario. */
    const JUNIO = ['desde' => '2031-06-01', 'hasta' => '2031-06-30'];

    /**
     * CA8 — Con `punto_venta=7`: 200 con adjunto `posicion-fiscal_2031-06-01_2031-06-30.xlsx`, seis hojas
     * en orden, Resumen con Consolidado, `0007 — CUIT 20-11111111-2` y los importes 420/105/630/50/30/315,
     * hoja IVA débito con una sola fila (comprobante `0007-…`, CAE, cliente y total) y su fila Total = 420,
     * y cada una de las hojas 3 a 6 suma su renglón del Resumen. Hoy: 404.
     *
     * @test
     */
    public function test_excel_con_punto_de_venta()
    {
        $this->sembrar_escenario_pv_junio();

        $respuesta = $this->get('api/reportes/posicion-fiscal/exportar?'.http_build_query(self::JUNIO + [
            'moneda'      => 'consolidado',
            'punto_venta' => 7,
            'cuit'        => $this->cuit_pv,
        ]));

        $libro = $this->abrir_libro($respuesta);

        $this->assertStringContainsString(
            'posicion-fiscal_2031-06-01_2031-06-30.xlsx',
            (string) $respuesta->headers->get('Content-Disposition'),
            'El archivo se baja con el nombre posicion-fiscal_<desde>_<hasta>.xlsx'
        );

        $this->assertSame(self::HOJAS, $libro->getSheetNames(), 'Las seis hojas, en este orden.');

        // --- Resumen ---
        $resumen = $this->filas($libro, 'Resumen');
        $this->assertStringContainsString('Consolidado', $this->valor_de_rotulo($resumen, 'Moneda'));
        $this->assertStringContainsString('0007 — CUIT 20-11111111-2', $this->valor_de_rotulo($resumen, 'Punto de venta'));
        $this->assertEqualsWithDelta(420, $this->importe_de_rotulo($resumen, 'IVA débito'), self::DELTA);
        $this->assertEqualsWithDelta(105, $this->importe_de_rotulo($resumen, 'IVA de notas de crédito emitidas'), self::DELTA);
        $this->assertEqualsWithDelta(630, $this->importe_de_rotulo($resumen, 'IVA crédito'), self::DELTA);
        $this->assertEqualsWithDelta(50, $this->importe_de_rotulo($resumen, 'Percepciones de IVA sufridas'), self::DELTA);
        $this->assertEqualsWithDelta(30, $this->importe_de_rotulo($resumen, 'Retenciones de IVA sufridas'), self::DELTA);
        $this->assertEqualsWithDelta(315, $this->importe_de_rotulo($resumen, 'IVA débito neto del punto de venta'), self::DELTA);
        $this->assertFalse($this->hay_celda($resumen, 'Por punto de venta'), 'Con un punto de venta elegido no aparece la tabla por punto de venta.');

        // --- IVA débito: una fila de datos con el comprobante del PV 7 ---
        $debito = $this->filas($libro, 'IVA débito');
        $datos = $this->filas_de_datos($debito);
        $this->assertCount(1, $datos, 'Sólo la factura del PV 7.');
        $this->assertStringStartsWith('0007-', (string) $this->celda($debito, $datos[0], 'Comprobante'));
        $this->assertNotEmpty($this->celda($debito, $datos[0], 'CAE'));
        $this->assertSame('Consumidor final', $this->celda($debito, $datos[0], 'Cliente'));
        $this->assertEqualsWithDelta(2420, (float) $this->celda($debito, $datos[0], 'Total'), self::DELTA);
        $this->assertEqualsWithDelta(420, $this->total_de_columna($debito, 'IVA'), self::DELTA, 'La fila Total de la hoja = el renglón del Resumen.');

        // --- Hojas 3 a 6: cada una suma su renglón del Resumen ---
        $this->assertEqualsWithDelta(105, $this->total_de_columna($this->filas($libro, 'NC emitidas'), 'IVA'), self::DELTA);
        $this->assertEqualsWithDelta(630, $this->total_de_columna($this->filas($libro, 'IVA crédito'), 'IVA'), self::DELTA);
        $this->assertEqualsWithDelta(50, $this->total_de_columna($this->filas($libro, 'Percepciones IVA'), 'Percepción IVA'), self::DELTA);
        $this->assertEqualsWithDelta(30, $this->total_de_columna($this->filas($libro, 'Retenciones IVA'), 'Importe'), self::DELTA);
    }

    /**
     * CA8 — Sin `punto_venta` (Todos) la hoja IVA débito trae las dos facturas y su Total de IVA es 2520.
     *
     * @test
     */
    public function test_excel_todos()
    {
        $this->sembrar_escenario_pv_junio();

        $respuesta = $this->get('api/reportes/posicion-fiscal/exportar?'.http_build_query(self::JUNIO + ['moneda' => 'consolidado']));

        $libro = $this->abrir_libro($respuesta);

        $resumen = $this->filas($libro, 'Resumen');
        $this->assertStringContainsString('Todos', $this->valor_de_rotulo($resumen, 'Punto de venta'));

        $debito = $this->filas($libro, 'IVA débito');
        $this->assertCount(2, $this->filas_de_datos($debito), 'Las facturas de los dos puntos de venta.');
        $this->assertEqualsWithDelta(2520, $this->total_de_columna($debito, 'IVA'), self::DELTA);
        $this->assertEqualsWithDelta(2520, $this->importe_de_rotulo($resumen, 'IVA débito'), self::DELTA);
        $this->assertEqualsWithDelta(1705, $this->importe_de_rotulo($resumen, 'Saldo a pagar'), self::DELTA);
    }

    /**
     * CA8 — Un rango de 400 días da 422 JSON con mensaje (tope de 366 días). Hoy: 404.
     *
     * @test
     */
    public function test_rango_largo_da_422()
    {
        $respuesta = $this->getJson('api/reportes/posicion-fiscal/exportar?'.http_build_query([
            'desde' => '2031-01-01',
            'hasta' => '2032-02-04',
        ]));

        $this->assertSame(422, $respuesta->getStatusCode(), 'Un rango de más de 366 días no se exporta. Cuerpo: '.substr($respuesta->getContent(), 0, 300));
        $this->assertNotEmpty($respuesta->json('message'), 'El 422 explica el motivo en castellano.');
    }

    /**
     * CA12 — Con "Todos" el Resumen trae Total facturado 14520, Total de notas de crédito 605 y
     * Facturado neto 13915; la tabla "Por punto de venta" tiene dos filas (PV 3: 1 comprobante, 12100,
     * IVA 2100, NC 0, neto 12100; PV 7: 1 comprobante, 2420, IVA 420, NC 605, neto 1815); la hoja IVA
     * débito suma Total 14520 y la de NC emitidas 605. Con `punto_venta=7` la tabla no aparece.
     *
     * @test
     */
    public function test_resumen_por_punto_de_venta_con_todos()
    {
        $this->sembrar_escenario_pv_junio();

        $libro = $this->abrir_libro($this->get('api/reportes/posicion-fiscal/exportar?'.http_build_query(self::JUNIO + ['moneda' => 'consolidado'])));

        $resumen = $this->filas($libro, 'Resumen');
        $this->assertEqualsWithDelta(14520, $this->importe_de_rotulo($resumen, 'Total facturado'), self::DELTA);
        $this->assertEqualsWithDelta(605, $this->importe_de_rotulo($resumen, 'Total de notas de crédito emitidas'), self::DELTA);
        $this->assertEqualsWithDelta(13915, $this->importe_de_rotulo($resumen, 'Facturado neto'), self::DELTA);

        $this->assertTrue($this->hay_celda($resumen, 'Por punto de venta'), 'Con Todos el Resumen trae la tabla por punto de venta.');

        // Encabezado de la tabla: la fila que tiene a la vez "CUIT" y "Comprobantes".
        $encabezado = null;
        foreach ($resumen as $indice => $fila) {
            if (in_array('CUIT', $fila, true) && in_array('Comprobantes', $fila, true)) {
                $encabezado = $indice;
            }
        }
        $this->assertNotNull($encabezado, 'Falta el encabezado de la tabla por punto de venta (CUIT, Punto de venta, Comprobantes, ...).');

        $filas_pv = [];
        for ($i = $encabezado + 1; $i < count($resumen); $i++) {
            $punto = $this->celda($resumen, $i, 'Punto de venta');
            if ($punto === null || $punto === '' || !preg_match('/\d/', (string) $punto)) {
                break;
            }
            $filas_pv[(int) preg_replace('/\D/', '', (string) $punto)] = [
                'comprobantes' => (float) $this->celda($resumen, $i, 'Comprobantes'),
                'facturado'    => (float) $this->celda($resumen, $i, 'Total facturado'),
                'iva'          => (float) $this->celda($resumen, $i, 'IVA débito'),
                'nc'           => (float) $this->celda($resumen, $i, 'Notas de crédito'),
                'neto'         => (float) $this->celda($resumen, $i, 'Facturado neto'),
            ];
        }

        $this->assertCount(2, $filas_pv, 'Una fila por punto de venta (3 y 7).');
        $this->assertEqualsWithDelta(1, $filas_pv[3]['comprobantes'], self::DELTA);
        $this->assertEqualsWithDelta(12100, $filas_pv[3]['facturado'], self::DELTA);
        $this->assertEqualsWithDelta(2100, $filas_pv[3]['iva'], self::DELTA);
        $this->assertEqualsWithDelta(0, $filas_pv[3]['nc'], self::DELTA);
        $this->assertEqualsWithDelta(12100, $filas_pv[3]['neto'], self::DELTA);
        $this->assertEqualsWithDelta(1, $filas_pv[7]['comprobantes'], self::DELTA);
        $this->assertEqualsWithDelta(2420, $filas_pv[7]['facturado'], self::DELTA);
        $this->assertEqualsWithDelta(420, $filas_pv[7]['iva'], self::DELTA);
        $this->assertEqualsWithDelta(605, $filas_pv[7]['nc'], self::DELTA);
        $this->assertEqualsWithDelta(1815, $filas_pv[7]['neto'], self::DELTA);

        $this->assertEqualsWithDelta(14520, $this->total_de_columna($this->filas($libro, 'IVA débito'), 'Total'), self::DELTA, 'La hoja IVA débito suma el total facturado.');
        $this->assertEqualsWithDelta(605, $this->total_de_columna($this->filas($libro, 'NC emitidas'), 'Total'), self::DELTA, 'La hoja NC emitidas suma el total de notas de crédito.');
    }

    // =========================================================================================
    // Lectura del libro
    // =========================================================================================

    /**
     * Exige un 200 con archivo adjunto y abre el .xlsx de verdad con PhpSpreadsheet.
     *
     * @param  \Illuminate\Testing\TestResponse $respuesta
     * @return \PhpOffice\PhpSpreadsheet\Spreadsheet
     */
    protected function abrir_libro($respuesta)
    {
        $this->assertSame(200, $respuesta->getStatusCode(), 'GET api/reportes/posicion-fiscal/exportar tiene que existir y responder 200. Cuerpo: '.substr((string) $respuesta->getContent(), 0, 300));
        $this->assertInstanceOf(BinaryFileResponse::class, $respuesta->baseResponse, 'El Excel se baja como archivo adjunto.');

        return IOFactory::load($respuesta->baseResponse->getFile()->getPathname());
    }

    /**
     * Filas de una hoja como matriz de valores calculados (sin formato), indexada desde 0.
     *
     * @param  \PhpOffice\PhpSpreadsheet\Spreadsheet $libro
     * @param  string $hoja
     * @return array<int,array<int,mixed>>
     */
    protected function filas($libro, $hoja)
    {
        $this->assertContains($hoja, $libro->getSheetNames(), 'Falta la hoja "'.$hoja.'".');

        return $libro->getSheetByName($hoja)->toArray(null, true, false, false);
    }

    /**
     * true si alguna celda de las filas vale exactamente `$texto`.
     *
     * @param  array $filas
     * @param  string $texto
     * @return bool
     */
    protected function hay_celda($filas, $texto)
    {
        foreach ($filas as $fila) {
            if (in_array($texto, $fila, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Texto de la celda que sigue al rótulo (primera celda de la fila) en una tabla `Rótulo | Valor`.
     *
     * @param  array $filas
     * @param  string $rotulo
     * @return string
     */
    protected function valor_de_rotulo($filas, $rotulo)
    {
        foreach ($filas as $fila) {
            if (isset($fila[0]) && trim((string) $fila[0]) === $rotulo) {
                return (string) (isset($fila[1]) ? $fila[1] : '');
            }
        }

        $this->fail('El Resumen no tiene el renglón "'.$rotulo.'".');
    }

    /**
     * Importe (número) del renglón `$rotulo` del Resumen. Las celdas son números, nunca texto.
     *
     * @param  array $filas
     * @param  string $rotulo
     * @return float
     */
    protected function importe_de_rotulo($filas, $rotulo)
    {
        foreach ($filas as $fila) {
            if (isset($fila[0]) && trim((string) $fila[0]) === $rotulo) {
                $this->assertTrue(is_int($fila[1]) || is_float($fila[1]), 'El importe de "'.$rotulo.'" tiene que ser un número, no texto. Vino: '.var_export($fila[1], true));

                return (float) $fila[1];
            }
        }

        $this->fail('El Resumen no tiene el renglón "'.$rotulo.'".');
    }

    /**
     * Índice de la fila de encabezado de una hoja de detalle: la primera que no está vacía y tiene
     * varias columnas con texto (las hojas pueden arrancar con un título o con los parámetros).
     *
     * @param  array $filas
     * @return int
     */
    protected function fila_de_encabezado($filas)
    {
        foreach ($filas as $indice => $fila) {
            $con_texto = 0;
            foreach ($fila as $celda) {
                if (is_string($celda) && trim($celda) !== '') {
                    $con_texto++;
                }
            }
            if ($con_texto >= 4) {
                return $indice;
            }
        }

        $this->fail('La hoja no tiene una fila de encabezado de columnas.');
    }

    /**
     * Índices de las filas de datos de una hoja de detalle: las que están entre el encabezado y la
     * fila "Total", sin las vacías.
     *
     * @param  array $filas
     * @return array<int,int>
     */
    protected function filas_de_datos($filas)
    {
        $datos = [];

        for ($i = $this->fila_de_encabezado($filas) + 1; $i < count($filas); $i++) {
            $primera = isset($filas[$i][0]) ? trim((string) $filas[$i][0]) : '';
            if ($primera === 'Total') {
                break;
            }
            if ($primera !== '') {
                $datos[] = $i;
            }
        }

        return $datos;
    }

    /**
     * Valor de una celda de una fila, buscando la columna por el nombre de su encabezado.
     *
     * @param  array $filas
     * @param  int $fila Índice de la fila.
     * @param  string $columna Nombre del encabezado.
     * @return mixed
     */
    protected function celda($filas, $fila, $columna)
    {
        $encabezado = $this->encabezado_para($filas, $fila);
        $indice = array_search($columna, $encabezado, true);

        $this->assertNotFalse($indice, 'No existe la columna "'.$columna.'". Encabezado: '.implode(' | ', $encabezado));

        return isset($filas[$fila][$indice]) ? $filas[$fila][$indice] : null;
    }

    /**
     * Encabezado que corresponde a una fila: el último que tiene arriba (en el Resumen hay varias
     * tablas con encabezados distintos; en las demás hojas, uno solo).
     *
     * @param  array $filas
     * @param  int $fila
     * @return array<int,string>
     */
    protected function encabezado_para($filas, $fila)
    {
        $encontrado = null;

        for ($i = 0; $i < $fila; $i++) {
            $con_texto = 0;
            foreach ($filas[$i] as $celda) {
                if (is_string($celda) && trim($celda) !== '') {
                    $con_texto++;
                }
            }
            if ($con_texto >= 4) {
                $encontrado = $i;
            }
        }

        $this->assertNotNull($encontrado, 'No hay encabezado de columnas arriba de la fila '.$fila.'.');

        return array_map(function ($celda) {
            return is_string($celda) ? trim($celda) : $celda;
        }, $filas[$encontrado]);
    }

    /**
     * Valor de la columna `$columna` en la fila "Total" de una hoja de detalle.
     *
     * @param  array $filas
     * @param  string $columna Nombre del encabezado.
     * @return float
     */
    protected function total_de_columna($filas, $columna)
    {
        $encabezado = array_map(function ($celda) {
            return is_string($celda) ? trim($celda) : $celda;
        }, $filas[$this->fila_de_encabezado($filas)]);

        $indice = array_search($columna, $encabezado, true);
        $this->assertNotFalse($indice, 'No existe la columna "'.$columna.'". Encabezado: '.implode(' | ', $encabezado));

        foreach ($filas as $fila) {
            if (isset($fila[0]) && trim((string) $fila[0]) === 'Total') {
                $this->assertTrue(is_int($fila[$indice]) || is_float($fila[$indice]), 'El total de "'.$columna.'" tiene que ser un número. Vino: '.var_export($fila[$indice], true));

                return (float) $fila[$indice];
            }
        }

        $this->fail('La hoja no tiene una fila "Total".');
    }
}
