<?php

namespace Tests\Feature\Remitos;

use App\Models\Article;
use App\Models\Sale;
use App\Models\Service;
use Illuminate\Support\Facades\DB;

/**
 * Escenarios y llamadas compartidas de los tests de "Servicios en remitos" (mision soporte-t251-m88,
 * ticket 251). Se usa junto con `RemitosEscenarios` (a3a) y, para la factura de remitos, con
 * `FacturaDeRemitosEscenarios` (a3b); todo lo que pide al anfitrion vive en `RemitosTestCase`.
 *
 * Todos los nombres propios llevan el prefijo `servicios_` / `servicio_` para no chocar con los de las
 * otras bases.
 *
 * CONTRATO QUE FIJAN ESTOS TESTS (seccion 2 y 6 del PLAN de la mision)
 *  - Opcion del dueño: columna `users.delivery_notes_include_services` (boolean, default 0). Apagada, la
 *    salida de la API es la de siempre; prendida, los servicios de la venta se remiten.
 *  - `GET api/delivery-notes/sale/{id}` suma la clave `services` (SOLO con la opcion prendida): lista de
 *    `service_id`, `service_name`, `ordered`, `delivered`, `credited`, `pending` y `price`.
 *  - `GET api/delivery-notes/pending-sales` suma `services` por venta (`service_id`, `service_name`,
 *    `pending`) SOLO con la opcion prendida, y cuenta los servicios en `ordered_amount` y `pending_amount`.
 *  - `POST api/delivery-notes` acepta renglones `{service_id, amount}`; el renglon del remito guarda
 *    `service_id`, `article_id` null, `price` (el de la venta), `unit_cost` null y `stock_movement_id` null.
 *  - `DeliveryNotePdf::item_name($item)` (estatico, publico) da el nombre del articulo o del servicio.
 *
 * REGLAS DE ESTA BASE
 *  - Cada test arma lo que usa: ni los servicios ni la opcion existen en la base de partida.
 *  - Todo se verifica leyendo la BASE o las respuestas de los endpoints, nunca el retorno de un helper.
 *  - Las operaciones que se miden (vender, remitir, editar, devolver) van por el endpoint real.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
trait ServiciosEnRemitosEscenarios
{
    /**
     * Servicios creados por el escenario, por nombre.
     *
     * @var array  [nombre => \App\Models\Service]
     */
    protected $servicios_creados = [];

    /**
     * Mensajes exactos que fija el plan (secciones 2.6 y 6, CA5, CA6 y CA7).
     *
     * @return array
     */
    protected function servicios_mensajes()
    {
        return [
            'apagado'              => 'Este comercio no remite servicios: el dueño lo activa en General → Remitos y entregas.',
            'muestra_con_servicio' => 'Un remito de muestra lleva sólo artículos.',
            'los_dos'              => 'Cada renglón del remito tiene que indicar un artículo o un servicio, no los dos.',
            'ninguno'              => 'Cada renglón del remito tiene que indicar un artículo.',
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Opcion del dueño
    // ------------------------------------------------------------------------------------------

    /**
     * Prende (o apaga, con 0) la opcion `delivery_notes_include_services` del dueño del fixture, por SQL
     * directo (la columna la crea la migracion de la mision: sin ella esto falla).
     *
     * @param int $valor  1 = prendida, 0 = apagada.
     * @return void
     */
    protected function prender_remitir_servicios($valor = 1)
    {
        DB::table('users')->where('id', $this->usuario()->id)->update(['delivery_notes_include_services' => $valor]);
    }

    /**
     * Valor guardado de la opcion del dueño (leido de la base).
     *
     * @param int|null $user_id  Dueño a leer; null = el del fixture.
     * @return int
     */
    protected function servicios_opcion_guardada($user_id = null)
    {
        return (int) DB::table('users')->where('id', is_null($user_id) ? $this->usuario()->id : $user_id)->value('delivery_notes_include_services');
    }

    // ------------------------------------------------------------------------------------------
    // Escenarios
    // ------------------------------------------------------------------------------------------

    /**
     * Servicio propio (fila de `services`, como lo crea Vender al cargarlo a mano), reutilizable por nombre.
     *
     * @param string $nombre
     * @param float $precio
     * @return \App\Models\Service
     */
    protected function servicio_propio($nombre, $precio)
    {
        if (!isset($this->servicios_creados[$nombre])) {
            $this->servicios_creados[$nombre] = Service::create([
                'name'    => $nombre,
                'price'   => $precio,
                'user_id' => $this->usuario()->id,
            ]);
        }

        return $this->servicios_creados[$nombre];
    }

    /**
     * Renglon de servicio de una venta en la forma que manda Vender.
     *
     * @param \App\Models\Service $servicio
     * @param float $cantidad
     * @param float $precio
     * @return array
     */
    protected function servicios_renglon_de_venta($servicio, $cantidad, $precio)
    {
        return [
            'is_service'   => true,
            'id'           => $servicio->id,
            'name'         => $servicio->name,
            'price_vender' => $precio,
            'amount'       => $cantidad,
        ];
    }

    /**
     * Escenario F del plan: deposito D1; A ($100, costo 60), B ($200, costo 120) y C ($50, costo 30) con
     * stock 50, 30 y 20, y el cliente "Heladería Sur".
     *
     * @return array  ['d1', 'a', 'b', 'c', 'cliente']
     */
    protected function escenario_servicios()
    {
        return $this->escenario_remitos();
    }

    /**
     * Vende "por remitos" por el endpoint real articulos mas servicios.
     *
     * @param array $renglones  [[Article, cantidad, precio], ...]
     * @param array $servicios  [[nombre, cantidad, precio], ...] (cada nombre crea su fila en `services`).
     * @param \App\Models\Client|null $cliente  null = el cliente del fixture.
     * @param array $extra  Claves del payload a pisar.
     * @return \App\Models\Sale
     */
    protected function venta_por_remitos_con_servicios($renglones, $servicios, $cliente = null, $extra = [])
    {
        if (!is_null($cliente)) {
            $extra = array_merge(['client_id' => $cliente->id], $extra);
        }

        $this->remitos_avanzar_reloj();

        $payload = $this->payload_venta($this->remitos_items($renglones), array_merge(['uses_delivery_notes' => 1], $extra));

        foreach ($servicios as $linea) {

            $servicio = $this->servicio_propio($linea[0], $linea[2]);

            $payload['items'][] = $this->servicios_renglon_de_venta($servicio, $linea[1], $linea[2]);
            $payload['total'] += $linea[1] * $linea[2];
            $payload['sub_total'] += $linea[1] * $linea[2];
        }

        $this->postJson('api/sale', $payload)->assertStatus(201);

        $venta = Sale::where('client_id', $payload['client_id'])->orderBy('id', 'DESC')->first();

        $this->assertNotNull($venta, 'El POST no dejo la venta con servicios.');

        return $venta;
    }

    /**
     * La venta F del plan: A 10 x $100, B 5 x $200, C 3 x $50 y el servicio "Colocación zz" 500 x $10
     * (total $7.150), por remitos.
     *
     * @param array $e  Escenario de `escenario_servicios()`.
     * @return \App\Models\Sale
     */
    protected function venta_f($e)
    {
        return $this->venta_por_remitos_con_servicios(
            [[$e['a'], 10, 100], [$e['b'], 5, 200], [$e['c'], 3, 50]],
            [['Colocación zz', 500, 10]],
            $e['cliente']
        );
    }

    // ------------------------------------------------------------------------------------------
    // Llamadas a los endpoints
    // ------------------------------------------------------------------------------------------

    /**
     * Renglones del payload de un remito mezclando articulos y servicios.
     *
     * @param array $renglones  [[Article|Service, cantidad], ...]: un `Service` va como `service_id`.
     * @return array
     */
    protected function servicios_renglones_payload($renglones)
    {
        $items = [];

        foreach ($renglones as $renglon) {

            if ($renglon[0] instanceof Service) {
                $items[] = ['service_id' => $renglon[0]->id, 'amount' => $renglon[1]];
            } else {
                $items[] = ['article_id' => $renglon[0]->id, 'amount' => $renglon[1]];
            }
        }

        return $items;
    }

    /**
     * Pide un remito de entrega con articulos y servicios (`POST api/delivery-notes`) y devuelve la respuesta.
     *
     * @param \App\Models\Sale $venta
     * @param array $renglones_mixtos  [[Article|Service, cantidad], ...]
     * @param array $extra  Claves del payload a pisar.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function emitir_remito_de_servicios($venta, $renglones_mixtos, $extra = [])
    {
        return $this->postJson('api/delivery-notes', array_merge([
            'sale_id'      => $venta->id,
            'type'         => 'delivery',
            'client_token' => 'zz-token-'.uniqid(),
            'items'        => $this->servicios_renglones_payload($renglones_mixtos),
        ], $extra));
    }

    /**
     * Remito con servicios que tiene que salir bien (201); devuelve su `model`.
     *
     * @param \App\Models\Sale $venta
     * @param array $renglones_mixtos
     * @param array $extra
     * @return array
     */
    protected function remito_de_servicios_ok($venta, $renglones_mixtos, $extra = [])
    {
        $respuesta = $this->emitir_remito_de_servicios($venta, $renglones_mixtos, $extra);

        $respuesta->assertStatus(201);

        $this->assertNotNull($respuesta->json('model.id'), 'El POST del remito no devolvio el model.');

        return $respuesta->json('model');
    }

    /**
     * Servicios de una venta (pedido, remitido, acreditado y pendiente), leidos de `GET api/delivery-notes/sale/{id}`.
     *
     * @param \App\Models\Sale $venta
     * @return array  [service_id => fila] (vacio si la respuesta no trae la clave `services`).
     */
    protected function servicios_pendientes_de($venta)
    {
        $respuesta = $this->getJson('api/delivery-notes/sale/'.$venta->id);

        $respuesta->assertStatus(200);

        $mapa = [];

        foreach ((array) $respuesta->json('services') as $fila) {
            $mapa[(int) $fila['service_id']] = $fila;
        }

        return $mapa;
    }

    /**
     * Pendiente de un servicio de la venta, leido del endpoint real.
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\Service $servicio
     * @return float
     */
    protected function servicio_pendiente($venta, $servicio)
    {
        $mapa = $this->servicios_pendientes_de($venta);

        $this->assertArrayHasKey($servicio->id, $mapa, 'El servicio '.$servicio->name.' tiene que figurar en `services` de sale/{id}.');

        return (float) $mapa[$servicio->id]['pending'];
    }

    /**
     * Fila de la venta en `GET api/delivery-notes/pending-sales` (o null si no esta).
     *
     * @param \App\Models\Sale $venta
     * @return array|null
     */
    protected function fila_de_pendientes($venta)
    {
        $respuesta = $this->getJson('api/delivery-notes/pending-sales');

        $respuesta->assertStatus(200);

        foreach ((array) $respuesta->json('models') as $fila) {

            if ((int) $fila['sale_id'] === (int) $venta->id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * Devolucion (nota de credito) de unidades de un SERVICIO de la venta por el modulo de Devoluciones
     * (`POST api/devoluciones` con un renglon `is_service`). Devuelve la respuesta.
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\Service $servicio
     * @param float $cantidad_vendida
     * @param float $cantidad_devuelta
     * @param float $precio
     * @param array $extra  Claves del payload a pisar.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function devolver_servicio_de_venta($venta, $servicio, $cantidad_vendida, $cantidad_devuelta, $precio, $extra = [])
    {
        $this->remitos_avanzar_reloj();

        $renglon = [
            'is_service'         => true,
            'id'                 => $servicio->id,
            'name'               => $servicio->name,
            'price_vender'       => $precio,
            'amount'             => $cantidad_vendida,
            'returned_amount'    => $cantidad_devuelta,
            'unidades_devueltas' => $cantidad_devuelta,
            'discount'           => null,
        ];

        return $this->postJson('api/devoluciones', array_merge([
            'sale_id'                   => $venta->id,
            'client_id'                 => $venta->client_id,
            'address_id'                => $venta->address_id,
            'generar_current_acount'    => true,
            'total_devolucion'          => $cantidad_devuelta * $precio,
            'observaciones'             => 'Devolucion de servicio de la suite de remitos',
            'items'                     => [$renglon],
            'descriptions'              => [],
            'discounts'                 => [],
            'surchages'                 => [],
            'regresar_stock'            => false,
            'update_unidades_devueltas' => false,
            'facturar_nota_credito'     => null,
        ], $extra));
    }

    /**
     * Edita la venta por el endpoint real (`PUT api/sale/{id}`) con articulos y servicios.
     *
     * @param \App\Models\Sale $venta
     * @param array $renglones  [[Article, cantidad, precio], ...]
     * @param array $servicios  [[nombre, cantidad, precio], ...]
     * @param array $extra
     * @return \Illuminate\Testing\TestResponse
     */
    protected function actualizar_venta_con_servicios($venta, $renglones, $servicios, $extra = [])
    {
        $this->remitos_avanzar_reloj();

        $payload = $this->payload_venta($this->remitos_items($renglones), array_merge(['id' => $venta->id, 'client_id' => $venta->client_id], $extra));

        foreach ($servicios as $linea) {

            $servicio = $this->servicio_propio($linea[0], $linea[2]);

            $payload['items'][] = $this->servicios_renglon_de_venta($servicio, $linea[1], $linea[2]);
            $payload['total'] += $linea[1] * $linea[2];
            $payload['sub_total'] += $linea[1] * $linea[2];
        }

        return $this->putJson('api/sale/'.$venta->id, $payload);
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base
    // ------------------------------------------------------------------------------------------

    /**
     * Renglones de un remito leidos de la base.
     *
     * @param int $remito_id
     * @return array  Lista de filas (stdClass) de `delivery_note_items`, por id.
     */
    protected function servicios_renglones_de_remito($remito_id)
    {
        return DB::table('delivery_note_items')->where('delivery_note_id', $remito_id)->orderBy('id')->get()->all();
    }

    /**
     * Cantidad de movimientos de stock de una venta.
     *
     * @param \App\Models\Sale $venta
     * @return int
     */
    protected function servicios_movimientos_de_stock_de($venta)
    {
        return (int) DB::table('stock_movements')->where('sale_id', $venta->id)->count();
    }

    /**
     * Stock de A, B y C en el deposito D1.
     *
     * @param array $e  Escenario de `escenario_servicios()`.
     * @return array  ['a' => x, 'b' => y, 'c' => z]
     */
    protected function servicios_stock_abc($e)
    {
        return [
            'a' => (float) $this->stock_en_deposito($e['a'], $e['d1']->id),
            'b' => (float) $this->stock_en_deposito($e['b'], $e['d1']->id),
            'c' => (float) $this->stock_en_deposito($e['c'], $e['d1']->id),
        ];
    }

    /**
     * Renglon de la lista `models.data` de `GET api/delivery-notes` que corresponde a un remito (o null).
     *
     * @param int $remito_id
     * @return array|null  El remito como lo lista la API (con `items`).
     */
    protected function remito_del_listado($remito_id)
    {
        $respuesta = $this->getJson('api/delivery-notes?per_page=200');

        $respuesta->assertStatus(200);

        foreach ((array) $respuesta->json('models.data') as $remito) {

            if ((int) $remito['id'] === (int) $remito_id) {
                return $remito;
            }
        }

        return null;
    }
}
