<?php

namespace Tests\Feature\DescuentoAutomaticoEnTicket;

use App\Http\Controllers\CommonLaravel\Helpers\Numbers;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Pdf\SaleTicketPdf;
use App\Http\Controllers\Helpers\caja\CajaAperturaHelper;
use App\Models\AperturaCaja;
use App\Models\Caja;
use App\Models\MovimientoCaja;
use App\Models\CurrentAcountPaymentMethodDiscount;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Base comun de la suite "descuento automatico informativo en el ticket" (mision soporte-t221-m60,
 * ticket de soporte #221, cliente La Martina).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUE SE PROBO Y POR QUE
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Cuando el cliente paga en Efectivo o Transferencia el sistema le descuenta un porcentaje. Ese
 *  descuento YA esta adentro del precio de los renglones y del total, asi que el ticket de 80 mm
 *  imprime "TOTAL: $95" sin explicar de donde sale. La mision agrega, SI EL NEGOCIO LO PRENDE
 *  (`users.sale_ticket_show_payment_discount`, apagada por defecto), una linea INFORMATIVA debajo
 *  del TOTAL: "Incluye descuento por pago en Efectivo (5%): $5,00". Nunca resta nada.
 *
 *  El importe sale SOLO de lo guardado en la venta:
 *   - venta con un medio unico: se calcula con `sales.sub_total` y el porcentaje que quedo en el
 *     pivot (`discount_percentage`) al vender, NO con la regla de descuento vigente hoy;
 *   - pago mixto: el reparto conserva el descuento de cada fila en dos columnas nuevas e
 *     informativas del pivot (`auto_discount_amount`, `auto_discount_percentage`).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  NUMEROS DE LA SUITE (calculados a mano, nunca contra el helper que se prueba)
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  - Venta integra: sub_total 95, total 95, pivot (95, 5 %, discount_amount null) -> $5,00
 *    (95 x 5 / (100 - 5)).
 *  - Mixto: bruto 100 = Efectivo 50 (5 %) + Credito 50 -> descuento 2,50, total 97,50.
 *  - Mixto con dos elegibles: bruto 100 = Efectivo 60 (10 %) + Transferencia 40 (5 %) -> 6 + 2, total 92.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  DOS COSAS DEL ENTORNO
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  1. `DatabaseTransactions` (heredado de `EmpresaTestCase`), nunca `RefreshDatabase`: la base del
 *     slot esta sembrada de antes.
 *  2. Los espias del PDF son clases anonimas ADENTRO del metodo: los archivos de
 *     `app/Http/Controllers/Pdf/` hacen `require` pelado de `fpdf.php`, y dos clases de PDF en el
 *     mismo proceso chocan si se cargan al armar la suite (ver ForzarTotal/7).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
abstract class DescuentoAutomaticoEnTicketTestCase extends EmpresaTestCase
{
    /** Tolerancia de plata: nunca igualdad exacta sobre floats. */
    const DELTA = 0.01;

    /** Ids del catalogo global `current_acount_payment_methods` (sembrado de antes). */
    const METODO_EFECTIVO      = 3;
    const METODO_TRANSFERENCIA = 4;
    const METODO_CREDITO       = 5;

    /** Nombre de la caja propia de la suite, para el seguro de tearDown. */
    const NOMBRE_CAJA = 'zz Caja descuento automatico en ticket';

    /** Caja propia abierta (la crea `crear_caja_abierta()` solo si un test la pide). */
    protected $caja = null;

    /**
     * Antes de cada test deja las reglas de descuento en un estado conocido: la unica regla
     * sembrada (Efectivo 10 %) queda en 5 %, que es la del caso del ticket 221.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->fijar_regla(self::METODO_EFECTIVO, 5);
    }

    /**
     * Seguro: si la transaccion no revirtio (corrida muerta), borra la caja propia por nombre.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $cajas = Caja::where('name', self::NOMBRE_CAJA)->get();

        foreach ($cajas as $caja) {
            MovimientoCaja::where('caja_id', $caja->id)->delete();
            AperturaCaja::where('caja_id', $caja->id)->delete();
            $caja->delete();
        }

        parent::tearDown();
    }

    /**
     * El comercio (dueño) del fixture.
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
     * Fija la regla de descuento "generica" (sin cuotas) de un medio de pago para el comercio.
     * Con null borra la regla.
     *
     * @param  int         $metodo_id
     * @param  float|null  $porcentaje
     * @return void
     */
    protected function fijar_regla($metodo_id, $porcentaje)
    {
        $filtro = [
            'current_acount_payment_method_id' => $metodo_id,
            'user_id'                          => $this->comercio()->id,
        ];

        CurrentAcountPaymentMethodDiscount::where($filtro)->whereNull('cuotas')->delete();

        if (!is_null($porcentaje)) {
            CurrentAcountPaymentMethodDiscount::create(array_merge($filtro, [
                'discount_percentage' => $porcentaje,
                'cuotas'              => null,
            ]));
        }
    }

    /**
     * Prende o apaga la opcion por negocio. Va por query a proposito: si la columna no existe, el
     * test falla ACA con "columna inexistente" (el motivo esperado antes de implementar).
     *
     * @param  bool  $prendida
     * @return void
     */
    protected function opcion($prendida)
    {
        DB::table('users')
            ->where('id', $this->comercio()->id)
            ->update(['sale_ticket_show_payment_discount' => $prendida ? 1 : 0]);
    }

    /**
     * Crea una caja propia y la abre (sin apertura no puede recibir movimientos).
     *
     * @return \App\Models\Caja
     */
    protected function crear_caja_abierta()
    {
        $caja = Caja::create([
            'num'     => 900077,
            'name'    => self::NOMBRE_CAJA,
            'user_id' => $this->comercio()->id,
            'saldo'   => 0,
        ]);

        (new CajaAperturaHelper($caja->id))->abrir_caja();

        $this->caja = Caja::find($caja->id);

        return $this->caja;
    }

    /**
     * Crea directo en la base una venta de mostrador con UN renglon del articulo centinela y, si
     * se pide, UN pivote de medio de pago tal como lo deja hoy el guardado de un medio unico
     * (amount = total, discount_percentage = el de la regla, discount_amount = null).
     *
     * @param  float       $sub_total     Neto del medio (lo que viaja en el request).
     * @param  float       $total
     * @param  array       $pivote        null = sin pivote (cuenta corriente). Claves: metodo, amount,
     *                                    discount_percentage, discount_amount, auto_discount_amount,
     *                                    auto_discount_percentage.
     * @param  array       $overrides     Campos extra de la venta.
     * @return \App\Models\Sale
     */
    protected function crear_venta_en_base($sub_total, $total, $pivote = null, $overrides = [])
    {
        $sale = Sale::create(array_merge([
            'user_id'                    => $this->comercio()->id,
            'client_id'                  => null,
            'omitir_en_cuenta_corriente' => 0,
            'save_current_acount'        => 0,
            'terminada'                  => 1,
            'is_cerrada'                 => 0,
            'sub_total'                  => $sub_total,
            'total'                      => $total,
            'moneda_id'                  => 1,
            'descuento'                  => 0,
        ], $overrides));

        $articulo = $this->articulo(TestingFerreteriaSeeder::ARTICULO_CENTINELA);

        $this->assertNotNull($articulo, 'Falta el articulo centinela del fixture.');

        $sale->articles()->attach($articulo->id, [
            'amount' => 1,
            'price'  => $sub_total,
        ]);

        if (!is_null($pivote)) {
            $this->agregar_pivote($sale, $pivote);
        }

        return $sale;
    }

    /**
     * Inserta un pivote de medio de pago con DB::table (sin pasar por `withPivot`, para que el
     * fixture no dependa del codigo que se prueba). Las columnas `auto_*` solo se escriben si el
     * test las pide, y ahi la ausencia de la columna es el motivo del rojo.
     *
     * @param  \App\Models\Sale  $sale
     * @param  array             $pivote
     * @return void
     */
    protected function agregar_pivote($sale, $pivote)
    {
        $fila = [
            'sale_id'                          => $sale->id,
            'current_acount_payment_method_id' => isset($pivote['metodo']) ? $pivote['metodo'] : self::METODO_EFECTIVO,
            'amount'                           => isset($pivote['amount']) ? $pivote['amount'] : $sale->total,
            'discount_percentage'              => isset($pivote['discount_percentage']) ? $pivote['discount_percentage'] : null,
            'discount_amount'                  => isset($pivote['discount_amount']) ? $pivote['discount_amount'] : null,
            'created_at'                       => now(),
            'updated_at'                       => now(),
        ];

        if (array_key_exists('auto_discount_amount', $pivote)) {
            $fila['auto_discount_amount'] = $pivote['auto_discount_amount'];
        }

        if (array_key_exists('auto_discount_percentage', $pivote)) {
            $fila['auto_discount_percentage'] = $pivote['auto_discount_percentage'];
        }

        DB::table('current_acount_payment_method_sale')->insert($fila);
    }

    /**
     * Relee la venta de la base con todo lo que usa el ticket (lo mismo que hace el endpoint de
     * impresion), para no imprimir nunca el objeto en memoria con el que se creo.
     *
     * @param  int  $sale_id
     * @return \App\Models\Sale
     */
    protected function venta_releida($sale_id)
    {
        $sale = Sale::withAll()->find($sale_id);

        $this->assertNotNull($sale, 'No se pudo releer la venta '.$sale_id.'.');

        return $sale;
    }

    /**
     * Payload de POST api/sale de una venta de mostrador cobrada por reparto, con un renglon del
     * articulo centinela. Calcado de Vender/7 y de ForzarTotal.
     *
     * @param  float  $sub_total  Bruto.
     * @param  float  $total      Neto (bruto menos el descuento por medio de pago).
     * @param  array  $reparto    `selected_payment_methods` del paso 2 del modal.
     * @return array
     */
    protected function payload_mixto($sub_total, $total, $reparto)
    {
        $articulo = $this->articulo(TestingFerreteriaSeeder::ARTICULO_CENTINELA);

        return [
            'client_id'                        => null,
            'address_id'                       => null,
            'save_current_acount'              => 0,
            'omitir_en_cuenta_corriente'       => 0,
            'to_check'                         => 0,
            'price_type_id'                    => null,
            'current_acount_payment_method_id' => null,
            'selected_payment_methods'         => $reparto,
            'discounts_in_services'            => 1,
            'surchages_in_services'            => 1,
            'employee_id'                      => null,
            'sub_total'                        => $sub_total,
            'total'                            => $total,
            'terminada'                        => 1,
            'seller_id'                        => null,
            'cantidad_cuotas'                  => null,
            'cuota_descuento'                  => 0,
            'cuota_recargo'                    => 0,
            'caja_id'                          => null,
            'afip_tipo_comprobante_id'         => null,
            'descuento'                        => null,
            'moneda_id'                        => 1,
            'discount_stock'                   => 0,
            'discounts'                        => [],
            'surchages'                        => [],
            'items'                            => [
                [
                    'is_article'   => true,
                    'id'           => $articulo->id,
                    'name'         => $articulo->name,
                    'price_vender' => $sub_total,
                    'amount'       => 1,
                ],
            ],
        ];
    }

    /**
     * Una fila del reparto tal como la manda el modal de Vender (paso 2): `discount_amount` es el
     * descuento que el SPA ya calculo para esa fila (null si no hay).
     *
     * @param  int         $metodo_id
     * @param  float       $amount
     * @param  float|null  $discount_amount
     * @param  int|null    $caja_id
     * @return array
     */
    protected function fila_reparto($metodo_id, $amount, $discount_amount = null, $caja_id = null)
    {
        return [
            'current_acount_payment_method_id' => $metodo_id,
            'amount'                           => $amount,
            'discount_amount'                  => $discount_amount,
            'caja_id'                          => $caja_id,
            'amount_cotizado'                  => null,
            'cotizacion'                       => null,
            'moneda_id'                        => 1,
        ];
    }

    /**
     * Crea la venta por el endpoint real (POST api/sale) y la devuelve leida de la base.
     *
     * @param  array  $payload
     * @return \App\Models\Sale
     */
    protected function crear_venta_por_endpoint($payload)
    {
        $response = $this->postJson('api/sale', $payload);

        $response->assertStatus(201);

        $cuerpo = json_decode($response->getContent(), true);

        $this->assertArrayHasKey('model', $cuerpo, 'POST api/sale no devolvio la venta creada.');

        return Sale::find($cuerpo['model']['id']);
    }

    /**
     * Pivotes de medio de pago de una venta, ordenados por id, leidos con DB::table.
     *
     * @param  int  $sale_id
     * @return \Illuminate\Support\Collection
     */
    protected function pivotes($sale_id)
    {
        return DB::table('current_acount_payment_method_sale')
            ->where('sale_id', $sale_id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Arma el espia del ticket de 80 mm de una venta.
     *
     * Se llama a `Footer()` y a `getPdfHeight()` REALES: el test no replica ni un renglon de esa
     * logica. Solo se reemplaza el dibujo (`Cell`/`MultiCell` guardan el texto) y el constructor,
     * que en la clase real termina en `Output(); exit;` y mataria el proceso de PHPUnit.
     *
     * `$this->user` se lee ACA, despues de que el test fijo la opcion: es el dueño completo, igual
     * que en produccion (`UserHelper::getFullModel()`).
     *
     * @param  \App\Models\Sale  $sale
     * @return object  Espia con `renglones` (publico) y los metodos reales del ticket.
     */
    protected function espia_del_ticket($sale)
    {
        return new class($sale) extends SaleTicketPdf {

            /** Cada texto que el pie mando a imprimir, en orden. */
            public $renglones = [];

            public function __construct($sale)
            {
                $this->sale = $sale;
                $this->afip_ticket = null;
                $this->line_height = 5;
                $this->x_incial = 4;
                $this->cell_ancho = 72;
                $this->name_font_size = 12;
                $this->price_font_size = 10;
                $this->b = 0;
                $this->x = 0;
                $this->y = 0;
                $this->total_sale = $sale->sub_total;
                $this->user = UserHelper::getFullModel();
            }

            public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '')
            {
                $this->renglones[] = $txt;
            }

            public function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false)
            {
                $this->renglones[] = $txt;
            }

            public function SetFont($family, $style = '', $size = 0) {}

            public function SetFillColor($r, $g = null, $b = null) {}

            public function SetTextColor($r, $g = null, $b = null) {}

            public function SetX($x)
            {
                $this->x = $x;
            }
        };
    }

    /**
     * Los renglones que imprime el pie del ticket, en orden.
     *
     * @param  \App\Models\Sale  $sale
     * @return array
     */
    protected function renglones_del_ticket($sale)
    {
        $espia = $this->espia_del_ticket($sale);

        $espia->Footer();

        return $espia->renglones;
    }

    /**
     * El alto que reserva `getPdfHeight()` para la venta.
     *
     * @param  \App\Models\Sale  $sale
     * @return float
     */
    protected function alto_del_ticket($sale)
    {
        return $this->espia_del_ticket($sale)->getPdfHeight();
    }

    /**
     * Posicion (indice) del primer renglon que contiene el texto, o null.
     *
     * @param  array   $renglones
     * @param  string  $buscado
     * @return int|null
     */
    protected function posicion_de($renglones, $buscado)
    {
        foreach ($renglones as $indice => $renglon) {
            if (strpos((string) $renglon, $buscado) !== false) {
                return $indice;
            }
        }

        return null;
    }

    /**
     * Los renglones que son la linea informativa nueva ("Incluye descuento ...").
     *
     * @param  array  $renglones
     * @return array  Lista de textos, en el orden en que se imprimieron.
     */
    protected function lineas_incluye($renglones)
    {
        $lineas = [];

        foreach ($renglones as $renglon) {
            if (strpos((string) $renglon, 'Incluye descuento') !== false) {
                $lineas[] = $renglon;
            }
        }

        return $lineas;
    }

    /**
     * Texto esperado de la linea, armado a mano con el mismo formateador del TOTAL.
     *
     * @param  string      $medio
     * @param  string|null $porcentaje_texto  Ej "5" o "2,5"; null = sin porcentaje.
     * @param  float|null  $importe           null = sin importe.
     * @return string
     */
    protected function texto_esperado($medio, $porcentaje_texto, $importe)
    {
        $texto = 'Incluye descuento por pago en '.$medio;

        if (!is_null($porcentaje_texto)) {
            $texto .= ' ('.$porcentaje_texto.'%)';
        }

        if (!is_null($importe)) {
            $texto .= ': $'.Numbers::price($importe);
        }

        return $texto;
    }
}
