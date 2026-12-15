<?php

namespace Tests\Feature\PdfNombresExtendidos;

use App\Models\AfipTicket;
use App\Models\Sale;
use App\Services\PdfColumnService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\PdfNombreCuentaCorriente\PdfNombreCuentaCorrienteTestCase;

/**
 * Base común de la suite «nombres extendidos del PDF» (misión soporte-t205-m76, ticket #205 de Doblep Herrajes).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUE SE PRUEBA Y POR QUE
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Con la opción NUEVA por negocio `users.pdf_name_extended_with_client_and_num` prendida (apagada por defecto),
 *  el PDF que abre el usuario sugiere en `Content-Disposition` un nombre con el cliente, el tipo y el número
 *  visible del documento:
 *    - venta (de contado o a cuenta corriente) y ticket de venta: «Cliente - Venta 223.pdf»
 *    - presupuesto:                                                «Cliente - Presupuesto 45.pdf»
 *    - factura fiscal:                       «Receptor - Factura A 00001-00000027.pdf»
 *  Manda la opción del DUEÑO del documento (empleado -> su `owner_id`). La opción previa de la misión 70
 *  (`current_acount_sale_pdf_name_with_client_and_num`) queda intacta: la suite
 *  `tests/Feature/PdfNombreCuentaCorriente` no se toca.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  COMO SE LEE LO EMITIDO
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Se reutiliza la base de la misión 70 (`PdfNombreCuentaCorrienteTestCase`) SIN modificarla: el seam
 *  `SalePdfFileNameHelper::$emission_capture` (recibe cabeceras y cuerpo y vuelve, sin `header()`, sin `echo`
 *  y sin `exit`), `emitir()`, `cabeceras_esperadas()`, `crear_otro_dueno()`, `crear_empleado()`, `sin_sesion()` y
 *  el trait `ComprobantesConDisenoDePagina`.
 *
 *  Los caminos «de siempre» de los controladores terminan en `exit` (matan PHPUnit): por eso NINGÚN test pide
 *  por el controlador un PDF con las dos opciones apagadas. Los casos «nombre de siempre» que SÍ se piden por el
 *  controlador son los de la opción nueva prendida cuyo documento no tiene nombre armable (p. ej. venta sin
 *  número): pasan por el seam con las cuatro cabeceras de `doc.pdf`.
 *
 *  Todo test que pide un PDF por el controlador llama ANTES a `opcion_extendida(true)`: antes de implementar
 *  eso falla con «Unknown column» (el motivo esperado) y el pedido nunca llega a un controlador que haría
 *  `exit`. Todo lo que dibuja una factura va dentro de `sin_red_https()` (el QR sale a api.qrserver.com).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
abstract class PdfNombresExtendidosTestCase extends PdfNombreCuentaCorrienteTestCase
{
    /** Columna de la opción nueva por negocio (contrato del plan §2.1). */
    const COLUMNA_EXTENDIDA = 'pdf_name_extended_with_client_and_num';

    /** Etiqueta con la que tiene que quedar el cambio de la opción nueva en el registro de cambios del perfil. */
    const ETIQUETA_EXTENDIDA = 'Incluir cliente y número en el nombre de los PDF de ventas, presupuestos y facturas';

    // ---------------------------------------------------------------------
    // Determinismo del QR fiscal
    // ---------------------------------------------------------------------

    /** Semilla fija del azar: tcpdf elige al azar (`rand()`) la máscara del QR y dos renders darían bytes distintos. */
    const SEMILLA_DEL_QR = 20261215;

    /**
     * Igual que el de `ComprobantesConDisenoDePagina`, pero fija la semilla del azar justo antes de ejecutar el
     * callback. Todo render de referencia y todo pedido HTTP de factura pasan por acá, así que el QR sale idéntico
     * y la comparación del cuerpo sigue siendo byte a byte.
     *
     * @param  callable  $callback
     * @return mixed
     */
    protected function sin_red_https(callable $callback)
    {
        return parent::sin_red_https(function () use ($callback) {
            mt_srand(self::SEMILLA_DEL_QR);
            srand(self::SEMILLA_DEL_QR);

            return $callback();
        });
    }

    // ---------------------------------------------------------------------
    // La opción nueva
    // ---------------------------------------------------------------------

    /**
     * Prende o apaga la opción NUEVA de un usuario. Va por query a propósito: si la columna no existe, el test
     * falla ACÁ con «Unknown column» (el motivo esperado antes de implementar).
     *
     * @param  bool      $prendida
     * @param  int|null  $user_id   Usuario a tocar (null = el dueño del fixture).
     * @return void
     */
    protected function opcion_extendida($prendida, $user_id = null)
    {
        DB::table('users')
            ->where('id', is_null($user_id) ? $this->comercio()->id : $user_id)
            ->update([self::COLUMNA_EXTENDIDA => $prendida ? 1 : 0]);
    }

    /**
     * Lee la opción nueva por query, sin pasar por el cast del modelo.
     *
     * @param  int  $user_id
     * @return int
     */
    protected function valor_de_la_opcion_extendida($user_id)
    {
        return (int) DB::table('users')->where('id', $user_id)->value(self::COLUMNA_EXTENDIDA);
    }

    /**
     * Payload del formulario de configuración sin NINGUNA de las dos opciones (la previa y la nueva), más los
     * cambios pedidos: así un request «sin la clave» no las toca.
     *
     * @param  \App\Models\User  $user
     * @param  array             $cambios
     * @return array
     */
    protected function payload_formulario_extendido($user, $cambios = [])
    {
        $payload = $this->payload_formulario($user);

        unset($payload[self::COLUMNA_EXTENDIDA]);

        return array_merge($payload, $cambios);
    }

    // ---------------------------------------------------------------------
    // Cabeceras esperadas
    // ---------------------------------------------------------------------

    /**
     * Las cuatro cabeceras del nombre de siempre (`inline; filename="doc.pdf"`), tal como las manda FPDF.
     *
     * @return array
     */
    protected function cabeceras_de_siempre()
    {
        return [
            'Content-Type: application/pdf',
            'Content-Disposition: inline; filename="doc.pdf"',
            'Cache-Control: private, max-age=0, must-revalidate',
            'Pragma: public',
        ];
    }

    /**
     * Afirma que lo emitido lleva exactamente el nombre pedido (cuatro cabeceras, en orden).
     *
     * @param  array        $emitido  `['headers' => [...], 'body' => '...']`
     * @param  string       $utf8     Nombre UTF-8 del archivo.
     * @param  string|null  $ascii    Respaldo ASCII del `filename=` (null = igual al UTF-8).
     * @return void
     */
    protected function assert_nombre($emitido, $utf8, $ascii = null)
    {
        $this->assertSame($this->cabeceras_esperadas(is_null($ascii) ? $utf8 : $ascii, $utf8), $emitido['headers']);
    }

    /**
     * Afirma que lo emitido lleva el nombre de siempre (`doc.pdf`).
     *
     * @param  array  $emitido
     * @return void
     */
    protected function assert_nombre_de_siempre($emitido)
    {
        $this->assertSame($this->cabeceras_de_siempre(), $emitido['headers']);
    }

    /**
     * Afirma que el cuerpo emitido es byte a byte el de referencia (sin la fecha de creación).
     *
     * @param  string  $esperado  PDF de referencia (`Output('S')`).
     * @param  array   $emitido
     * @param  string  $mensaje
     * @return void
     */
    protected function assert_mismo_cuerpo($esperado, $emitido, $mensaje = 'El contenido del PDF no cambia.')
    {
        $this->assertNotSame('', $esperado, 'Guarda: el PDF de referencia no está vacío.');
        $this->assertStringStartsWith('%PDF', $emitido['body'], 'El cuerpo emitido es un PDF.');
        $this->assertSame($this->sin_fecha_de_creacion($esperado), $this->sin_fecha_de_creacion($emitido['body']), $mensaje);
    }

    // ---------------------------------------------------------------------
    // Escenas de ventas
    // ---------------------------------------------------------------------

    /**
     * Venta «de contado» con cliente: por el endpoint real, con `omitir_en_cuenta_corriente = 1` (no deja débito
     * en la cuenta corriente). Es el caso que la opción previa NO cubre.
     *
     * @param  \App\Models\Client|null  $cliente  null = el cliente de cuenta corriente del fixture.
     * @return \App\Models\Sale
     */
    protected function venta_de_contado_con_cliente($cliente = null)
    {
        $venta = $this->venta_a_cuenta_corriente(is_null($cliente) ? $this->cliente_cc() : $cliente, ['omitir_en_cuenta_corriente' => 1], false);

        $this->assertNotNull($venta->client_id, 'Guarda: la venta de contado de la escena tiene cliente.');
        $this->assertGreaterThan(0, (int) $venta->num, 'Guarda: la venta de contado de la escena tiene número.');

        return $venta;
    }

    /**
     * Venta de contado SIN cliente (`crear_venta_cobrada`).
     *
     * @return \App\Models\Sale
     */
    protected function venta_sin_cliente()
    {
        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            self::MONTO
        );

        $this->assertNull($venta->client_id, 'Guarda: la venta de la escena no tiene cliente.');

        $venta = Sale::find($venta->id);

        $this->assertGreaterThan(0, (int) $venta->num, 'Guarda: la venta sin cliente de la escena tiene número.');

        return $venta;
    }

    /**
     * El PDF de venta de siempre, armado sin emitirlo (el seam `$emitir = false` de `NewSalePdf`).
     *
     * @param  \App\Models\Sale  $venta
     * @param  mixed             $profile_id
     * @param  mixed             $afip_ticket_id
     * @param  string|null       $origin
     * @return string
     */
    protected function pdf_clasico_de_venta($venta, $profile_id = null, $afip_ticket_id = null, $origin = null)
    {
        return (new \App\Http\Controllers\Pdf\NewSalePdf(Sale::find($venta->id), $profile_id, $afip_ticket_id, $origin, false))->Output('S');
    }

    // ---------------------------------------------------------------------
    // Escenas de facturas
    // ---------------------------------------------------------------------

    /**
     * Sincroniza el catálogo de columnas de venta (la base de testing sembrada puede no traerlo): va dentro de la
     * transacción del test, que lo revierte.
     *
     * @return void
     */
    protected function catalogo_de_venta()
    {
        PdfColumnService::sync_catalog_options('sale');
    }

    /**
     * Perfil de venta FISCAL (`is_afip_ticket`) del dueño: con `$page_layout` sale con `SaleLayoutPdf`, sin él con
     * `NewSalePdf`.
     *
     * @param  array       $atributos
     * @param  array|null  $page_layout
     * @return \App\Models\PdfColumnProfile
     */
    protected function perfil_fiscal(array $atributos = [], $page_layout = null)
    {
        $this->catalogo_de_venta();

        return $this->perfil_de_venta(array_merge(['is_afip_ticket' => true], $atributos), $page_layout);
    }

    /**
     * Una factura de ARCA de la venta con punto de venta, número y letra elegidos (la base del trait trae pv 1,
     * número 27).
     *
     * @param  \App\Models\Sale  $venta
     * @param  string            $letra
     * @param  int               $numero
     * @param  int               $punto_venta
     * @return \App\Models\AfipTicket
     */
    protected function factura_de($venta, $letra = 'A', $numero = 27, $punto_venta = 1)
    {
        $ticket = $this->crear_factura($venta, $letra);

        $ticket->punto_venta = $punto_venta;
        $ticket->cbte_numero = $numero;
        $ticket->save();

        return AfipTicket::find($ticket->id);
    }

    // ---------------------------------------------------------------------
    // Escenas de presupuestos
    // ---------------------------------------------------------------------

    /**
     * Presupuesto del dueño para el cliente de cuenta corriente del fixture.
     *
     * @param  array  $atributos    Atributos del presupuesto a pisar.
     * @param  bool   $con_ajustes  Con el descuento y el recargo (false = más liviano si se crean varios).
     * @return \App\Models\Budget
     */
    protected function presupuesto_del_cliente_cc(array $atributos = [], $con_ajustes = true)
    {
        $presupuesto = $this->crear_presupuesto_completo(array_merge(['client_id' => $this->cliente_cc()->id], $atributos), $con_ajustes);

        $this->assertGreaterThan(0, (int) $presupuesto->num, 'Guarda: el presupuesto de la escena tiene número.');

        return $presupuesto;
    }

    // ---------------------------------------------------------------------
    // Fotos del estado (CA20)
    // ---------------------------------------------------------------------

    /**
     * Foto de las tablas que un GET de PDF no puede tocar: filas y conteos de `sales`, `afip_tickets`, `budgets` y
     * `current_acounts`, tal cual están en la base.
     *
     * @return array  `tabla => ['count' => n, 'hash' => md5 de todas las filas]`
     */
    protected function foto_de_las_tablas()
    {
        $foto = [];

        foreach (['sales', 'afip_tickets', 'budgets', 'current_acounts'] as $tabla) {
            $foto[$tabla] = [
                'count' => DB::table($tabla)->count(),
                'hash'  => md5(DB::table($tabla)->orderBy('id')->get()->toJson()),
            ];
        }

        return $foto;
    }
}
