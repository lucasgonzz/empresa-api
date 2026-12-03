<?php

namespace Tests\Feature\Iva;

use App\Http\Controllers\AfipController;
use Carbon\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\EscenariosPosicionFiscalPv;
use Tests\EmpresaTestCase;

/**
 * Misión iva-posicion-fiscal-pv (CA3) — el libro IVA ventas (PDF) y los TXT para ARCA usan el mismo
 * criterio de fecha que la Posición Fiscal: la fecha fiscal del comprobante, o sea
 * `afip_fecha_emision` y, si es NULL, el día de `created_at`.
 *
 * ─── El defecto ───────────────────────────────────────────────────────────────────────────────
 *
 * Hoy conviven dos criterios: la Posición Fiscal filtra por `afip_fecha_emision` y el libro/TXT por
 * `created_at` (`AfipController::afip_tickets_del_duenio_para_txt()` y
 * `comprobantes_del_libro_iva_ventas()`). Una factura emitida el 29/4 y creada el 2/5 se declara a ARCA
 * en mayo y en el IVA del reporte en abril: el contador ve dos números distintos del mismo mes.
 *
 * ─── Cómo se prueba ───────────────────────────────────────────────────────────────────────────
 *
 * Por las rutas reales `afip-txt/{mes}/{mes}` y por `comprobantes_del_libro_iva_ventas()` (la costura
 * de `iva_ventas_pdf()`, que termina en `exit` y no se puede llamar). Abril y mayo de 2031: ningún otro
 * test siembra ahí. El rollback de `DatabaseTransactions` limpia la base; los TXT que deja la descarga
 * en `storage/app` se borran en el tearDown.
 *
 * @group iva-txt
 * @group iva-posicion-fiscal-pv
 */
class Libro_Iva_Por_Fecha_Fiscal_Test extends EmpresaTestCase
{
    use EscenariosPosicionFiscalPv;

    /** Mes del que sale la fecha de emisión. */
    const ABRIL = '2031-04';

    /** Mes en el que se creó el registro (dos días después). */
    const MAYO = '2031-05';

    /**
     * Borra los TXT que dejan las descargas en `storage/app`; lo sembrado en la base lo deshace el
     * rollback. El `finally` asegura que el rollback corra aunque falle el borrado de archivos.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        try {
            foreach ([self::ABRIL, self::MAYO] as $mes) {
                $ruta = storage_path('app/Comprobantes_'.$mes.'_a_'.$mes.'.txt');

                if (is_file($ruta)) {
                    unlink($ruta);
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * CA3 — Factura emitida el 29/4 (`afip_fecha_emision`) y creada el 2/5: el TXT de abril la
     * incluye con fecha `20310429`, el de mayo no, y el libro de abril la trae con `issued_at`
     * 2031-04-29. Hoy sale al revés (por `created_at`: mayo sí, abril no).
     *
     * @test
     */
    public function test_txt_y_libro_usan_la_fecha_de_emision()
    {
        $dueno = $this->dueno_pv();

        $venta = $this->venta_pv($dueno->id, '2031-05-02');
        $this->factura_pv($venta, 3, 210, 1210, '2031-04-29', $this->snapshot_pv(1210, 1000, 210) + [
            'created_at'  => '2031-05-02 09:00:00',
            'cbte_numero' => '90001',
        ]);

        $txt_abril = $this->contenido_del_txt(self::ABRIL);
        $txt_mayo = $this->contenido_del_txt(self::MAYO);

        $this->assertCount(1, $this->renglones_pv($txt_abril), 'El TXT de abril tiene que traer la factura emitida el 29/4.');
        $this->assertSame('20310429', substr($this->renglones_pv($txt_abril)[0], 0, 8), 'El renglón lleva la fecha de emisión (aaaammdd), no la de creación.');
        $this->assertSame([], $this->renglones_pv($txt_mayo), 'La factura emitida en abril no se declara en mayo aunque se haya creado el 2/5.');

        $libro_abril = $this->filas_del_libro(self::ABRIL);
        $libro_mayo = $this->filas_del_libro(self::MAYO);

        $this->assertCount(1, $libro_abril, 'El libro IVA de abril tiene que traer la factura emitida el 29/4.');
        $this->assertSame('2031-04-29', Carbon::parse($libro_abril[0]['issued_at'])->format('Y-m-d'), 'El libro la fecha por la emisión (issued_at).');
        $this->assertCount(0, $libro_mayo, 'El libro IVA de mayo no tiene que traer una factura emitida en abril.');
    }

    /**
     * CA3 — Un ticket sin `afip_fecha_emision` sigue saliendo por su `created_at` (12/4): sin cambio.
     *
     * Es una guarda: pasa hoy y tiene que seguir pasando cuando el criterio de fecha cambie a
     * `COALESCE(afip_fecha_emision, created_at)`.
     *
     * @test
     */
    public function test_sin_fecha_sigue_por_creacion()
    {
        $dueno = $this->dueno_pv();

        $venta = $this->venta_pv($dueno->id, '2031-04-12');
        $this->factura_pv($venta, 3, 210, 1210, '2031-04-12', $this->snapshot_pv(1210, 1000, 210) + [
            'afip_fecha_emision' => null,
            'cbte_numero'        => '90002',
        ]);

        $renglones = $this->renglones_pv($this->contenido_del_txt(self::ABRIL));
        $libro = $this->filas_del_libro(self::ABRIL);

        $this->assertCount(1, $renglones, 'Sin fecha de emisión el TXT toma la de creación.');
        $this->assertSame('20310412', substr($renglones[0], 0, 8));
        $this->assertCount(1, $libro);
        $this->assertSame('2031-04-12', Carbon::parse($libro[0]['issued_at'])->format('Y-m-d'));
        $this->assertSame([], $this->renglones_pv($this->contenido_del_txt(self::MAYO)));
    }

    /**
     * Snapshot fiscal que el libro y el TXT leen en vez de recalcular (lo declarado a ARCA al autorizar).
     *
     * @param  float $total
     * @param  float $neto
     * @param  float $iva
     * @return array
     */
    protected function snapshot_pv($total, $neto, $iva)
    {
        return [
            'imp_total_enviado'        => $total,
            'imp_tot_conc_enviado'     => 0,
            'imp_neto_enviado'         => $neto,
            'imp_op_ex_enviado'        => 0,
            'imp_iva_enviado'          => $iva,
            'iva_detalle_enviado_json' => [['Id' => 5, 'BaseImp' => $neto, 'Importe' => $iva]],
        ];
    }

    /**
     * Baja el TXT de comprobantes de un mes por la ruta real y devuelve su contenido.
     *
     * @param  string $mes Y-m
     * @return string
     */
    protected function contenido_del_txt($mes)
    {
        $respuesta = $this->get('afip-txt/'.$mes.'/'.$mes);

        $respuesta->assertStatus(200);

        $this->assertInstanceOf(BinaryFileResponse::class, $respuesta->baseResponse, 'el TXT se descarga como archivo');

        return (string) file_get_contents($respuesta->baseResponse->getFile()->getPathname());
    }

    /**
     * Renglones de un TXT (separador "\r\n"); vacío si no hay ninguno.
     *
     * @param  string $contenido
     * @return array<int,string>
     */
    protected function renglones_pv($contenido)
    {
        return $contenido === '' ? [] : explode("\r\n", $contenido);
    }

    /**
     * Filas del libro IVA ventas de un mes, por la costura de `iva_ventas_pdf()`.
     *
     * @param  string $mes Y-m
     * @return array
     */
    protected function filas_del_libro($mes)
    {
        $controlador = new AfipController();

        return $controlador->comprobantes_del_libro_iva_ventas(
            Carbon::parse($mes)->startOfMonth(),
            Carbon::parse($mes)->endOfMonth()
        );
    }
}
