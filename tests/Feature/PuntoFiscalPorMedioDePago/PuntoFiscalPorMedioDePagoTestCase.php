<?php

namespace Tests\Feature\PuntoFiscalPorMedioDePago;

use App\Models\AfipInformation;
use App\Models\IvaCondition;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Base comun de la suite "punto de venta fiscal segun el medio de pago" (mision
 * lamartina-punto-fiscal-por-medio-pago, cliente La Martina).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUE SE PRUEBA Y POR QUE
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Cada medio de pago puede tener UN punto de venta fiscal asignado
 *  (`current_acount_payment_methods.afip_information_id`) y el negocio prende la funcion con
 *  `users.auto_afip_information_by_payment_method` (apagada por defecto). La eleccion del punto
 *  la hace el SPA (Vender): la API sólo guarda la configuracion, valida que el punto sea del
 *  negocio y NUNCA elige el emisor de una venta por su cuenta.
 *
 *  Antes de implementar, los tests de la suite tienen que fallar por la columna inexistente
 *  (`Unknown column ...`), por la validacion que todavia no existe o por la etiqueta ausente,
 *  nunca por el fixture.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  DOS COSAS DEL ENTORNO
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  1. `DatabaseTransactions` (heredado de `EmpresaTestCase`), nunca `RefreshDatabase`: la base
 *     del slot esta sembrada de antes. Todo lo que crea la suite se revierte solo.
 *  2. Los puntos de venta (`afip_information`, tabla en singular) se crean en cada test con su
 *     `user_id`: el del comercio del fixture y el de "otro dueño" (para probar el 422).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
abstract class PuntoFiscalPorMedioDePagoTestCase extends EmpresaTestCase
{
    /** Ids del catalogo global `current_acount_payment_methods` (sembrado de antes). */
    const METODO_EFECTIVO      = 3;
    const METODO_TRANSFERENCIA = 4;
    const METODO_CREDITO       = 5;

    /** Mensaje exacto del 422 cuando el punto de venta no es del negocio. */
    const MENSAJE_PUNTO_AJENO = 'El punto de venta elegido no es de este negocio.';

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
            ->update(['auto_afip_information_by_payment_method' => $prendida ? 1 : 0]);
    }

    /**
     * Lee la opcion por negocio por query, sin pasar por el cast del modelo.
     *
     * @param  int  $user_id
     * @return int
     */
    protected function valor_de_la_opcion($user_id)
    {
        return (int) DB::table('users')->where('id', $user_id)->value('auto_afip_information_by_payment_method');
    }

    /**
     * Crea un punto de venta fiscal (`afip_information`) de un dueño.
     *
     * @param  int  $user_id      Dueño del punto de venta.
     * @param  int  $punto_venta  Numero de punto de venta de ARCA (solo informativo).
     * @return \App\Models\AfipInformation
     */
    protected function crear_punto_de_venta($user_id, $punto_venta)
    {
        // Condicion de IVA del emisor: sin ella el calculo de importes fiscales de una venta con
        // emisor explicito no sabe si discrimina IVA y la venta muere con 500.
        $iva_condition = IvaCondition::where('name', 'Responsable inscripto')->first();

        $this->assertNotNull($iva_condition, 'Falta la condicion de IVA "Responsable inscripto" del fixture.');

        return AfipInformation::create([
            'user_id'          => $user_id,
            'iva_condition_id' => $iva_condition->id,
            'description'      => 'zz Punto de venta '.$punto_venta,
            'razon_social'     => 'zz Razon social '.$punto_venta,
            'punto_venta'      => $punto_venta,
        ]);
    }

    /**
     * Crea otro dueño (owner_id null) con un punto de venta propio, para probar que un punto
     * ajeno se rechaza.
     *
     * @return \App\Models\AfipInformation  El punto de venta del otro dueño.
     */
    protected function crear_punto_de_otro_dueno()
    {
        $otro = User::create([
            'name'     => 'zz Otro dueño del punto fiscal',
            'email'    => 'zz-otro-dueno-punto-fiscal@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        return $this->crear_punto_de_venta($otro->id, 77);
    }

    /**
     * Lee `current_acount_payment_methods.afip_information_id` de un medio de pago por query (si
     * la columna no existe, el test falla aca con "columna inexistente").
     *
     * @param  int  $metodo_id
     * @return int|null
     */
    protected function punto_del_medio($metodo_id)
    {
        $valor = DB::table('current_acount_payment_methods')->where('id', $metodo_id)->value('afip_information_id');

        return is_null($valor) ? null : (int) $valor;
    }

    /**
     * Asigna directo en la base un punto de venta a un medio de pago (fixture de los tests de venta).
     *
     * @param  int       $metodo_id
     * @param  int|null  $punto_id
     * @return void
     */
    protected function asignar_punto_al_medio($metodo_id, $punto_id)
    {
        DB::table('current_acount_payment_methods')
            ->where('id', $metodo_id)
            ->update(['afip_information_id' => $punto_id]);
    }

    /**
     * Payload de POST api/sale de una venta de mostrador cobrada con UN medio de pago, con un
     * renglon del articulo centinela. Calcado del modelo de DescuentoAutomaticoEnTicket
     * (`payload_mixto`), con medio unico en vez de reparto.
     *
     * @param  float     $total               Total de la venta.
     * @param  int       $metodo_id           Medio de pago unico.
     * @param  int|null  $afip_information_id Emisor que manda el SPA (0 = sin facturar).
     * @return array
     */
    protected function payload_de_venta($total, $metodo_id, $afip_information_id)
    {
        $articulo = $this->articulo(TestingFerreteriaSeeder::ARTICULO_CENTINELA);

        $this->assertNotNull($articulo, 'Falta el articulo centinela del fixture.');

        return [
            'client_id'                        => null,
            'address_id'                       => null,
            'save_current_acount'              => 0,
            'omitir_en_cuenta_corriente'       => 0,
            'to_check'                         => 0,
            'price_type_id'                    => null,
            'current_acount_payment_method_id' => $metodo_id,
            'selected_payment_methods'         => [],
            'afip_information_id'              => $afip_information_id,
            'discounts_in_services'            => 1,
            'surchages_in_services'            => 1,
            'employee_id'                      => null,
            'sub_total'                        => $total,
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
                    'price_vender' => $total,
                    'amount'       => 1,
                ],
            ],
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
     * Cantidad de comprobantes fiscales (`afip_tickets`) de una venta.
     *
     * @param  int  $sale_id
     * @return int
     */
    protected function cantidad_de_comprobantes($sale_id)
    {
        return (int) DB::table('afip_tickets')->where('sale_id', $sale_id)->count();
    }
}
