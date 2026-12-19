<?php

namespace Tests\Feature\PdfPrecioConDescuento;

use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Pdf\NewSalePdf;
use App\Models\AfipTicket;
use App\Models\Article;
use App\Models\Budget;
use App\Models\Client;
use App\Models\Iva;
use App\Models\PdfColumnOption;
use App\Models\PdfColumnProfile;
use App\Models\Sale;
use App\Models\Service;
use App\Models\User;
use App\Services\PdfColumnService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\DocumentosParaPdf;
use Tests\EmpresaTestCase;
use Tests\Feature\Pdf\Concerns\ComprobantesConDisenoDePagina;

/**
 * Base común de la suite «precio unitario con el descuento del renglón en los PDF» (misión soporte-t205-m77,
 * ticket de soporte #205 de un comercio).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUE SE PRUEBA Y POR QUE
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Con la opción NUEVA por negocio `users.pdf_unit_price_with_line_discount` prendida (apagada por defecto), la
 *  columna «Precio» de los PDF de ventas internas, presupuestos y facturas muestra el precio unitario con el
 *  descuento del propio renglón ya aplicado: $611 con 8 % sale «$562,12» (el subtotal del renglón, que ya
 *  descontaba el 8 %, no cambia: «$8.431,80» por 15 unidades). Los descuentos y recargos generales de la venta
 *  siguen discriminados al pie, los importes fiscales de una factura siguen siendo los de siempre y, con la opción
 *  apagada, todo se imprime exactamente como hoy.
 *
 *  Contrato que nombran estos tests (PLAN §2.4):
 *    - columna `users.pdf_unit_price_with_line_discount` (boolean, default false), en la fila del dueño;
 *    - helper `App\Http\Controllers\Helpers\PdfDocument\LineDiscountUnitPriceHelper` con
 *      `enabled_for_user($user_id)` y `apply($unit_price, $discount_percentage)`;
 *    - clave de contexto `line_discount_in_unit_price` de `PdfColumnService::resolve_value`;
 *    - firma `BudgetPdfDocument::net_unit_price($item, $line_discount = false)`.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  COMO ESTÁN ARMADOS LOS TESTS (para que el rojo sea por lo que falta construir)
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  1. Cada test mide PRIMERO la parte «apagada» (la opción nace apagada, no hace falta tocar nada) y afirma ahí los
 *     valores de hoy («$611», «$14.414,29», …): eso prueba que el fixture está bien armado. Recién después
 *     prende la opción con `prender_opcion()`, que va por query: antes de implementar la migración eso falla con
 *     «Unknown column 'pdf_unit_price_with_line_discount'» (el motivo esperado) y no por el armado del test.
 *  2. Los tests que pasan la clave de contexto directo a `PdfColumnService::resolve_value()` fallan antes de
 *     implementar por valor: devuelven «$611» donde se espera «$562,12».
 *  3. Para comprobar que «sólo cambia la columna Precio» se comparan los textos que dibuja el PDF apagado contra
 *     los del PDF prendido, texto a texto (`assert_solo_cambian_los_precios()`): el subtotal, el pie, el total y
 *     el resto del comprobante tienen que ser idénticos.
 *  4. Todo test que dibuja una factura va dentro de `sin_red_https()` (el pie fiscal baja el QR de internet).
 *
 * Todo corre dentro de la transacción de `EmpresaTestCase` (`DatabaseTransactions`), nunca `RefreshDatabase`.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
abstract class PdfPrecioConDescuentoTestCase extends EmpresaTestCase
{
    use DocumentosParaPdf;
    use ComprobantesConDisenoDePagina {
        // La versión de la trait queda disponible con otro nombre: `sin_red_https()` de esta clase la envuelve con una
        // semilla fija del azar (una clase que usa la trait y define el mismo método se queda con el propio).
        sin_red_https as protected sin_red_https_de_la_trait;
    }

    /** Columna de la opción por negocio (contrato del plan §2.1). */
    const COLUMNA = 'pdf_unit_price_with_line_discount';

    /** Etiqueta con la que tiene que quedar el cambio de la opción en el registro de cambios del perfil. */
    const ETIQUETA = 'Mostrar en la columna Precio de los PDF el precio unitario con el descuento del renglón';

    /** Clave del contexto de `PdfColumnService::resolve_value()` que activa el descuento (plan §2.4 punto 6). */
    const CLAVE_DE_CONTEXTO = 'line_discount_in_unit_price';

    /** Semilla fija del azar: tcpdf elige al azar (`rand()`) la máscara del QR y dos renders darían bytes distintos. */
    const SEMILLA_DEL_QR = 20261217;

    /**
     * Prepara el comercio del fixture como dueño de los comprobantes (los armadores de perfiles de diseño de la
     * trait `ComprobantesConDisenoDePagina` leen `$this->dueno`), le saca el logo remoto (armar el PDF intentaría
     * bajarlo y un test no sale a internet) y apaga la cola (crear artículos dispara el observer de embeddings).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->dueno = $this->comercio();

        // Ajuste de fixture: sin logo remoto el PDF se arma igual. Va por query dentro de la transacción del test.
        DB::table('users')->where('id', $this->dueno->id)->update(['image_url' => null]);
    }

    /**
     * Borra los JPG que haya creado el test (la trait `DocumentosParaPdf` los agenda).
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->borrar_archivos_de_prueba();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Determinismo del QR fiscal
    // ---------------------------------------------------------------------

    /**
     * Igual que el de `ComprobantesConDisenoDePagina`, pero fija la semilla del azar justo antes de ejecutar el
     * callback: dos renders de la misma factura salen byte a byte iguales (el QR no cambia de máscara).
     *
     * @param  callable  $callback
     * @return mixed
     */
    protected function sin_red_https(callable $callback)
    {
        return $this->sin_red_https_de_la_trait(function () use ($callback) {
            mt_srand(self::SEMILLA_DEL_QR);
            srand(self::SEMILLA_DEL_QR);

            return $callback();
        });
    }

    // ---------------------------------------------------------------------
    // Negocios y la opción nueva
    // ---------------------------------------------------------------------

    /**
     * El comercio (dueño, `owner_id` null) del fixture.
     *
     * @return \App\Models\User
     */
    protected function comercio()
    {
        $user = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->assertNotNull($user, 'Falta el usuario del fixture.');

        return $user;
    }

    /**
     * Otro dueño (owner_id null) con la opción en su valor por defecto: el «segundo negocio».
     *
     * @return \App\Models\User
     */
    protected function crear_otro_dueno()
    {
        return User::create([
            'name'     => 'zz Otro negocio del precio con descuento',
            'email'    => 'zz-otro-negocio-precio-desc-'.uniqid().'@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);
    }

    /**
     * Un empleado administrador del comercio del fixture (sin dejarlo logueado).
     *
     * @return \App\Models\User
     */
    protected function crear_empleado()
    {
        return User::create([
            'name'         => 'zz Empleado del precio con descuento',
            'email'        => 'zz-empleado-precio-desc-'.uniqid().'@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $this->comercio()->id,
            'admin_access' => 1,
        ]);
    }

    /**
     * Prende o apaga la opción por negocio de un usuario. Va por query a propósito: si la columna no existe, el
     * test falla ACÁ con «Unknown column» (el motivo esperado antes de implementar).
     *
     * @param  bool      $prendida
     * @param  int|null  $user_id   Usuario a tocar (null = el dueño de los comprobantes del test, `$this->dueno`).
     * @return void
     */
    protected function prender_opcion($prendida = true, $user_id = null)
    {
        DB::table('users')
            ->where('id', is_null($user_id) ? $this->dueno->id : $user_id)
            ->update([self::COLUMNA => $prendida ? 1 : 0]);
    }

    /**
     * Lee la opción por negocio por query, sin pasar por el cast del modelo.
     *
     * @param  int  $user_id
     * @return int
     */
    protected function valor_de_la_opcion($user_id)
    {
        return (int) DB::table('users')->where('id', $user_id)->value(self::COLUMNA);
    }

    /**
     * Payload que postea el formulario de configuración: el modelo entero SIN la opción, más los cambios pedidos
     * (así un request «sin la clave» no la toca).
     *
     * @param  \App\Models\User  $user
     * @param  array             $cambios
     * @return array
     */
    protected function payload_formulario($user, $cambios = [])
    {
        $payload = User::find($user->id)->toArray();

        unset($payload[self::COLUMNA]);

        return array_merge($payload, $cambios);
    }

    // ---------------------------------------------------------------------
    // Escena de ventas
    // ---------------------------------------------------------------------

    /**
     * Artículo del dueño con una alícuota de IVA concreta (la relación `iva` que lee `AfipItemCalculator`).
     *
     * @param  string        $nombre
     * @param  string        $alicuota   '21', '10.5', …
     * @param  array         $extra      Atributos extra del artículo.
     * @param  int|null      $user_id    Dueño del artículo (null = el comercio del fixture).
     * @return \App\Models\Article
     */
    protected function articulo_con_iva($nombre, $alicuota = '21', array $extra = [], $user_id = null)
    {
        $iva = Iva::where('percentage', $alicuota)->first();

        $this->assertNotNull($iva, 'Falta la alícuota '.$alicuota.' en el catálogo de IVA de la base de testing.');

        return Article::create(array_merge([
            'name'    => $nombre,
            'user_id' => is_null($user_id) ? $this->comercio()->id : $user_id,
            'iva_id'  => $iva->id,
        ], $extra));
    }

    /**
     * Venta del dueño con los renglones pedidos, creada directo en la base (como `Pdf/20::armar_venta_con_renglon`).
     * Cada renglón es un artículo NUEVO con su alícuota; el neto del pivot se congela con
     * `SaleHelper::get_price_sin_iva()`, igual que `SaleHelper::attachArticle()` en producción.
     *
     * Claves de cada renglón: `nombre` (único: el test lo usa para ubicar la fila), `price` (con IVA y SIN el
     * descuento del renglón), `amount`, `discount` (null = sin descuento), `iva` (alícuota, '21' por defecto) y,
     * si hace falta, `pivot` (columnas extra del pivot, p. ej. `price_sin_descuentos_de_venta`).
     *
     * @param  array       $renglones
     * @param  int         $moneda_id    1 = pesos, 2 = dólares.
     * @param  float|null  $valor_dolar  Cotización (sólo con moneda 2).
     * @param  array       $atributos    Atributos de la venta que pisan los de por defecto.
     * @param  int|null    $user_id      Dueño de la venta (null = el comercio del fixture).
     * @return \App\Models\Sale
     */
    protected function venta_con_renglones(array $renglones, $moneda_id = 1, $valor_dolar = null, array $atributos = [], $user_id = null)
    {
        $user_id = is_null($user_id) ? $this->comercio()->id : $user_id;

        $cliente = Client::where('name', TestingFerreteriaSeeder::CLIENTE_CONTADO)->first();

        $this->assertNotNull($cliente, 'Falta el cliente Responsable Inscripto del fixture.');

        $bruto = 0;

        foreach ($renglones as $renglon) {
            $linea = $renglon['price'] * $renglon['amount'];

            if (! empty($renglon['discount'])) {
                $linea -= $linea * $renglon['discount'] / 100;
            }

            $bruto += $linea;
        }

        $venta = Sale::create(array_merge([
            'user_id'                          => $user_id,
            'client_id'                        => $user_id === $this->comercio()->id ? $cliente->id : null,
            'omitir_en_cuenta_corriente'       => 0,
            'save_current_acount'              => 0,
            'terminada'                        => 1,
            'is_cerrada'                       => 0,
            'sub_total'                        => $bruto,
            'total'                            => $bruto,
            'moneda_id'                        => $moneda_id,
            'valor_dolar'                      => $valor_dolar,
            'descuento'                        => 0,
            'aplicar_recargos_directo_a_items' => 0,
        ], $atributos));

        foreach ($renglones as $renglon) {
            $alicuota = isset($renglon['iva']) ? $renglon['iva'] : '21';
            $articulo = $this->articulo_con_iva($renglon['nombre'], $alicuota, isset($renglon['articulo']) ? $renglon['articulo'] : [], $user_id);

            $venta->articles()->attach($articulo->id, array_merge([
                'amount'         => $renglon['amount'],
                'price'          => $renglon['price'],
                'discount'       => isset($renglon['discount']) ? $renglon['discount'] : null,
                'price_sin_iva'  => SaleHelper::get_price_sin_iva(['id' => $articulo->id], $renglon['price']),
                'iva_percentage' => $alicuota,
            ], isset($renglon['pivot']) ? $renglon['pivot'] : []));
        }

        return Sale::find($venta->id);
    }

    /**
     * Los renglones del comprobante del ticket: R1 = $611 × 15 con 8 % y R2 = $14.414,29 × 2 con 8 % (alícuota 10,5 %,
     * la del caso del comprobante X 348 y su par). Nombres cortos y únicos.
     *
     * @return array
     */
    protected function renglones_del_comprobante()
    {
        return [
            ['nombre' => 'Renglon R1', 'price' => 611, 'amount' => 15, 'discount' => 8, 'iva' => '21'],
            ['nombre' => 'Renglon R2', 'price' => 14414.29, 'amount' => 2, 'discount' => 8, 'iva' => '10.5'],
        ];
    }

    /**
     * Todos los renglones de referencia del plan (§6): R1 y R2 del comprobante, R3 sin descuento (`discount` null),
     * R4 con `discount` 0, R5 = $611 × 2 con 12,5 % y R6 = $1.000 × 1 con 10 %.
     *
     * @return array
     */
    protected function renglones_de_referencia()
    {
        return array_merge($this->renglones_del_comprobante(), [
            ['nombre' => 'Renglon R3', 'price' => 611, 'amount' => 1, 'discount' => null, 'iva' => '21'],
            ['nombre' => 'Renglon R4', 'price' => 611, 'amount' => 1, 'discount' => 0, 'iva' => '21'],
            ['nombre' => 'Renglon R5', 'price' => 611, 'amount' => 2, 'discount' => 12.5, 'iva' => '21'],
            ['nombre' => 'Renglon R6', 'price' => 1000, 'amount' => 1, 'discount' => 10, 'iva' => '21'],
        ]);
    }

    /**
     * Agrega a la venta un descuento general (`sale->discounts`) y un recargo general (`sale->surchages`) del
     * negocio: son los ajustes que el PDF discrimina AL PIE y que la opción no puede prorratear en el unitario.
     *
     * @param  \App\Models\Sale  $venta
     * @param  float             $descuento  Porcentaje del descuento general.
     * @param  float             $recargo    Porcentaje del recargo general.
     * @return \App\Models\Sale
     */
    protected function con_descuento_y_recargo_al_pie($venta, $descuento = 10, $recargo = 5)
    {
        $d = \App\Models\Discount::create(['name' => 'Descuento general pie', 'percentage' => $descuento, 'user_id' => $venta->user_id]);
        $r = \App\Models\Surchage::create(['name' => 'Recargo general pie', 'percentage' => $recargo, 'user_id' => $venta->user_id]);

        $venta->discounts()->attach($d->id, ['percentage' => $descuento]);
        $venta->surchages()->attach($r->id, ['percentage' => $recargo]);

        // El total guardado de una venta con ajustes generales es el bruto de los renglones menos el descuento y más el
        // recargo: el pie del PDF sólo discrimina los ajustes cuando el total difiere del bruto.
        DB::table('sales')->where('id', $venta->id)->update([
            'total' => round($venta->sub_total * (1 - $descuento / 100) * (1 + $recargo / 100), 2),
        ]);

        return Sale::find($venta->id);
    }

    /**
     * Agrega un servicio con descuento a la venta (los servicios tienen su propio `discount` en el pivot).
     *
     * @param  \App\Models\Sale  $venta
     * @param  string            $nombre
     * @param  float             $precio
     * @param  float|null        $descuento
     * @return \App\Models\Sale
     */
    protected function con_servicio($venta, $nombre, $precio, $descuento)
    {
        $servicio = Service::create(['name' => $nombre, 'price' => $precio, 'user_id' => $venta->user_id]);

        $venta->services()->attach($servicio->id, ['amount' => 1, 'price' => $precio, 'discount' => $descuento]);

        return Sale::find($venta->id);
    }

    // ---------------------------------------------------------------------
    // Perfiles de columnas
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
     * Perfil de venta del dueño con las columnas pedidas (resolver => ancho en mm), en ese orden, y, si se pasa,
     * un diseño de página. Con `is_afip_ticket` en true es un perfil fiscal.
     *
     * @param  array       $columnas      `['row_index' => 8, 'item_name' => 60, …]`
     * @param  array       $atributos     Atributos del perfil que pisan los de por defecto.
     * @param  array|null  $page_layout   Diseño de página (con `SaleLayoutPdf`) o null (con `NewSalePdf`).
     * @param  int|null    $user_id       Dueño del perfil (null = el comercio del fixture).
     * @return \App\Models\PdfColumnProfile
     */
    protected function perfil_con_columnas(array $columnas, array $atributos = [], $page_layout = null, $user_id = null)
    {
        $this->catalogo_de_venta();

        $perfil = PdfColumnProfile::create(array_merge([
            'user_id'            => is_null($user_id) ? $this->comercio()->id : $user_id,
            'model_name'         => 'sale',
            'name'               => 'zz Precio con descuento '.uniqid(),
            'paper_width_mm'     => 210,
            'printable_width_mm' => 210,
            'margin_mm'          => 5,
            'columns'            => [],
            'is_afip_ticket'     => false,
            'page_layout'        => $page_layout,
        ], $atributos));

        $orden = 0;

        foreach ($columnas as $resolver => $ancho) {
            $opcion = PdfColumnOption::where('model_name', 'sale')->where('value_resolver', $resolver)->first();

            $this->assertNotNull($opcion, 'Falta la opción de columna de venta '.$resolver.' en la base de testing.');

            $perfil->pdf_column_options()->attach($opcion->id, [
                'visible'      => true,
                'order'        => $orden++,
                'width'        => $ancho,
                'wrap_content' => false,
            ]);
        }

        return $perfil->fresh();
    }

    /**
     * Perfil de remito con las cinco columnas del caso del comprobante: #, Nombre, Cant, Precio y Sub total.
     *
     * @param  array       $atributos
     * @param  array|null  $page_layout
     * @param  int|null    $user_id
     * @return \App\Models\PdfColumnProfile
     */
    protected function perfil_de_remito(array $atributos = [], $page_layout = null, $user_id = null)
    {
        return $this->perfil_con_columnas([
            'row_index'     => 8,
            'item_name'     => 60,
            'item_amount'   => 15,
            'item_price'    => 30,
            'item_subtotal' => 30,
        ], $atributos, $page_layout, $user_id);
    }

    /**
     * Diseño de página mínimo: el cliente arriba y la caja de totales abajo (subtotal, descuentos, recargos, total).
     * Con un perfil fiscal el motor le agrega los bloques fijos de la factura (receptor, importes, CAE, QR).
     *
     * @return array
     */
    protected function diseno_de_totales()
    {
        return $this->diseno_de_pagina([
            $this->caja_de_diseno('caja_cliente', 12, [
                $this->campo_de_caja('cliente_nombre'),
            ], 'Cliente'),
        ], [
            $this->caja_de_diseno('caja_totales', 12, [
                $this->campo_de_caja('tot_subtotal'),
                $this->campo_de_caja('tot_descuentos'),
                $this->campo_de_caja('tot_recargos'),
                $this->campo_de_caja('tot_total'),
            ], '', 'gris'),
        ]);
    }

    // ---------------------------------------------------------------------
    // Facturas
    // ---------------------------------------------------------------------

    /**
     * Una factura de ARCA de la venta con la letra pedida y los importes fiscales de los renglones de referencia
     * ya declarados (el pie fiscal los lee del comprobante, no de la venta).
     *
     * @param  \App\Models\Sale  $venta
     * @param  string            $letra  'A', 'B' o 'C'.
     * @return \App\Models\AfipTicket
     */
    protected function factura_de($venta, $letra = 'A')
    {
        $ticket = $this->crear_factura($venta, $letra);

        $tipos = ['A' => 1, 'B' => 6, 'C' => 11];

        $ticket->cbte_tipo = $tipos[$letra];
        $ticket->importe_total = 34954.09;
        $ticket->imp_total_enviado = 34954.09;
        $ticket->imp_neto_enviado = 30970.50;
        $ticket->imp_iva_enviado = 3983.59;
        // Id 5 = IVA 21 %, Id 4 = IVA 10,5 % (códigos de ARCA).
        $ticket->iva_detalle_enviado_json = [
            ['Id' => 5, 'BaseImp' => 6968.43, 'Importe' => 1463.37],
            ['Id' => 4, 'BaseImp' => 24002.07, 'Importe' => 2520.22],
        ];
        $ticket->save();

        return AfipTicket::find($ticket->id);
    }

    // ---------------------------------------------------------------------
    // Armado del PDF y lectura de sus textos
    // ---------------------------------------------------------------------

    /**
     * El PDF de venta de siempre (`NewSalePdf`) armado sin emitirlo y con la compresión apagada: el texto queda
     * legible dentro del binario.
     *
     * @param  \App\Models\Sale                    $venta
     * @param  \App\Models\PdfColumnProfile        $perfil
     * @param  \App\Models\AfipTicket|int|null     $factura  Factura a imprimir (o su id).
     * @return string
     */
    protected function pdf_new_sale($venta, PdfColumnProfile $perfil, $factura = null)
    {
        $factura_id = is_object($factura) ? $factura->id : $factura;

        $pdf = new NewSalePdf(Sale::find($venta->id), $perfil->id, $factura_id, null, false);
        $pdf->SetCompression(false);

        return $pdf->Output('S');
    }

    /**
     * Los textos de un PDF ya legibles, en el orden en que se dibujan.
     *
     * @param  string  $pdf
     * @return array<int, string>
     */
    protected function textos($pdf)
    {
        return $this->textos_legibles($pdf);
    }

    /**
     * Los textos que dibuja una venta con el motor pedido: `clasico` es `NewSalePdf` (remito de siempre) y `diseno`
     * es `SaleLayoutPdf` (diseño de página con cajas). Cada motor necesita su perfil (con o sin `page_layout`).
     *
     * @param  string                              $motor   'clasico' | 'diseno'
     * @param  \App\Models\Sale                   $venta
     * @param  \App\Models\PdfColumnProfile       $perfil
     * @param  \App\Models\AfipTicket|int|null    $factura
     * @return array<int, string>
     */
    protected function textos_de_venta($motor, $venta, PdfColumnProfile $perfil, $factura = null)
    {
        if ($motor === 'diseno') {
            return $this->textos($this->pdf_de_venta($venta, $perfil, is_object($factura) ? $factura->id : $factura));
        }

        return $this->textos($this->pdf_new_sale($venta, $perfil, $factura));
    }

    /**
     * El contexto que arma `NewSalePdf::get_profile_column_value()` para un renglón de la venta, con la clave que
     * activa el descuento del renglón en el precio unitario. Marca el renglón (`is_article`) como lo hace el PDF.
     *
     * @param  \App\Models\Sale  $venta
     * @param  string             $nombre      Nombre del artículo del renglón.
     * @param  bool|null          $con_clave   null = sin la clave en el contexto; true/false = con ese valor.
     * @param  mixed              $afip_helper Helper fiscal (null = remito sin comprobante).
     * @return array
     */
    protected function contexto_del_renglon($venta, $nombre, $con_clave = null, $afip_helper = null)
    {
        $item = $venta->articles->where('name', $nombre)->first();

        $this->assertNotNull($item, 'La venta no tiene el renglón '.$nombre.'.');

        $item->is_article = true;

        $contexto = [
            'item'        => $item,
            'index'       => 1,
            'sale'        => $venta,
            'afip_ticket' => $afip_helper ? $afip_helper->afip_ticket : null,
            'afip_helper' => $afip_helper,
            'numbers'     => Numbers::class,
        ];

        if (! is_null($con_clave)) {
            $contexto[self::CLAVE_DE_CONTEXTO] = $con_clave;
        }

        return $contexto;
    }

    /**
     * Las celdas que siguen a una fila: ubica el primer texto que EMPIEZA con el nombre del renglón y devuelve ese
     * texto y los `$cantidad` siguientes. Una celda vacía no dibuja ningún texto, así que se pide sólo lo que la
     * fila siempre tiene.
     *
     * @param  array<int, string>  $textos
     * @param  string              $nombre    Nombre (o prefijo) del renglón.
     * @param  int                 $cantidad  Cuántas celdas después del nombre.
     * @return array<int, string>
     */
    protected function celdas_del_renglon(array $textos, $nombre, $cantidad)
    {
        foreach ($textos as $i => $texto) {
            if (strpos($texto, $nombre) === 0) {
                return array_slice($textos, $i, $cantidad + 1);
            }
        }

        $this->fail('El PDF no dibuja el renglón "'.$nombre.'". Textos: '.json_encode(array_slice($textos, 0, 60)));

        return [];
    }

    /**
     * Afirma que dos PDF dibujan los mismos textos, en el mismo orden, salvo los cambios de precio esperados. Cada
     * cambio esperado es un par `apagada => prendida`; se consume uno por cada diferencia hallada. Garantiza que el
     * subtotal, el pie, el total y el resto del comprobante son idénticos con la opción apagada y prendida.
     *
     * @param  array<int, string>  $apagada
     * @param  array<int, string>  $prendida
     * @param  array               $cambios_esperados  Lista de `['$611', '$562,12']`.
     * @param  string              $mensaje
     * @return void
     */
    protected function assert_solo_cambian_los_precios(array $apagada, array $prendida, array $cambios_esperados, $mensaje = '')
    {
        $this->assertSame(count($apagada), count($prendida), trim($mensaje.' La cantidad de textos que dibuja el PDF no puede cambiar.'));

        $pendientes = $cambios_esperados;
        $inesperados = [];

        foreach ($apagada as $i => $texto_apagado) {
            if ($texto_apagado === $prendida[$i]) {
                continue;
            }

            $encontrado = false;

            foreach ($pendientes as $k => $cambio) {
                if ($cambio[0] === $texto_apagado && $cambio[1] === $prendida[$i]) {
                    unset($pendientes[$k]);
                    $encontrado = true;
                    break;
                }
            }

            if (! $encontrado) {
                $inesperados[] = '#'.$i.' «'.$texto_apagado.'» -> «'.$prendida[$i].'»';
            }
        }

        $this->assertSame([], $inesperados, trim($mensaje.' Cambió algo más que la columna Precio: '.implode(' | ', $inesperados)));
        $this->assertSame([], array_values($pendientes), trim($mensaje.' Faltaron cambios de precio esperados: '.json_encode(array_values($pendientes))));
    }

    /**
     * Normaliza el único campo de un PDF que cambia entre dos renders (la fecha de creación).
     *
     * @param  string  $pdf
     * @return string
     */
    protected function sin_fecha_de_creacion($pdf)
    {
        return preg_replace('~/CreationDate \(D:\d+\)~', '/CreationDate (D:0)', $pdf);
    }

    // ---------------------------------------------------------------------
    // Presupuestos
    // ---------------------------------------------------------------------

    /**
     * Cambia el dueño de los comprobantes del test por uno PROPIO con sus diseños de presupuesto sembrados (el mismo
     * helper de producción, `PdfDocumentSetupHelper`) y lo deja logueado: los presupuestos con diseño necesitan el
     * diseño «Presupuesto» y el comercio del fixture no lo trae. Después de esto `$this->dueno` es ese dueño y
     * `prender_opcion()` apunta a él.
     *
     * @return \App\Models\User
     */
    protected function usar_dueno_con_disenos()
    {
        $this->preparar_dueno_para_pdf();

        $this->actingAs($this->dueno, 'web');

        return $this->dueno;
    }

    /**
     * Presupuesto del dueño de los diseños (`preparar_dueno_para_pdf()`) con los renglones pedidos: cada uno con su
     * `bonus` (el descuento del renglón de un presupuesto). Sin ajustes generales salvo que se pidan.
     *
     * Claves de cada renglón: `nombre`, `price`, `amount`, `bonus` (null = sin bonificación).
     *
     * @param  array  $renglones
     * @param  array  $atributos  Atributos del presupuesto que pisan los de por defecto.
     * @return \App\Models\Budget
     */
    protected function presupuesto_con_renglones(array $renglones, array $atributos = [])
    {
        $lineas = [];

        foreach ($renglones as $renglon) {
            $lineas[] = [
                'article' => $this->crear_articulo($renglon['nombre']),
                'amount'  => $renglon['amount'],
                'price'   => $renglon['price'],
                'bonus'   => isset($renglon['bonus']) ? $renglon['bonus'] : null,
            ];
        }

        $budget = $this->crear_presupuesto($lineas, $atributos);

        return Budget::find($budget->id);
    }

    /**
     * Los renglones del presupuesto del caso del comprobante: R1 y R2 con bonificación del 8 % y un renglón sin
     * bonificación.
     *
     * @return array
     */
    protected function renglones_de_presupuesto()
    {
        return [
            ['nombre' => 'Renglon R1', 'price' => 611, 'amount' => 15, 'bonus' => 8],
            ['nombre' => 'Renglon R2', 'price' => 14414.29, 'amount' => 2, 'bonus' => 8],
            ['nombre' => 'Renglon R3', 'price' => 611, 'amount' => 1, 'bonus' => null],
        ];
    }

    /**
     * El importe formateado como lo imprime el PDF (`Numbers::price`, con el signo $), para armar esperados que no
     * dependen de una cuenta escrita a mano en el test.
     *
     * @param  float  $importe
     * @return string
     */
    protected function en_pesos($importe)
    {
        return '$'.Numbers::price($importe);
    }
}
