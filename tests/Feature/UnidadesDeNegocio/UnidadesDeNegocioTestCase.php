<?php

namespace Tests\Feature\UnidadesDeNegocio;

use App\Models\Address;
use App\Models\AfipInformation;
use App\Models\Caja;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Contabilidad\ContabilidadTestCase;

/**
 * Base de los tests de "Unidades de negocio / multiempresa" (mision unidades-de-negocio, bloque c1).
 *
 * Extiende `ContabilidadTestCase` (de ahi salen el reloj fijo, `crear_empleado`, `actuar_como`, `crear_cliente_cc`,
 * `venta_de_contado` y `articulo_con_costo`) y suma la extension `multiempresa`, los armadores de sucursales, cajas,
 * puntos de venta y ventas, y las lecturas del tablero.
 *
 * REGLAS DE ESTA BASE
 *  - Cada test crea lo que usa. Las ventas del tablero se insertan directo en `sales` (con `created_at` explicito):
 *    el tablero lee la tabla, no depende de como nacio la venta. La unica venta que nace por el endpoint real es la
 *    de CA11 (Vender no sufre).
 *  - Las unidades se arman por el endpoint real (`POST api/business-units`), no por SQL: asi los tests miden tambien
 *    la asignacion. Sin un GET previo no existe la unidad "Principal", de modo que lo que el test no asigna queda
 *    "sin unidad" (los tres recursos del fixture: 1 sucursal, 3 cajas en saldo 0 y 1 punto de venta).
 *  - `assert_esquema()` es la precondicion de esquema: los tests que miden "no cambia nada" fallan en rojo por la
 *    ausencia de la funcionalidad y no pasan por vacio.
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan no define las claves JSON; salen de aca):
 *
 *  GET api/business-units
 *    -> 200 `{ models: [{id, name, color, address_ids, caja_ids, afip_information_ids}, ...],
 *              sin_unidad: {address_ids, caja_ids, afip_information_ids} }`. Los ids son enteros. La primera lectura
 *    de un dueño sin unidades crea "Principal" con TODAS sus sucursales, cajas y puntos de venta.
 *  POST api/business-units {name, color, address_ids, caja_ids, afip_information_ids}
 *    -> 201 `{ model: {id, name, color, address_ids, caja_ids, afip_information_ids} }`.
 *  PUT api/business-units/{id} (mismo cuerpo) -> 200 `{ model }`. DELETE api/business-units/{id} -> 200.
 *  Errores de negocio: 422 `{ message }`. Sin la extension `multiempresa`: 403.
 *  GET api/business-units/dashboard?desde=AAAA-MM-DD&hasta=AAAA-MM-DD
 *    -> 200 `{ unidades: [{id, name, color, ventas, cajas_pesos, cajas_dolares}, ...],
 *              sin_unidad: {ventas, cajas_pesos, cajas_dolares},
 *              consolidado: {ventas, cajas_pesos, cajas_dolares, deuda_clientes_pesos, deuda_clientes_dolares} }`.
 *    Los importes son numeros (el test compara con tolerancia de un centavo). Desde c3 (cuentas-por-unidad) cada fila de unidad y `sin_unidad` traen tambien `deuda_clientes_pesos` y `deuda_clientes_dolares`.
 *  Tabla `business_units` (id, user_id, name, color, timestamps) y columna `business_unit_id` (null) en `addresses`,
 *  `cajas` y `afip_information`.
 *  Permisos: `unidades_negocio.index` (lectura y tablero) y `unidades_negocio.editar` (alta, edicion y baja).
 *  `ContabilidadRepository::ventas_brutas_por_sucursal($user_id, $desde, $hasta, $filtros = [])` devuelve
 *  `[address_id => total]` (la clave 0 junta las ventas sin sucursal), neto de IVA y en pesos.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class UnidadesDeNegocioTestCase extends ContabilidadTestCase
{
    /** Slug de la extension que gatea todo el modulo. */
    const SLUG_MULTIEMPRESA = 'multiempresa';

    /** Periodo del escenario base del tablero (plan §6). */
    const NOV_DESDE = '2026-11-01';
    const NOV_HASTA = '2026-11-30';

    /** Textos exactos de los 422 (plan §6, CA3 y CA4). */
    const MSG_NOMBRE_VACIO = 'Poné un nombre a la unidad de negocio';
    const MSG_AJENO = 'Hay sucursales, cajas o puntos de venta que no son de este negocio';
    const MSG_UNICA = 'Tiene que quedar al menos una unidad de negocio';
    const MSG_DESDE_MAYOR = 'La fecha desde no puede ser posterior a la fecha hasta';
    const MSG_MAS_DE_UN_ANIO = 'El período no puede superar un año';

    // ------------------------------------------------------------------------------------------
    // Extension y esquema
    // ------------------------------------------------------------------------------------------

    /**
     * Le da la extension `multiempresa` a un dueño (la crea en el catalogo si falta).
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function dar_extension_multiempresa($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG_MULTIEMPRESA)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG_MULTIEMPRESA,
                'name' => 'Unidades de negocio (multiempresa)',
            ]);
        }

        $user->extencions()->syncWithoutDetaching([$extension->id]);
    }

    /**
     * Le saca la extension `multiempresa` a un dueño (precondicion de los tests "sin extension").
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function quitar_extension_multiempresa($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG_MULTIEMPRESA)->first();

        if (!is_null($extension)) {
            $user->extencions()->detach($extension->id);
        }
    }

    /**
     * Precondicion de esquema: existe la tabla `business_units` y la columna `business_unit_id` en las tres tablas
     * de configuracion. Falla con un mensaje claro (rojo por la ausencia de la funcionalidad).
     *
     * @return void
     */
    protected function assert_esquema()
    {
        $this->assertTrue(Schema::hasTable('business_units'), 'Falta la tabla business_units (migracion de unidades de negocio).');

        foreach (['addresses', 'cajas', 'afip_information'] as $tabla) {
            $this->assertTrue(Schema::hasColumn($tabla, 'business_unit_id'), 'Falta la columna business_unit_id en '.$tabla.'.');
        }
    }

    // ------------------------------------------------------------------------------------------
    // Armadores de recursos
    // ------------------------------------------------------------------------------------------

    /**
     * Crea un dueño distinto del del fixture (para probar que no se mezcla ni se toca nada ajeno).
     *
     * @return \App\Models\User
     */
    protected function otro_duenio()
    {
        return User::create([
            'name'         => 'Otro dueño '.uniqid(),
            'company_name' => 'Otro negocio',
            'email'        => 'otro-'.uniqid().'@test.local',
            'password'     => bcrypt('x'),
        ]);
    }

    /**
     * Crea una sucursal (deposito) de un dueño.
     *
     * @param string $nombre
     * @param int|null $user_id  null = dueño del fixture.
     * @return \App\Models\Address
     */
    protected function crear_sucursal($nombre, $user_id = null)
    {
        return Address::create([
            'street'  => $nombre,
            'num'     => (int) Address::max('num') + 1,
            'user_id' => is_null($user_id) ? $this->usuario()->id : $user_id,
        ]);
    }

    /**
     * Crea una caja con un saldo y una moneda dados (sin abrirla: el tablero lee la columna `saldo`).
     *
     * @param string $nombre
     * @param float $saldo
     * @param int|null $moneda_id  2 = dolares; null o 1 = pesos.
     * @param int|null $user_id  null = dueño del fixture.
     * @return \App\Models\Caja
     */
    protected function crear_caja_con_saldo($nombre, $saldo, $moneda_id = null, $user_id = null)
    {
        return Caja::create([
            'name'      => $nombre,
            'num'       => (int) Caja::max('num') + 1,
            'user_id'   => is_null($user_id) ? $this->usuario()->id : $user_id,
            'saldo'     => $saldo,
            'moneda_id' => $moneda_id,
        ]);
    }

    /**
     * Crea un punto de venta (`afip_information`) de un dueño.
     *
     * @param int $numero
     * @param int|null $user_id  null = dueño del fixture.
     * @return \App\Models\AfipInformation
     */
    protected function crear_punto_de_venta($numero, $user_id = null)
    {
        return AfipInformation::create([
            'user_id'     => is_null($user_id) ? $this->usuario()->id : $user_id,
            'punto_venta' => $numero,
            'description' => 'PV '.$numero,
        ]);
    }

    /**
     * Inserta una venta directo en `sales` (sin comprobante ARCA: el neto es el total; moneda pesos).
     *
     * @param int|null $address_id  null = venta sin sucursal.
     * @param float $total
     * @param string $fecha  'Y-m-d'.
     * @param int $terminada  1 = terminada; 0 = no terminada (no suma).
     * @param int|null $user_id  null = dueño del fixture.
     * @return int  id de la venta.
     */
    protected function insertar_venta($address_id, $total, $fecha, $terminada = 1, $user_id = null)
    {
        return DB::table('sales')->insertGetId([
            'user_id'    => is_null($user_id) ? $this->usuario()->id : $user_id,
            'address_id' => $address_id,
            'total'      => $total,
            'terminada'  => $terminada,
            'created_at' => $fecha.' 12:00:00',
            'updated_at' => $fecha.' 12:00:00',
        ]);
    }

    /**
     * Cuenta corriente de un cliente nuevo con el saldo y la moneda dados.
     *
     * @param float $saldo
     * @param int $moneda_id  1 = pesos; 2 = dolares.
     * @param int|null $user_id  null = dueño del fixture.
     * @return void
     */
    protected function crear_deuda_de_cliente($saldo, $moneda_id = 1, $user_id = null)
    {
        $user_id = is_null($user_id) ? $this->usuario()->id : $user_id;

        $cliente = Client::create(['name' => 'zz Cliente deudor '.uniqid(), 'user_id' => $user_id]);

        CreditAccount::create([
            'model_name' => 'client',
            'model_id'   => $cliente->id,
            'moneda_id'  => $moneda_id,
            'user_id'    => $user_id,
            'saldo'      => $saldo,
        ]);
    }

    // ------------------------------------------------------------------------------------------
    // Endpoints
    // ------------------------------------------------------------------------------------------

    /**
     * Cuerpo de alta o edicion de una unidad.
     *
     * @param string $nombre
     * @param array $address_ids
     * @param array $caja_ids
     * @param array $afip_ids
     * @param string $color
     * @return array
     */
    protected function cuerpo_de_unidad($nombre, $address_ids = [], $caja_ids = [], $afip_ids = [], $color = '#0a84ff')
    {
        return [
            'name'                 => $nombre,
            'color'                => $color,
            'address_ids'          => $address_ids,
            'caja_ids'             => $caja_ids,
            'afip_information_ids' => $afip_ids,
        ];
    }

    /**
     * Alta de una unidad por el endpoint real; exige 201 y devuelve el `model`.
     *
     * @param string $nombre
     * @param array $address_ids
     * @param array $caja_ids
     * @param array $afip_ids
     * @return array
     */
    protected function crear_unidad($nombre, $address_ids = [], $caja_ids = [], $afip_ids = [])
    {
        $respuesta = $this->postJson('api/business-units', $this->cuerpo_de_unidad($nombre, $address_ids, $caja_ids, $afip_ids));

        $respuesta->assertStatus(201);

        return $respuesta->json('model');
    }

    /**
     * Ids enteros ordenados (para comparar listas sin depender del orden).
     *
     * @param array|null $ids
     * @return array
     */
    protected function ordenados($ids)
    {
        $ids = array_map('intval', is_null($ids) ? [] : $ids);

        sort($ids);

        return $ids;
    }

    /**
     * Ids de una tabla de configuracion del dueño del fixture.
     *
     * @param string $tabla
     * @param int|null $user_id
     * @return array
     */
    protected function ids_del_duenio($tabla, $user_id = null)
    {
        return $this->ordenados(DB::table($tabla)->where('user_id', is_null($user_id) ? $this->usuario()->id : $user_id)->pluck('id')->all());
    }

    /**
     * Unidad a la que pertenece una fila (columna `business_unit_id`).
     *
     * @param string $tabla  addresses | cajas | afip_information.
     * @param int $id
     * @return int|null
     */
    protected function unidad_de($tabla, $id)
    {
        $valor = DB::table($tabla)->where('id', $id)->value('business_unit_id');

        return is_null($valor) ? null : (int) $valor;
    }

    /**
     * Foto de `business_unit_id` de las tres tablas, completas (todos los dueños).
     *
     * @return array
     */
    protected function foto_de_unidades()
    {
        $foto = [];

        foreach (['addresses', 'cajas', 'afip_information'] as $tabla) {
            $foto[$tabla] = DB::table($tabla)->orderBy('id')->pluck('business_unit_id', 'id')->all();
        }

        return $foto;
    }

    /**
     * Pide el tablero consolidado por el endpoint real.
     *
     * @param string $desde
     * @param string $hasta
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_tablero($desde = self::NOV_DESDE, $hasta = self::NOV_HASTA)
    {
        return $this->getJson('api/business-units/dashboard?desde='.$desde.'&hasta='.$hasta);
    }

    /**
     * Fila de una unidad del tablero por nombre (null si no esta).
     *
     * @param array $tablero  Cuerpo JSON del tablero.
     * @param string $nombre
     * @return array|null
     */
    protected function fila_de($tablero, $nombre)
    {
        foreach ($tablero['unidades'] as $fila) {

            if ($fila['name'] === $nombre) {
                return $fila;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------------------------------
    // Escenario base del tablero (plan §6)
    // ------------------------------------------------------------------------------------------

    /**
     * Arma el escenario base de CA5: sucursales "Depósito Fábrica" (unidad Fábrica) y "Local Centro" (unidad Local) con
     * las ventas del plan, mas el ruido que NO debe sumar (venta del 31/10, venta no terminada y venta de otro dueño).
     * Las unidades se crean por el endpoint real. Devuelve los ids para que cada test agregue lo suyo.
     *
     * @return array  {fabrica, local, id_fabrica, id_local} (ids de sucursal y de unidad).
     */
    protected function armar_escenario_base()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $fabrica = $this->crear_sucursal('Depósito Fábrica');
        $local = $this->crear_sucursal('Local Centro');

        $unidad_fabrica = $this->crear_unidad('Fábrica', [$fabrica->id]);
        $unidad_local = $this->crear_unidad('Local', [$local->id]);

        $this->insertar_venta($fabrica->id, 1500000, '2026-11-05');
        $this->insertar_venta($fabrica->id, 490000, '2026-11-20');
        $this->insertar_venta($local->id, 530000, '2026-11-12');

        /* Ruido: fuera del periodo, no terminada y de otro dueño. */
        $this->insertar_venta($fabrica->id, 777000, '2026-10-31');
        $this->insertar_venta($local->id, 50000, '2026-11-15', 0);

        $otro = $this->otro_duenio();
        $otra_sucursal = $this->crear_sucursal('Sucursal ajena', $otro->id);
        $this->insertar_venta($otra_sucursal->id, 999999, '2026-11-10', 1, $otro->id);

        return [
            'fabrica'    => $fabrica->id,
            'local'      => $local->id,
            'id_fabrica' => (int) $unidad_fabrica['id'],
            'id_local'   => (int) $unidad_local['id'],
        ];
    }
}
