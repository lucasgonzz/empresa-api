<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use App\Http\Controllers\Helpers\address\SucursalVigenteHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Models\Address;
use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\UnidadesDeNegocio\UnidadesDeNegocioTestCase;

/**
 * Base de los tests de "Transferencias entre unidades" (mision transferencias-entre-unidades, bloque c2).
 *
 * Extiende `UnidadesDeNegocioTestCase` (multiempresa + contabilidad + stock: de ahi salen `dar_extension_multiempresa`,
 * `crear_unidad`, `otro_duenio`, `crear_empleado`, `actuar_como`, `activar_contabilidad`, `procesar`, `conciliar`) y agrega lo de
 * lotes que necesita (`dar_extension_lotes`, `articulo_con_lotes`, `saldo`, `assert_invariante`). Copia la forma de
 * `Lotes/LotesTestCase` (no la hereda: es otra rama de clases).
 *
 * REGLAS DE ESTA BASE
 *  - Reloj fijo en 2027-01-01 10:00 (como Lotes): los vencimientos del escenario (10/03/2027 y 10/05/2027) son futuros y la
 *    fecha de un asiento de merma es determinista.
 *  - Cada test crea sus datos (`escenario()`), por el endpoint real las unidades y los pedidos; los lotes de PARTIDA se
 *    siembran por SQL (como en Lotes) para que lo que falle sea la transferencia y no el armado.
 *  - Todo se verifica leyendo la BASE, nunca el retorno de un helper.
 *  - `assert_esquema_transferencias()` es la precondicion de esquema: los tests que miden "no cambia nada" fallan en rojo por
 *    la ausencia de la funcionalidad y no pasan por vacio.
 *
 * ESCENARIO BASE (plan §6): dueño del fixture con `multiempresa` y `lotes_vencimientos`; deposito A = `sucursal()` en la unidad
 * "Fábrica", deposito B = `segunda_sucursal()` en la unidad "Local". Articulo "Base helado chocolate" con lotes y `cost` 900:
 * L1 vence 10/03/2027 costo 1.000 saldo A 120; L2 vence 10/05/2027 costo 1.200 saldo A 50 (stock A 170). Articulo "Cucurucho" sin
 * lotes, `cost` 50, stock A 300. Pedido P: de A a B, chocolate 100 y cucurucho 200.
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan no define las claves JSON; salen de aca):
 *
 *  POST api/unit-transfers {from_address_id, to_address_id, notes, articles: [{id, pivot: {amount, article_variant_id}}]}
 *    -> 201 `{ model: {id, num, transfer_status, ...} }` (mismo cuerpo que `POST api/deposit-movement`).
 *  GET api/unit-transfers?estado=abiertas|cerradas -> 200 `{ models: [{id, num, transfer_status, ...}] }`. Abiertas (por defecto) =
 *    pedido, en_transito o con algun faltante pendiente; cerradas = el resto.
 *  GET api/unit-transfers/in-transit -> 200 `{ models: [{article_id, article_variant_id, article_lot_id, amount}] }`.
 *  GET api/unit-transfers/{id} -> 200 `{ model: {id, num, transfer_status, shipping_note_number, receipt_note_number, lines: [{id,
 *    article_id, article_name, article_variant_id, article_lot_id, lot_code, expiration_date, sent_amount, received_amount,
 *    missing_amount, unit_cost}]} }`.
 *  DELETE api/unit-transfers/{id} -> 200.
 *  POST api/unit-transfers/{id}/send {notes, articles: [{article_id, article_variant_id, amount, lots: [{article_lot_id, amount}]}]}
 *    -> 200 `{ model }`. `lots` puede faltar o venir vacio (sale por FEFO).
 *  POST api/unit-transfers/{id}/receive {notes, lines: [{line_id, received_amount, difference_destination}]} -> 200 `{ model }`.
 *    `difference_destination`: 'faltante' | 'merma' | 'devolucion' (se omite cuando no hay diferencia).
 *  POST api/unit-transfers/{id}/reject {notes} -> 200 `{ model }`.
 *  POST api/unit-transfers/{id}/resolve-missing {line_id, kind, amount} -> 200 `{ model }`. kind: 'llego' | 'merma' | 'devolucion'.
 *  GET unit-transfer/pdf/{id}?note=salida|recepcion (web, sin api/).
 *  Errores de negocio: 422 `{ message }`. Id de otro dueño: 404 `{ message: 'No se encontró la transferencia.' }`. Sin la extension
 *  `multiempresa`: 403. Sin permiso: 403.
 *  Tablas: `deposit_movements` (+ transfer_status, from_business_unit_id, to_business_unit_id, shipping_note_number,
 *  receipt_note_number, sent_at, sent_user_id, transfer_received_at, received_user_id, shipping_notes, receipt_notes),
 *  `deposit_movement_lines` (deposit_movement_id, article_id, article_variant_id, article_lot_id, sent_amount, received_amount,
 *  missing_amount, unit_cost) y `deposit_movement_differences` (deposit_movement_id, deposit_movement_line_id, kind, amount,
 *  unit_cost, from_missing, stock_movement_id, notes, created_by_user_id).
 *  Permisos: `unidades_transferencias.index` (lectura), `.enviar` (crear, borrar, enviar) y `.recibir` (recibir, rechazar, resolver).
 *  Conceptos de stock: 'Envio a otra unidad', 'Recepcion de otra unidad', 'Devolucion de envio a otra unidad'.
 *  `UnitTransferNoteData::build($movimiento, 'salida'|'recepcion')` (App\Http\Controllers\Helpers\unit_transfers) -> array
 *    `{title, date, from, to, notes, lines: [{article, lot, expires, sent, received, difference, destination}]}`; en la salida
 *    `received`, `difference` y `destination` pueden faltar. `expires` = 'd/m/Y' o ''. Una recepcion de algo sin recibir lanza
 *    \DomainException.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class TransferenciasTestCase extends UnidadesDeNegocioTestCase
{
    /** Slug de la extension de lotes. */
    const SLUG_LOTES = 'lotes_vencimientos';

    /** Fecha fija de "hoy" para todos los tests (la de Lotes). */
    const HOY_TRANSFERENCIAS = '2027-01-01 10:00:00';

    /** Textos exactos de los 422 (plan §6, CA4 y CA8). */
    const MSG_YA_RECIBIDA = 'Esta transferencia ya se recibió.';
    const MSG_ORIGEN_IGUAL_DESTINO = 'El depósito de origen y el de destino tienen que ser distintos.';
    const MSG_DEPOSITO_AJENO = 'El depósito elegido no existe o no es de este negocio.';
    const MSG_SIN_ARTICULOS = 'Agregá al menos un artículo con cantidad mayor a cero.';
    const MSG_ARTICULO_AJENO = 'Hay artículos que no son de este negocio.';
    const MSG_YA_ENVIADA = 'Esta transferencia ya se envió.';
    const MSG_PRIMERO_ENVIAR = 'Primero hay que enviar la transferencia.';
    const MSG_NEGATIVA = 'La cantidad recibida no puede ser negativa.';
    const MSG_NO_ENCONTRADA = 'No se encontró la transferencia.';
    const MSG_SOLO_PEDIDO = 'Sólo se puede borrar una transferencia que todavía no se envió.';
    const MSG_ENDPOINT_VIEJO = 'Esta es una transferencia entre unidades: se envía y se recibe desde Unidades de negocio > Transferencias.';
    const MSG_DESTINO_ELIMINADO = 'El depósito de destino ya no existe (se eliminó la sucursal). Podés rechazar la transferencia para que vuelva al origen.';

    /** Conceptos de stock de la transferencia. */
    const CONCEPTO_ENVIO = 'Envio a otra unidad';
    const CONCEPTO_RECEPCION = 'Recepcion de otra unidad';
    const CONCEPTO_DEVOLUCION = 'Devolucion de envio a otra unidad';

    /**
     * setUp: reloj fijo (despues de la base de contabilidad, que lo pone en 2030) y memoria de sucursales vigentes limpia.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::HOY_TRANSFERENCIAS));

        SucursalVigenteHelper::olvidar();
    }

    // ------------------------------------------------------------------------------------------
    // Extensiones y esquema
    // ------------------------------------------------------------------------------------------

    /**
     * Le da al dueño la extension `lotes_vencimientos` (la crea en el catalogo si falta).
     *
     * @return void
     */
    protected function dar_extension_lotes()
    {
        $extension = ExtencionEmpresa::where('slug', self::SLUG_LOTES)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => self::SLUG_LOTES, 'name' => 'Lotes y vencimientos']);
        }

        $this->usuario()->extencions()->syncWithoutDetaching([$extension->id]);
    }

    /**
     * Precondicion de esquema: las tres tablas y las columnas de transferencia existen. Falla con un mensaje claro (rojo por la
     * ausencia de la funcionalidad).
     *
     * @return void
     */
    protected function assert_esquema_transferencias()
    {
        $this->assertTrue(Schema::hasTable('deposit_movement_lines'), 'Falta la tabla deposit_movement_lines (migracion de transferencias).');
        $this->assertTrue(Schema::hasTable('deposit_movement_differences'), 'Falta la tabla deposit_movement_differences (migracion de transferencias).');
        $this->assertTrue(Schema::hasColumn('deposit_movements', 'transfer_status'), 'Falta la columna deposit_movements.transfer_status.');
    }

    // ------------------------------------------------------------------------------------------
    // Escenario base
    // ------------------------------------------------------------------------------------------

    /**
     * Arma el escenario base del plan §6 (ver la clase). Las unidades se crean por el endpoint real.
     *
     * @return array  {a, b, id_a, id_b, unidad_fabrica, unidad_local, chocolate, cucurucho, l1, l2}
     */
    protected function escenario()
    {
        $this->dar_extension_multiempresa();
        $this->dar_extension_lotes();

        $a = $this->sucursal();
        $b = $this->segunda_sucursal();

        $unidad_fabrica = $this->crear_unidad('Fábrica', [$a->id]);
        $unidad_local = $this->crear_unidad('Local', [$b->id]);

        list($chocolate, $lotes) = $this->articulo_con_lotes('Base helado chocolate', [
            ['code' => 'L1', 'vence' => '2027-03-10', 'saldos' => [$a->id => 120]],
            ['code' => 'L2', 'vence' => '2027-05-10', 'saldos' => [$a->id => 50]],
        ]);

        DB::table('articles')->where('id', $chocolate->id)->update(['cost' => 900]);
        DB::table('article_lots')->where('id', $lotes['L1'])->update(['cost' => 1000]);
        DB::table('article_lots')->where('id', $lotes['L2'])->update(['cost' => 1200]);

        $cucurucho = $this->articulo_con_stock('Cucurucho', [$a->id => 300]);

        DB::table('articles')->where('id', $cucurucho->id)->update(['cost' => 50]);

        return [
            'a'              => $a,
            'b'              => $b,
            'id_a'           => (int) $a->id,
            'id_b'           => (int) $b->id,
            'unidad_fabrica' => (int) $unidad_fabrica['id'],
            'unidad_local'   => (int) $unidad_local['id'],
            'chocolate'      => $chocolate->fresh(),
            'cucurucho'      => $cucurucho->fresh(),
            'l1'             => (int) $lotes['L1'],
            'l2'             => (int) $lotes['L2'],
        ];
    }

    /**
     * Crea un articulo propio con stock por deposito cargado por el endpoint real ("Creacion de deposito"), sin lotes.
     *
     * @param string $nombre
     * @param array $stock_por_deposito  [address_id => cantidad]
     * @return \App\Models\Article
     */
    protected function articulo_con_stock($nombre, $stock_por_deposito)
    {
        $articulo = $this->crear_articulo($nombre, ['stock' => 0]);

        foreach ($stock_por_deposito as $address_id => $cantidad) {

            if ($cantidad > 0) {

                $this->postJson('api/stock-movement', [
                    'model_id'                     => $articulo->id,
                    'amount'                       => $cantidad,
                    'to_address_id'                => $address_id,
                    'concepto_stock_movement_name' => 'Creacion de deposito',
                ])->assertStatus(201);
            }
        }

        return $articulo->fresh();
    }

    /**
     * Articulo con stock por deposito Y con lotes de partida (sembrados por SQL, como `Lotes/LotesTestCase`).
     *
     * @param string $nombre
     * @param array $lotes  Cada uno: ['code' => 'L1', 'vence' => 'Y-m-d'|null, 'saldos' => [address_id => cantidad]].
     * @return array  [Article, [code => article_lot_id]]
     */
    protected function articulo_con_lotes($nombre, $lotes)
    {
        $stock_por_deposito = [];

        foreach ($lotes as $lote) {
            foreach ($lote['saldos'] as $address_id => $cantidad) {
                $stock_por_deposito[$address_id] = (isset($stock_por_deposito[$address_id]) ? $stock_por_deposito[$address_id] : 0) + $cantidad;
            }
        }

        $articulo = $this->articulo_con_stock($nombre, $stock_por_deposito);

        DB::table('articles')->where('id', $articulo->id)->update(['usa_lotes' => 1]);

        $ids = [];

        foreach ($lotes as $lote) {
            $ids[$lote['code']] = $this->sembrar_lote($articulo, $lote['code'], isset($lote['vence']) ? $lote['vence'] : null, $lote['saldos']);
        }

        return [$articulo->fresh(), $ids];
    }

    /**
     * Inserta por SQL un lote con sus saldos por deposito (no toca el stock del articulo).
     *
     * @param \App\Models\Article $articulo
     * @param string $codigo
     * @param string|null $vence
     * @param array $saldos  [address_id => cantidad]
     * @param int|null $user_id  null = dueño del fixture.
     * @return int
     */
    protected function sembrar_lote($articulo, $codigo, $vence, $saldos, $user_id = null)
    {
        $ahora = Carbon::now();

        $lote_id = DB::table('article_lots')->insertGetId([
            'user_id'         => is_null($user_id) ? $this->usuario()->id : $user_id,
            'article_id'      => $articulo->id,
            'code'            => $codigo,
            'expiration_date' => $vence,
            'is_unidentified' => 0,
            'created_at'      => $ahora,
            'updated_at'      => $ahora,
        ]);

        foreach ($saldos as $address_id => $cantidad) {

            DB::table('article_lot_address')->insert([
                'article_lot_id' => $lote_id,
                'address_id'     => $address_id,
                'amount'         => $cantidad,
                'created_at'     => $ahora,
                'updated_at'     => $ahora,
            ]);
        }

        return $lote_id;
    }

    /**
     * Articulo con UNA variante que reparte por deposito (la forma que deja el motor): stock de la variante en un deposito.
     *
     * @param string $nombre
     * @param int $address_id
     * @param float $cantidad
     * @return array  [Article, ArticleVariant]
     */
    protected function articulo_con_variante($nombre, $address_id, $cantidad)
    {
        $articulo = $this->crear_articulo($nombre, ['stock' => 0]);

        $variante = ArticleVariant::create(['article_id' => $articulo->id, 'variant_description' => 'Talle M', 'stock' => $cantidad]);

        DB::table('address_article_variant')->insert([
            'article_variant_id' => $variante->id,
            'address_id'         => $address_id,
            'amount'             => $cantidad,
        ]);

        ArticleHelper::setArticleStockFromAddresses($articulo->fresh(), false, $this->usuario()->id);

        return [$articulo->fresh(), $variante];
    }

    // ------------------------------------------------------------------------------------------
    // Llamadas a los endpoints
    // ------------------------------------------------------------------------------------------

    /**
     * Payload de `POST api/unit-transfers`.
     *
     * @param \App\Models\Address|int $origen
     * @param \App\Models\Address|int $destino
     * @param array $items  Cada uno: [Article, cantidad] o [Article, cantidad, variante_id].
     * @param string $notas
     * @return array
     */
    protected function payload_pedido($origen, $destino, $items, $notas = 'zz pedido de transferencia')
    {
        $articulos = [];

        foreach ($items as $item) {
            $articulos[] = [
                'id'    => $item[0]->id,
                'pivot' => ['amount' => $item[1], 'article_variant_id' => isset($item[2]) ? $item[2] : null],
            ];
        }

        return [
            'from_address_id' => is_object($origen) ? $origen->id : $origen,
            'to_address_id'   => is_object($destino) ? $destino->id : $destino,
            'notes'           => $notas,
            'articles'        => $articulos,
        ];
    }

    /**
     * Crea un pedido por el endpoint real y devuelve la respuesta (para los tests que miden errores).
     *
     * @param array $e  Escenario.
     * @param array|null $items  null = el pedido P del plan (chocolate 100 y cucurucho 200).
     * @param array $extra  Claves del payload a pisar.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir($e, $items = null, $extra = [])
    {
        $items = is_null($items) ? [[$e['chocolate'], 100], [$e['cucurucho'], 200]] : $items;

        return $this->postJson('api/unit-transfers', array_merge($this->payload_pedido($e['a'], $e['b'], $items), $extra));
    }

    /**
     * Crea un pedido, exige 201 y devuelve su id.
     *
     * @param array $e
     * @param array|null $items
     * @param array $extra
     * @return int
     */
    protected function crear_pedido($e, $items = null, $extra = [])
    {
        $respuesta = $this->pedir($e, $items, $extra);

        $respuesta->assertStatus(201);

        $id = (int) $respuesta->json('model.id');

        $this->assertGreaterThan(0, $id, 'El POST no devolvio el id del pedido.');

        return $id;
    }

    /**
     * Payload de `POST …/send`.
     *
     * @param array $renglones  Cada uno: [Article, cantidad] o [Article, cantidad, [[article_lot_id, cantidad], ...]].
     * @param string $notas
     * @return array
     */
    protected function payload_envio($renglones, $notas = '')
    {
        $articulos = [];

        foreach ($renglones as $renglon) {

            $lotes = [];

            if (isset($renglon[2])) {
                foreach ($renglon[2] as $lote) {
                    $lotes[] = ['article_lot_id' => $lote[0], 'amount' => $lote[1]];
                }
            }

            $articulos[] = [
                'article_id'         => $renglon[0]->id,
                'article_variant_id' => isset($renglon[3]) ? $renglon[3] : null,
                'amount'             => $renglon[1],
                'lots'               => $lotes,
            ];
        }

        return ['notes' => $notas, 'articles' => $articulos];
    }

    /**
     * Envia una transferencia por el endpoint real y devuelve la respuesta.
     *
     * @param int $id
     * @param array $renglones
     * @param string $notas
     * @return \Illuminate\Testing\TestResponse
     */
    protected function enviar($id, $renglones, $notas = '')
    {
        return $this->postJson('api/unit-transfers/'.$id.'/send', $this->payload_envio($renglones, $notas));
    }

    /**
     * CA2: pedido P enviado a medias: chocolate 100 con el lote L1 elegido, cucurucho 150 (sin lote), nota "Se enviaron 150".
     * Exige 200 y devuelve el id.
     *
     * @param array $e
     * @return int
     */
    protected function transferencia_enviada($e)
    {
        $id = $this->crear_pedido($e);

        $this->enviar($id, [[$e['chocolate'], 100, [[$e['l1'], 100]]], [$e['cucurucho'], 150]], 'Se enviaron 150')->assertStatus(200);

        return $id;
    }

    /**
     * Filas de `deposit_movement_lines` de una transferencia, por id.
     *
     * @param int $id
     * @return \Illuminate\Support\Collection
     */
    protected function lineas_de($id)
    {
        return DB::table('deposit_movement_lines')->where('deposit_movement_id', $id)->orderBy('id')->get();
    }

    /**
     * Linea de una transferencia por articulo y lote (null = sin lote).
     *
     * @param int $id
     * @param \App\Models\Article $articulo
     * @param int|null $lote_id
     * @return object|null
     */
    protected function linea_de($id, $articulo, $lote_id = null)
    {
        $query = DB::table('deposit_movement_lines')->where('deposit_movement_id', $id)->where('article_id', $articulo->id);

        if (is_null($lote_id)) {
            $query->whereNull('article_lot_id');
        } else {
            $query->where('article_lot_id', $lote_id);
        }

        return $query->first();
    }

    /**
     * Payload de `POST …/receive`: cada linea llega con lo enviado, salvo los cambios indicados.
     *
     * @param int $id
     * @param array $cambios  ['<article_id>:<lote_id|0>' => [recibido, destino|null]]; ver `clave()`.
     * @param string $notas
     * @return array
     */
    protected function payload_recepcion($id, $cambios = [], $notas = '')
    {
        $lineas = [];

        foreach ($this->lineas_de($id) as $linea) {

            $clave = $linea->article_id.':'.(is_null($linea->article_lot_id) ? 0 : $linea->article_lot_id);

            $recibido = (float) $linea->sent_amount;
            $destino = null;

            if (isset($cambios[$clave])) {
                $recibido = $cambios[$clave][0];
                $destino = isset($cambios[$clave][1]) ? $cambios[$clave][1] : null;
            }

            $renglon = ['line_id' => $linea->id, 'received_amount' => $recibido];

            if (!is_null($destino)) {
                $renglon['difference_destination'] = $destino;
            }

            $lineas[] = $renglon;
        }

        return ['notes' => $notas, 'lines' => $lineas];
    }

    /**
     * Clave de un renglon para `payload_recepcion()`.
     *
     * @param \App\Models\Article $articulo
     * @param int|null $lote_id
     * @return string
     */
    protected function clave($articulo, $lote_id = null)
    {
        return $articulo->id.':'.(is_null($lote_id) ? 0 : $lote_id);
    }

    /**
     * Recibe una transferencia por el endpoint real y devuelve la respuesta.
     *
     * @param int $id
     * @param array $cambios  Ver `payload_recepcion()`.
     * @param string $notas
     * @return \Illuminate\Testing\TestResponse
     */
    protected function recibir($id, $cambios = [], $notas = '')
    {
        return $this->postJson('api/unit-transfers/'.$id.'/receive', $this->payload_recepcion($id, $cambios, $notas));
    }

    /**
     * Resuelve un faltante por el endpoint real.
     *
     * @param int $id
     * @param int $line_id
     * @param string $tipo  'llego' | 'merma' | 'devolucion'
     * @param float $cantidad
     * @return \Illuminate\Testing\TestResponse
     */
    protected function resolver($id, $line_id, $tipo, $cantidad)
    {
        return $this->postJson('api/unit-transfers/'.$id.'/resolve-missing', ['line_id' => $line_id, 'kind' => $tipo, 'amount' => $cantidad]);
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base
    // ------------------------------------------------------------------------------------------

    /**
     * Fila de `deposit_movements`.
     *
     * @param int $id
     * @return object
     */
    protected function transferencia($id)
    {
        $fila = DB::table('deposit_movements')->where('id', $id)->first();

        $this->assertNotNull($fila, 'No existe la transferencia '.$id.'.');

        return $fila;
    }

    /**
     * Stock de un articulo en un deposito (0 si no hay fila).
     *
     * @param \App\Models\Article $articulo
     * @param int $address_id
     * @return float
     */
    protected function stock_o_cero($articulo, $address_id)
    {
        $valor = $this->stock_en_deposito($articulo, $address_id);

        return is_null($valor) ? 0.0 : $valor;
    }

    /**
     * Stock de una variante en un deposito (0 si no hay fila).
     *
     * @param \App\Models\ArticleVariant $variante
     * @param int $address_id
     * @return float
     */
    protected function stock_de_variante($variante, $address_id)
    {
        return (float) DB::table('address_article_variant')->where('article_variant_id', $variante->id)->where('address_id', $address_id)->sum('amount');
    }

    /**
     * Saldo de un lote en un deposito (0 si no hay fila).
     *
     * @param int|null $lote_id
     * @param int $address_id
     * @return float
     */
    protected function saldo($lote_id, $address_id)
    {
        if (is_null($lote_id)) {
            return 0.0;
        }

        return (float) DB::table('article_lot_address')->where('article_lot_id', $lote_id)->where('address_id', $address_id)->sum('amount');
    }

    /**
     * Verifica el invariante del motor: en el deposito, `address_article.amount` es la suma de los saldos de los lotes.
     *
     * @param \App\Models\Article $articulo
     * @param int $address_id
     * @return void
     */
    protected function assert_invariante($articulo, $address_id)
    {
        $suma = (float) DB::table('article_lot_address')
            ->join('article_lots', 'article_lots.id', '=', 'article_lot_address.article_lot_id')
            ->where('article_lots.article_id', $articulo->id)
            ->where('article_lot_address.address_id', $address_id)
            ->sum('article_lot_address.amount');

        $this->assertEquals($this->stock_o_cero($articulo, $address_id), $suma, 'Invariante roto: address_article.amount tiene que ser la suma de los lotes en el deposito '.$address_id.'.');
    }

    /**
     * Movimientos de stock de un concepto (por nombre) de una transferencia, del mas viejo al mas nuevo.
     *
     * @param int $id
     * @param string $concepto
     * @return \Illuminate\Support\Collection
     */
    protected function movimientos_de_transferencia($id, $concepto)
    {
        return DB::table('stock_movements')
            ->join('concepto_stock_movements', 'concepto_stock_movements.id', '=', 'stock_movements.concepto_stock_movement_id')
            ->where('stock_movements.deposit_movement_id', $id)
            ->where('concepto_stock_movements.name', $concepto)
            ->orderBy('stock_movements.id')
            ->select('stock_movements.*')
            ->get();
    }

    /**
     * Cantidad de cada articulo en los movimientos de un concepto: `[article_id => suma]`.
     *
     * @param int $id
     * @param string $concepto
     * @return array
     */
    protected function cantidades_por_articulo($id, $concepto)
    {
        $resultado = [];

        foreach ($this->movimientos_de_transferencia($id, $concepto) as $movimiento) {
            $resultado[(int) $movimiento->article_id] = (isset($resultado[(int) $movimiento->article_id]) ? $resultado[(int) $movimiento->article_id] : 0) + (float) $movimiento->amount;
        }

        return $resultado;
    }

    /**
     * Firma de lotes de un movimiento de stock: `[article_lot_id => cantidad]`.
     *
     * @param int $stock_movement_id
     * @return array
     */
    protected function firma_del_movimiento($stock_movement_id)
    {
        $firma = [];

        foreach (DB::table('stock_movement_lots')->where('stock_movement_id', $stock_movement_id)->get() as $fila) {
            $firma[(int) $fila->article_lot_id] = (isset($firma[(int) $fila->article_lot_id]) ? $firma[(int) $fila->article_lot_id] : 0) + (float) $fila->amount;
        }

        return $firma;
    }

    /**
     * Diferencias de una transferencia por tipo: `[tipo => [cantidades...]]`.
     *
     * @param int $id
     * @return array
     */
    protected function diferencias_de($id)
    {
        $resultado = [];

        foreach (DB::table('deposit_movement_differences')->where('deposit_movement_id', $id)->orderBy('id')->get() as $fila) {
            $resultado[$fila->kind][] = (float) $fila->amount;
        }

        return $resultado;
    }

    /**
     * Lo que esta "en camino" segun `GET api/unit-transfers/in-transit`: `['<article_id>:<lote_id|0>' => cantidad]`.
     *
     * @return array
     */
    protected function en_camino()
    {
        $respuesta = $this->getJson('api/unit-transfers/in-transit');

        $respuesta->assertStatus(200);

        $resultado = [];

        foreach ($respuesta->json('models') as $fila) {

            $clave = $fila['article_id'].':'.(empty($fila['article_lot_id']) ? 0 : $fila['article_lot_id']);

            $resultado[$clave] = (isset($resultado[$clave]) ? $resultado[$clave] : 0) + (float) $fila['amount'];
        }

        return $resultado;
    }

    /**
     * Foto de los conteos que ninguna transferencia rechazada puede mover.
     *
     * @return array
     */
    protected function foto_de_conteos()
    {
        $foto = [];

        foreach (['deposit_movements', 'deposit_movement_lines', 'deposit_movement_differences', 'stock_movements', 'article_deposit_movement', 'stock_movement_lots'] as $tabla) {
            $foto[$tabla] = Schema::hasTable($tabla) ? DB::table($tabla)->count() : -1;
        }

        $foto['address_article'] = (float) DB::table('address_article')->sum('amount');
        $foto['article_lot_address'] = (float) DB::table('article_lot_address')->sum('amount');

        return $foto;
    }

    // ------------------------------------------------------------------------------------------
    // Otro dueño
    // ------------------------------------------------------------------------------------------

    /**
     * Arma un segundo dueño con la extension `multiempresa`, dos sucursales y un articulo, y le crea un pedido POR EL ENDPOINT
     * REAL (actuando como el). Vuelve a la sesion del dueño del fixture.
     *
     * @return array  {user, a, b, articulo, id} (id = pedido del otro dueño).
     */
    protected function transferencia_de_otro_duenio()
    {
        $otro = $this->otro_duenio();

        $this->dar_extension_multiempresa($otro);

        $a = $this->crear_sucursal('Depósito ajeno 1', $otro->id);
        $b = $this->crear_sucursal('Depósito ajeno 2', $otro->id);

        $articulo = Article::create(['name' => 'Articulo ajeno', 'user_id' => $otro->id, 'cost' => 10, 'stock' => 0]);

        $this->actuar_como($otro);

        $respuesta = $this->postJson('api/unit-transfers', $this->payload_pedido($a, $b, [[$articulo, 5]]));

        $respuesta->assertStatus(201);

        $this->volver_al_duenio();

        return ['user' => $otro, 'a' => $a, 'b' => $b, 'articulo' => $articulo, 'id' => (int) $respuesta->json('model.id')];
    }

    /**
     * Ejecuta un bloque y devuelve las sentencias SQL que corrio.
     *
     * @param callable $bloque
     * @return array
     */
    protected function sql_de($bloque)
    {
        $consultas = [];
        $grabando = true;

        DB::listen(function ($consulta) use (&$consultas, &$grabando) {

            if ($grabando) {
                $consultas[] = $consulta->sql;
            }
        });

        $bloque();

        $grabando = false;

        return $consultas;
    }

    /**
     * Sentencias de una lista que coinciden con una expresion regular (sin delimitadores).
     *
     * @param array $consultas
     * @param string $patron
     * @return array
     */
    protected function sentencias_que_tocan(array $consultas, $patron)
    {
        $coinciden = [];

        foreach ($consultas as $sql) {

            if (preg_match('/'.$patron.'/i', $sql)) {
                $coinciden[] = $sql;
            }
        }

        return $coinciden;
    }
}
