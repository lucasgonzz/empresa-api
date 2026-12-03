<?php

namespace Tests\Feature\Remitos;

use Tests\Feature\Lotes\LotesTestCase;

/**
 * Base comun de los tests de "Remitos y entregas" (mision remitos-entregas, bloque a3a).
 *
 * Extiende `LotesTestCase` (fecha fija 2027-01-01 10:00, depositos, cliente, lotes por SQL y
 * extension de lotes) y suma los escenarios de `RemitosEscenarios`. El setUp le da al dueño la
 * extension `remitos_entregas`, los tres conceptos de stock y el permiso `remitos.muestras`; cada
 * clase concreta puede apagar una pieza con las propiedades de abajo (por ejemplo la de "sin
 * extension" y la de seeders arman su propia precondicion).
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan no define las claves JSON; las rutas son las de
 * la seccion 2.7 del plan, bajo el prefijo `api/`; el PDF vive en `routes/web.php`)
 *  - `POST api/delivery-notes`: crea un remito. Claves del payload: `sale_id` (entrega), `type`
 *    ('delivery' o 'sample'), `client_id`, `recipient_name`, `address_id` (deposito de salida),
 *    `with_prices` (0 o 1, por defecto 1), `observations`, `client_token` (evita el doble clic) e
 *    `items`, una lista de renglones con `article_id`, `article_variant_id` (opcional), `amount` y
 *    `lots` (opcional, lista de `article_lot_id` y `amount`, positivos). Responde 201 con `model`
 *    (el remito completo) o 200 con el mismo `model` si ya existe un remito del dueño con ese
 *    `client_token`. Los errores de negocio responden 422 con `message`; la muestra sin el permiso
 *    `remitos.muestras` responde 403 con `message`.
 *  - `model` de un remito trae `id`, `num`, `type`, `sale_id`, `client_id`, `recipient_name`,
 *    `address_id`, `with_prices`, `annulled_at` e `items`: cada renglon con `article_id`,
 *    `article_variant_id`, `amount`, `price` (foto del precio de la venta, null en la muestra),
 *    `unit_cost`, `stock_movement_id` y `annul_stock_movement_id`.
 *  - `GET api/delivery-notes/{id}`: `model` (igual que arriba).
 *  - `POST api/delivery-notes/{id}/annul`: 200 con `model` anulado.
 *  - `GET api/delivery-notes/sale/{sale_id}`: `sale_id`, `items` (por articulo: `article_id`,
 *    `article_variant_id`, `ordered`, `delivered`, `pending`, `usa_lotes`, `price`) y
 *    `delivery_notes` (los remitos de la venta).
 *  - `GET api/delivery-notes/pending-sales`: `models`, una por venta por remitos con pendiente:
 *    `sale_id`, `pending_amount` (unidades que faltan remitir) e `items` con los articulos que
 *    todavia tienen pendiente (`article_id`, `pending`).
 *  - `GET delivery-note/pdf/{id}` (web, middleware `descarga.comercio:delivery_note,id`), servido
 *    por `DeliveryNoteController::pdf`; para otro dueño responde 404.
 *  - Trazabilidad de lote (`GET api/article-lots/{id}/trazabilidad`): las filas nuevas traen
 *    `tipo` ('remito', 'remito_muestra' o 'anulacion_remito'), `amount` con signo, `delivery_note_id`,
 *    `delivery_note_num`, `client_name` (el cliente de la venta, o el de la muestra, o su
 *    destinatario) y, en el remito de entrega, `sale_id` y `numero` (el numero de la venta).
 *  - Movimientos de stock: concepto 'Remito' (con `sale_id`, `amount` negativo), 'Remito de muestra'
 *    (sin `sale_id`) y 'Anulacion de remito' (`amount` positivo, con el `sale_id` del remito).
 *  - Clases y tablas: `delivery_notes` y `delivery_note_items`, `sales.uses_delivery_notes`,
 *    `DeliveryNotePdf::columns($con_precios, $tipo)`, seeders `ExtencionRemitosEntregasSeeder`,
 *    `ConceptoStockMovementRemitosSeeder` y `PermissionRemitosMuestrasSeeder`.
 *
 * REGLAS DE ESTA BASE
 *  - Nada supone que la base ya tiene la extension, los conceptos o el permiso: se arman dentro
 *    de la transaccion del test.
 *  - Todo se verifica leyendo la BASE o las respuestas de los endpoints, nunca el retorno de un helper.
 *  - Las operaciones que se miden van por el endpoint real; los lotes de partida se siembran por SQL.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class RemitosTestCase extends LotesTestCase
{
    use RemitosEscenarios;

    /**
     * Si el setUp le da al dueño la extension `remitos_entregas`.
     *
     * @var bool
     */
    protected $con_remitos = true;

    /**
     * Si el setUp deja creados los conceptos 'Remito', 'Remito de muestra' y 'Anulacion de remito'.
     *
     * @var bool
     */
    protected $con_conceptos_remitos = true;

    /**
     * Si el setUp deja creado el permiso `remitos.muestras`.
     *
     * @var bool
     */
    protected $con_permiso_muestras = true;

    /**
     * setUp: lo de la base de lotes y despues las piezas de remitos que la clase no apague.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->con_remitos) {
            $this->dar_extencion_remitos();
        }

        if ($this->con_conceptos_remitos) {
            $this->asegurar_conceptos_remitos();
        }

        if ($this->con_permiso_muestras) {
            $this->asegurar_permiso_muestras();
        }
    }

    /**
     * Fila de una lista de trazabilidad con ese `tipo` y, si se pide, ese numero de remito.
     *
     * @param array $filas
     * @param string $tipo
     * @param int|null $remito_num
     * @return array|null
     */
    protected function fila_de_trazabilidad($filas, $tipo, $remito_num = null)
    {
        foreach ($filas as $fila) {

            if (!isset($fila['tipo']) || $fila['tipo'] !== $tipo) {
                continue;
            }

            if (!is_null($remito_num) && (!isset($fila['delivery_note_num']) || (int) $fila['delivery_note_num'] !== (int) $remito_num)) {
                continue;
            }

            return $fila;
        }

        return null;
    }

    /**
     * Todas las filas de la trazabilidad de un lote (las dos listas juntas).
     *
     * @param int $lote_id
     * @return array
     */
    protected function filas_de_trazabilidad($lote_id)
    {
        $respuesta = $this->getJson('api/article-lots/'.$lote_id.'/trazabilidad');

        $respuesta->assertStatus(200);

        return array_merge((array) $respuesta->json('de_donde_vino'), (array) $respuesta->json('a_donde_fue'));
    }
}
