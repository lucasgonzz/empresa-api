<?php

namespace Tests\Feature\Importaciones;

use App\Http\Controllers\Helpers\import_dispatches\ImportDispatchGate;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\Provider;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Contabilidad\LibrosYCierreTestCase;

/**
 * Base de los tests de "Importaciones: despachos con costo puesto" (mision importaciones-despachos, bloque d3).
 *
 * Extiende `LibrosYCierreTestCase` (b2), que a su vez extiende `ContabilidadTestCase` (b1): de ahi salen el reloj
 * (`mover_reloj`), la activacion de la contabilidad, `procesar`, los empleados con permisos, las lecturas de asientos,
 * `proveedor_con_cuit` y `compra_con_alicuotas`. (El plan nombra a `ContabilidadTestCase`; esta es un superconjunto
 * con los armadores de compras con factura que usa CA8.) Aca se suman la extension `importaciones`, el escenario del
 * plan (§6) y los armadores del despacho por el endpoint real.
 *
 * ESCENARIO BASE (plan §6): HOY 2030-06-01; proveedor "Proveedor Exterior" con cuentas corrientes en pesos y dolares;
 * articulos A "Cacao en polvo" (peso 1 kg, costo previo 70.000) y B "Vainilla" (peso 2 kg, costo previo 39.000), ambos
 * sin IVA y con stock 0; despacho N° 30001IC04000123A del 2030-05-10 en dolares, TC 1.000, renglones A 100 u x FOB 80
 * u$s y B 50 u x FOB 40 u$s (FOB 8.000 y 2.000 u$s), deposito del fixture. La cuenta del dueño es Responsable
 * Inscripto (`condicion_iva_precios = RRII`, recupera IVA) salvo que el test pida Monotributista.
 *
 * REGLAS DE ESTA BASE
 *  - Cada test crea lo que usa. Todo se verifica leyendo la BASE, nunca el retorno de un helper.
 *  - Los asientos NO se generan al guardar (los observers con `$afterCommit` no corren dentro de
 *    `DatabaseTransactions`): se disparan con `procesar()`. La contabilidad se activa ANTES del despacho
 *    (`escenario_contable`) el 2030-05-01, asi los asientos del 2030-05-10 y 2030-05-20 caen dentro del ejercicio.
 *  - Las cuentas contables nuevas se identifican por NOMBRE (nacen la primera vez que se usan; su codigo depende de
 *    lo que ya haya en el plan).
 *  - Las tablas se validan con una precondicion de esquema (`assert_esquema()`): los tests que miden "no se toca
 *    nada" fallan en rojo por la ausencia de la funcionalidad y no pasan por vacio.
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan define rutas, mensajes y numeros; las claves JSON son de esta
 * base). Prefijo `api/import-dispatches`, gateado por la extension `importaciones`; los importes son numeros; las
 * fechas 'Y-m-d' (los tests miran los primeros 10 caracteres). Errores: 422 con `message`; 403 con `message`; 404.
 *
 *  GET import-dispatches?status=&desde=&hasta=  -> `models`: despachos del dueño (id, number, dispatch_date, status...).
 *  GET import-dispatches/{id}                    -> `model` (fullModel): cabecera, `items` y `costs` con los mismos
 *      nombres de campo del alta mas `id`, y `provider_order_id`.
 *  POST import-dispatches                        -> 201 `model`. Cuerpo: number, dispatch_date, provider_id,
 *      moneda_id (1|2), exchange_rate, allocation_method ('value'|'weight'), address_id, notes,
 *      items[{article_id, amount, fob_unit, unit_weight, lot_code, lot_expiration_date, update_cost}],
 *      costs[{type, description, provider_id, moneda_id, amount, vat, vat_perception, income_tax_perception,
 *      iibb_perception}]. El alta solo GUARDA: el reparto por peso sin peso se rechaza en `preview` y en `settle`.
 *  PUT import-dispatches/{id}                    -> 200 `model`. Mismo cuerpo que el alta; los renglones llevan su `id`
 *      (los que vienen de GET); `costs` REEMPLAZA la lista (sin `id` = gasto nuevo; el que no viene se borra).
 *  POST import-dispatches/{id}/preview           -> 200, sin escribir nada: `rows` [{article_id, amount, fob_pesos,
 *      allocated_cost, total_cost, unit_cost, current_cost}], `totals` {fob_pesos, allocated_cost, total_cost},
 *      `credits` {vat, vat_perception, income_tax_perception, iibb_perception} y `price_warnings` (las `rows` del aviso
 *      de precio de compras o null si el dueño no tiene `aviso_precio_compras`).
 *  POST import-dispatches/{id}/settle {settled_at} -> 200 `model` (status `settled`).
 *  POST import-dispatches/{id}/undo-settlement   -> 200 `model` (status `in_transit`).
 *  DELETE import-dispatches/{id}                 -> 200.
 *
 *  Tablas: `import_dispatches` (user_id, number, dispatch_date, provider_id, moneda_id, exchange_rate,
 *  allocation_method, address_id, status, provider_order_id, notes), `import_dispatch_items` (user_id,
 *  import_dispatch_id, article_id, amount, fob_unit, unit_weight, lot_code, lot_expiration_date, update_cost,
 *  allocated_cost, unit_cost), `import_dispatch_costs` (user_id, import_dispatch_id, type, ...),
 *  `import_dispatch_settlements` (user_id, import_dispatch_id, settled_at, total_cost) y
 *  `provider_orders.import_dispatch_id`. Asientos: `journal_entries.source_type` = 'provider_orders' (la compra
 *  generada), 'import_dispatches' (el registro de los gastos) e 'import_dispatch_settlements' (la liquidacion).
 *  Compuerta: `ImportDispatchGate::owner_enabled($owner)` con `ImportDispatchGate::forget()` (los tests la llaman al
 *  dar o quitar la extension).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class ImportacionesTestCase extends LibrosYCierreTestCase
{
    /** Slug de la extension que gatea todo el modulo. */
    const SLUG_IMPORTACIONES = 'importaciones';

    /** Numero oficial del despacho del escenario base. */
    const NUMERO = '30001IC04000123A';

    /** Fecha del despacho del escenario base. */
    const FECHA_DESPACHO = '2030-05-10';

    /** Nombres de las cuentas que nacen la primera vez que se usan (plan §2, "Asientos"). */
    const CUENTA_TRANSITO = 'Mercadería en tránsito (importaciones)';
    const CUENTA_IVA_IMPORTACION = 'IVA crédito fiscal de importación';
    const CUENTA_PERCEPCION_IVA = 'Percepciones de IVA en aduana';
    const CUENTA_PERCEPCION_GANANCIAS = 'Percepciones de Ganancias sufridas';
    const CUENTA_PERCEPCION_IIBB = 'Percepciones de IIBB en aduana';

    /** Nombres de las cuentas que el plan por defecto ya trae. */
    const CUENTA_MERCADERIAS = 'Mercaderías';
    const CUENTA_PROVEEDORES = 'Proveedores';
    const CUENTA_CAJA_A_IMPUTAR = 'Movimientos de caja a imputar';

    /**
     * Proveedor del exterior del escenario.
     *
     * @var \App\Models\Provider|null
     */
    protected $proveedor_exterior = null;

    /**
     * Articulo A "Cacao en polvo".
     *
     * @var \App\Models\Article|null
     */
    protected $articulo_a = null;

    /**
     * Articulo B "Vainilla".
     *
     * @var \App\Models\Article|null
     */
    protected $articulo_b = null;

    // ------------------------------------------------------------------------------------------
    // Extension, condicion fiscal y esquema
    // ------------------------------------------------------------------------------------------

    /**
     * Descarta la lista memorizada de dueños con la extension, si la clase de la compuerta ya existe (contrato:
     * `ImportDispatchGate::forget()`, igual que `AccountingGate::forget()`).
     *
     * @return void
     */
    protected function olvidar_el_gate_de_importaciones()
    {
        if (class_exists(ImportDispatchGate::class)) {
            ImportDispatchGate::forget();
        }
    }

    /**
     * Le da la extension `importaciones` a un dueño (la crea en el catalogo si falta) y limpia la compuerta.
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function dar_extension_importaciones($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG_IMPORTACIONES)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG_IMPORTACIONES,
                'name' => 'Importaciones',
            ]);
        }

        $user->extencions()->syncWithoutDetaching([$extension->id]);

        $this->recargar_extensiones_de_la_sesion();
        $this->olvidar_el_gate_de_importaciones();
    }

    /**
     * Le saca la extension `importaciones` a un dueño (precondicion de los tests "sin extension") y limpia la
     * compuerta.
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function quitar_extension_importaciones($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG_IMPORTACIONES)->first();

        if (!is_null($extension)) {
            $user->extencions()->detach($extension->id);
        }

        $this->recargar_extensiones_de_la_sesion();
        $this->olvidar_el_gate_de_importaciones();
    }

    /**
     * Le da al dueño la extension `aviso_precio_compras` (aviso de precio, f1).
     *
     * @return void
     */
    protected function dar_extension_aviso_de_precio()
    {
        $extension = ExtencionEmpresa::where('slug', 'aviso_precio_compras')->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate([
                'slug' => 'aviso_precio_compras',
                'name' => 'Aviso de precio en compras',
            ]);
        }

        $this->usuario()->extencions()->syncWithoutDetaching([$extension->id]);

        $this->recargar_extensiones_de_la_sesion();
    }

    /**
     * Le saca al dueño la extension `aviso_precio_compras`.
     *
     * @return void
     */
    protected function quitar_extension_aviso_de_precio()
    {
        $extension = ExtencionEmpresa::where('slug', 'aviso_precio_compras')->first();

        if (!is_null($extension)) {
            $this->usuario()->extencions()->detach($extension->id);
        }

        $this->recargar_extensiones_de_la_sesion();
    }

    /**
     * Recarga las extensiones del usuario de la sesion (el middleware lee la relacion cacheada en la instancia).
     *
     * @return void
     */
    protected function recargar_extensiones_de_la_sesion()
    {
        if (auth()->user()) {
            auth()->user()->load('extencions');
        }
    }

    /**
     * Fija la condicion fiscal del dueño del fixture: 'RRII' (recupera IVA) o 'MT' (Monotributista: el IVA es
     * costo). Se escribe directo en la base, igual que `ComprasTestCase::set_condicion_iva`.
     *
     * @param string $condicion  'RRII' | 'MT'
     * @return void
     */
    protected function fijar_condicion_iva($condicion)
    {
        DB::table('users')->where('id', $this->usuario()->id)->update(['condicion_iva_precios' => $condicion, 'usar_condicion_fiscal_en_costeo' => 1]);

        if (auth()->user()) {
            auth()->user()->refresh();
        }
    }

    /**
     * Precondicion de esquema: las cuatro tablas y la columna de la compra existen. Los tests que miden "no se toca
     * nada" la llaman primero para fallar en rojo por la ausencia de la funcionalidad, no pasar por vacio.
     *
     * @return void
     */
    protected function assert_esquema()
    {
        foreach (['import_dispatches', 'import_dispatch_items', 'import_dispatch_costs', 'import_dispatch_settlements'] as $tabla) {
            $this->assertTrue(Schema::hasTable($tabla), 'Falta la tabla '.$tabla.' (migraciones de importaciones).');
        }

        $this->assertTrue(Schema::hasColumn('provider_orders', 'import_dispatch_id'), 'Falta provider_orders.import_dispatch_id.');
    }

    // ------------------------------------------------------------------------------------------
    // Escenarios
    // ------------------------------------------------------------------------------------------

    /**
     * Arma el escenario base sin contabilidad: dueño Responsable Inscripto con la extension `importaciones`,
     * proveedor del exterior y los articulos A y B (B puede quedar sin peso).
     *
     * @param bool $b_con_peso  false = Vainilla sin peso (para el reparto por peso incompleto).
     * @return void
     */
    protected function escenario_importacion($b_con_peso = true)
    {
        $this->fijar_condicion_iva('RRII');
        $this->dar_extension_importaciones();

        $this->proveedor_exterior = $this->crear_proveedor_cc('Proveedor Exterior');

        $this->articulo_a = $this->crear_articulo_importado('Cacao en polvo', 70000, 1);
        $this->articulo_b = $this->crear_articulo_importado('Vainilla', 39000, $b_con_peso ? 2 : null);
    }

    /**
     * Idem `escenario_importacion` con la contabilidad ya activa desde el 2030-05-01 y el reloj en HOY (2030-06-01).
     *
     * @param bool $b_con_peso
     * @return void
     */
    protected function escenario_contable_de_importacion($b_con_peso = true)
    {
        $this->mover_reloj('2030-05-01');

        $this->activar_contabilidad();

        $this->escenario_importacion($b_con_peso);

        $this->mover_reloj('2030-06-01');
    }

    /**
     * Articulo propio del escenario: costo previo, stock 0, sin IVA y con el peso indicado.
     *
     * @param string $nombre
     * @param float $costo
     * @param float|null $peso  Kilos por unidad o null.
     * @return \App\Models\Article
     */
    protected function crear_articulo_importado($nombre, $costo, $peso)
    {
        $articulo = $this->crear_articulo($nombre, ['cost' => $costo, 'stock' => 0]);

        DB::table('articles')->where('id', $articulo->id)->update(['peso' => $peso, 'cost_in_dollars' => 0]);

        return $articulo->fresh();
    }

    /**
     * Renglon del despacho tal como lo manda la SPA.
     *
     * @param \App\Models\Article $articulo
     * @param float $cantidad
     * @param float $fob_unitario  En la moneda del despacho.
     * @param array $extra  Claves a pisar (lot_code, lot_expiration_date, update_cost, unit_weight).
     * @return array
     */
    protected function renglon_de_despacho($articulo, $cantidad, $fob_unitario, $extra = [])
    {
        return array_merge([
            'article_id'          => $articulo->id,
            'amount'              => $cantidad,
            'fob_unit'            => $fob_unitario,
            'unit_weight'         => is_null($articulo->peso) ? null : (float) $articulo->peso,
            'lot_code'            => null,
            'lot_expiration_date' => null,
            'update_cost'         => 1,
        ], $extra);
    }

    /**
     * Gasto del despacho (neto es costo; IVA y percepciones son credito).
     *
     * @param string $tipo  freight | insurance | duties | statistics_fee | customs_broker | other
     * @param float $neto
     * @param array $extra  Claves a pisar (moneda_id, vat, vat_perception, income_tax_perception, iibb_perception).
     * @return array
     */
    protected function gasto($tipo, $neto, $extra = [])
    {
        return array_merge([
            'type'                  => $tipo,
            'description'           => null,
            'provider_id'           => null,
            'moneda_id'             => 1,
            'amount'                => $neto,
            'vat'                   => 0,
            'vat_perception'        => 0,
            'income_tax_perception' => 0,
            'iibb_perception'       => 0,
        ], $extra);
    }

    /**
     * Gastos del escenario CA4: flete 1.000.000; derechos 1.000.000 con IVA 2.100.000, percepcion de IVA 600.000 y de
     * Ganancias 600.000; tasa de estadistica 300.000; despachante 200.000 con IVA 42.000.
     *
     * @return array
     */
    protected function gastos_completos()
    {
        return [
            $this->gasto('freight', 1000000),
            $this->gasto('duties', 1000000, ['vat' => 2100000, 'vat_perception' => 600000, 'income_tax_perception' => 600000]),
            $this->gasto('statistics_fee', 300000),
            $this->gasto('customs_broker', 200000, ['vat' => 42000]),
        ];
    }

    /**
     * Cuerpo del alta del despacho del escenario base, con los cambios que pida el test.
     *
     * @param array $cambios  Claves a pisar (items, costs, allocation_method, exchange_rate...).
     * @return array
     */
    protected function cuerpo_de_despacho($cambios = [])
    {
        $base = [
            'number'            => self::NUMERO,
            'dispatch_date'     => self::FECHA_DESPACHO,
            'provider_id'       => $this->proveedor_exterior->id,
            'moneda_id'         => 2,
            'exchange_rate'     => 1000,
            'allocation_method' => 'value',
            'address_id'        => $this->sucursal()->id,
            'notes'             => null,
            'items'             => [
                $this->renglon_de_despacho($this->articulo_a, 100, 80),
                $this->renglon_de_despacho($this->articulo_b, 50, 40),
            ],
            'costs'             => [],
        ];

        return array_merge($base, $cambios);
    }

    /**
     * Da de alta un despacho por el endpoint real y devuelve el `model` de la respuesta.
     *
     * @param array $cambios  Claves a pisar del escenario base.
     * @return array
     */
    protected function crear_despacho($cambios = [])
    {
        $respuesta = $this->postJson('api/import-dispatches', $this->cuerpo_de_despacho($cambios));

        $respuesta->assertStatus(201);

        $modelo = $respuesta->json('model');

        $this->assertNotEmpty($modelo['id'], 'El alta devuelve el id del despacho.');

        return $modelo;
    }

    /**
     * Vista previa del reparto de un despacho (`POST import-dispatches/{id}/preview`).
     *
     * @param int $id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function vista_previa($id)
    {
        return $this->postJson('api/import-dispatches/'.$id.'/preview', []);
    }

    /**
     * Liquida un despacho (`POST import-dispatches/{id}/settle`).
     *
     * @param int $id
     * @param string $fecha  'Y-m-d' de la liquidacion.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function liquidar($id, $fecha = '2030-05-20')
    {
        return $this->postJson('api/import-dispatches/'.$id.'/settle', ['settled_at' => $fecha]);
    }

    /**
     * Edita un despacho en transito por el endpoint real: toma el `model` que devuelve GET, le aplica los cambios y lo
     * manda de vuelta con PUT (como hace la SPA).
     *
     * @param int $id
     * @param array $cambios  Claves de la cabecera a pisar; `items` y `costs` reemplazan la lista completa.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function editar_despacho($id, $cambios = [])
    {
        $actual = $this->getJson('api/import-dispatches/'.$id);

        $actual->assertStatus(200);

        $modelo = $actual->json('model');

        $cuerpo = [
            'number'            => $modelo['number'],
            'dispatch_date'     => substr((string) $modelo['dispatch_date'], 0, 10),
            'provider_id'       => $modelo['provider_id'],
            'moneda_id'         => $modelo['moneda_id'],
            'exchange_rate'     => (float) $modelo['exchange_rate'],
            'allocation_method' => $modelo['allocation_method'],
            'address_id'        => $modelo['address_id'],
            'notes'             => $modelo['notes'],
            'items'             => $modelo['items'],
            'costs'             => $modelo['costs'],
        ];

        return $this->putJson('api/import-dispatches/'.$id, array_merge($cuerpo, $cambios));
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base
    // ------------------------------------------------------------------------------------------

    /**
     * Fila de la compra que genero un despacho (por la marca `import_dispatch_id`).
     *
     * @param int $despacho_id
     * @return object|null
     */
    protected function compra_del_despacho($despacho_id)
    {
        return DB::table('provider_orders')->where('import_dispatch_id', $despacho_id)->first();
    }

    /**
     * Fecha 'Y-m-d' de un valor de la base.
     *
     * @param mixed $valor
     * @return string
     */
    protected function dia($valor)
    {
        return substr((string) $valor, 0, 10);
    }

    /**
     * Fila del despacho.
     *
     * @param int $despacho_id
     * @return object|null
     */
    protected function despacho($despacho_id)
    {
        return DB::table('import_dispatches')->where('id', $despacho_id)->first();
    }

    /**
     * Fila de la cuenta corriente en dolares del proveedor del exterior.
     *
     * @return object
     */
    protected function cuenta_en_dolares_del_exterior()
    {
        $cuenta = DB::table('credit_accounts')
            ->where('model_name', 'provider')
            ->where('model_id', $this->proveedor_exterior->id)
            ->where('moneda_id', 2)
            ->first();

        $this->assertNotNull($cuenta, 'El proveedor del exterior tiene que tener cuenta corriente en dolares.');

        return $cuenta;
    }

    /**
     * Saldo de la cuenta corriente en dolares del proveedor del exterior, leido de la base.
     *
     * @return float
     */
    protected function saldo_en_dolares_del_exterior()
    {
        return (float) $this->cuenta_en_dolares_del_exterior()->saldo;
    }

    /**
     * Fila de la vista previa para un articulo (falla si no vino).
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param \App\Models\Article $articulo
     * @return array
     */
    protected function fila_de_vista_previa($respuesta, $articulo)
    {
        $filas = $respuesta->json('rows');

        $this->assertIsArray($filas, 'La vista previa tiene que traer la lista `rows`.');

        foreach ($filas as $fila) {

            if ((int) $fila['article_id'] === (int) $articulo->id) {
                return $fila;
            }
        }

        $this->fail('La vista previa no trae el articulo '.$articulo->name.'.');
    }

    /**
     * Verifica la fila de la vista previa de un articulo: FOB en pesos, gasto asignado, total y unitario puestos.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param \App\Models\Article $articulo
     * @param float $fob_pesos
     * @param float $asignado
     * @param float $total
     * @param float $unitario
     * @return void
     */
    protected function assert_fila($respuesta, $articulo, $fob_pesos, $asignado, $total, $unitario)
    {
        $fila = $this->fila_de_vista_previa($respuesta, $articulo);

        $this->assertEqualsWithDelta($fob_pesos, (float) $fila['fob_pesos'], self::DELTA, $articulo->name.': FOB en pesos');
        $this->assertEqualsWithDelta($asignado, (float) $fila['allocated_cost'], self::DELTA, $articulo->name.': gasto asignado');
        $this->assertEqualsWithDelta($total, (float) $fila['total_cost'], self::DELTA, $articulo->name.': costo total puesto');
        $this->assertEqualsWithDelta($unitario, (float) $fila['unit_cost'], 0.0001, $articulo->name.': costo unitario puesto');
    }

    /**
     * Costo (`articles.cost`) del articulo leido de la base.
     *
     * @param \App\Models\Article $articulo
     * @return float
     */
    protected function costo_de($articulo)
    {
        return (float) DB::table('articles')->where('id', $articulo->id)->value('cost');
    }

    /**
     * Monto unitario del recargo de un articulo por tipo (`article_surchages.tipo`), o null si no hay.
     *
     * @param \App\Models\Article $articulo
     * @param string $tipo  transporte | seguro | arancel_importacion | otro
     * @return float|null
     */
    protected function recargo_de($articulo, $tipo)
    {
        $monto = DB::table('article_surchages')->where('article_id', $articulo->id)->where('tipo', $tipo)->value('amount');

        return is_null($monto) ? null : (float) $monto;
    }

    /**
     * Cantidad de filas de las tablas del modulo y de compras del dueño (para probar "no se escribio nada").
     *
     * @param int|null $user_id  null = dueño del fixture.
     * @return array
     */
    protected function foto_de_importaciones($user_id = null)
    {
        $user_id = is_null($user_id) ? $this->usuario()->id : $user_id;

        return [
            'despachos'     => DB::table('import_dispatches')->where('user_id', $user_id)->count(),
            'renglones'     => DB::table('import_dispatch_items')->where('user_id', $user_id)->count(),
            'gastos'        => DB::table('import_dispatch_costs')->where('user_id', $user_id)->count(),
            'liquidaciones' => DB::table('import_dispatch_settlements')->where('user_id', $user_id)->count(),
            'compras'       => DB::table('provider_orders')->where('user_id', $user_id)->count(),
        ];
    }

    /**
     * Cantidad de movimientos de stock de los dos articulos del escenario.
     *
     * @return int
     */
    protected function cantidad_de_movimientos_a_y_b()
    {
        return DB::table('stock_movements')->whereIn('article_id', [$this->articulo_a->id, $this->articulo_b->id])->count();
    }

    /**
     * Marca un articulo como "maneja lotes" directo en la base (el motor de lotes no pide la extension).
     *
     * @param \App\Models\Article $articulo
     * @return void
     */
    protected function activar_lotes_del_articulo($articulo)
    {
        DB::table('articles')->where('id', $articulo->id)->update(['usa_lotes' => 1]);
    }

    /**
     * Saldo total de un lote (suma de sus depositos), leido de la base.
     *
     * @param int $lote_id
     * @return float
     */
    protected function saldo_del_lote($lote_id)
    {
        return (float) DB::table('article_lot_address')->where('article_lot_id', $lote_id)->sum('amount');
    }

    /**
     * Lote de un articulo por codigo (fila de la base) o null.
     *
     * @param \App\Models\Article $articulo
     * @param string $codigo
     * @return object|null
     */
    protected function lote_de($articulo, $codigo)
    {
        return DB::table('article_lots')->where('article_id', $articulo->id)->where('code', $codigo)->first();
    }

    // ------------------------------------------------------------------------------------------
    // Asientos
    // ------------------------------------------------------------------------------------------

    /**
     * Lineas de un asiento como `[nombre_de_cuenta => ['code', 'debit', 'credit']]` (si una cuenta aparece en dos
     * lineas del mismo asiento las suma).
     *
     * @param int $asiento_id
     * @return array
     */
    protected function lineas_por_nombre($asiento_id)
    {
        $filas = DB::table('journal_entry_lines')
            ->join('accounting_accounts', 'accounting_accounts.id', '=', 'journal_entry_lines.accounting_account_id')
            ->where('journal_entry_lines.journal_entry_id', $asiento_id)
            ->select('accounting_accounts.code', 'accounting_accounts.name', 'journal_entry_lines.debit', 'journal_entry_lines.credit')
            ->get();

        $resultado = [];

        foreach ($filas as $fila) {

            if (!isset($resultado[$fila->name])) {
                $resultado[$fila->name] = ['code' => $fila->code, 'debit' => 0.0, 'credit' => 0.0];
            }

            $resultado[$fila->name]['debit'] += (float) $fila->debit;
            $resultado[$fila->name]['credit'] += (float) $fila->credit;
        }

        return $resultado;
    }

    /**
     * Verifica que un asiento tenga EXACTAMENTE las lineas esperadas, por nombre de cuenta, y que balancee.
     *
     * @param int $asiento_id
     * @param array $esperado  [nombre_de_cuenta => [debe, haber]]
     * @param string $contexto
     * @return void
     */
    protected function assert_lineas_por_nombre($asiento_id, $esperado, $contexto)
    {
        $reales = $this->lineas_por_nombre($asiento_id);

        $nombres_esperados = array_keys($esperado);
        $nombres_reales = array_keys($reales);

        sort($nombres_esperados);
        sort($nombres_reales);

        $this->assertEquals($nombres_esperados, $nombres_reales, $contexto.': cuentas distintas a las esperadas.');

        foreach ($esperado as $nombre => $importes) {

            $this->assertEqualsWithDelta($importes[0], $reales[$nombre]['debit'], self::DELTA, $contexto.': debe de '.$nombre);
            $this->assertEqualsWithDelta($importes[1], $reales[$nombre]['credit'], self::DELTA, $contexto.': haber de '.$nombre);
        }

        $this->assert_balancea($asiento_id);
    }

    /**
     * Asiento vigente (unico) de un origen; falla si no hay exactamente uno.
     *
     * @param string $tipo  Nombre de la tabla del origen.
     * @param int $id
     * @return object
     */
    protected function asiento_vigente_de($tipo, $id)
    {
        $activos = $this->activos_de($tipo, $id);

        $this->assertCount(1, $activos, 'El origen '.$tipo.' #'.$id.' tiene que tener exactamente un asiento vigente.');

        return $activos[0];
    }

    /**
     * Cantidad de asientos de un origen con un estado.
     *
     * @param string $tipo
     * @param int $id
     * @param string $estado  'active' | 'reversed' | 'reversal'
     * @return int
     */
    protected function cantidad_de_asientos($tipo, $id, $estado)
    {
        return $this->asientos_de($tipo, $id)->where('status', $estado)->count();
    }

    /**
     * Saldo (debe - haber) de una cuenta del dueño por nombre sumando todas sus lineas; 0 si la cuenta no existe.
     *
     * @param string $nombre
     * @return float
     */
    protected function saldo_por_nombre($nombre)
    {
        return $this->saldo_de_cuenta_id($this->cuenta_id_por_nombre($nombre));
    }

    /**
     * Cantidad de cuentas del plan del dueño.
     *
     * @param int|null $user_id  null = dueño del fixture.
     * @return int
     */
    protected function cantidad_de_cuentas($user_id = null)
    {
        $user_id = is_null($user_id) ? $this->usuario()->id : $user_id;

        return DB::table('accounting_accounts')->where('user_id', $user_id)->count();
    }

    /**
     * Cantidad de cuentas de importacion que tiene el plan del dueño (por nombre).
     *
     * @return int
     */
    protected function cantidad_de_cuentas_de_importacion()
    {
        return DB::table('accounting_accounts')
            ->where('user_id', $this->usuario()->id)
            ->whereIn('name', [
                self::CUENTA_TRANSITO,
                self::CUENTA_IVA_IMPORTACION,
                self::CUENTA_PERCEPCION_IVA,
                self::CUENTA_PERCEPCION_GANANCIAS,
                self::CUENTA_PERCEPCION_IIBB,
            ])
            ->count();
    }

    // ------------------------------------------------------------------------------------------
    // Otros dueños
    // ------------------------------------------------------------------------------------------

    /**
     * Crea otro dueño con un proveedor, un articulo y un despacho propios (armado directo en la base: ningun
     * endpoint lo produce para un dueño que no es el de la sesion), para los tests de aislamiento.
     *
     * @return array  ['user' => User, 'provider' => Provider, 'article' => Article, 'dispatch_id' => int]
     */
    protected function otro_duenio_con_despacho()
    {
        $otro = User::create([
            'name'         => 'Otro dueño '.uniqid(),
            'company_name' => 'Comercio ajeno',
            'email'        => 'ajeno-'.uniqid().'@test.local',
            'password'     => bcrypt('x'),
        ]);

        $proveedor = Provider::create(['name' => 'Proveedor ajeno '.uniqid(), 'user_id' => $otro->id, 'status' => 'active']);

        $articulo = Article::create(['name' => 'Articulo ajeno '.uniqid(), 'user_id' => $otro->id, 'cost' => 100, 'percentage_gain' => 50]);

        $ahora = Carbon::now();

        $despacho_id = DB::table('import_dispatches')->insertGetId([
            'user_id'           => $otro->id,
            'number'            => 'AJENO-0001',
            'dispatch_date'     => self::FECHA_DESPACHO,
            'provider_id'       => $proveedor->id,
            'moneda_id'         => 2,
            'exchange_rate'     => 1000,
            'allocation_method' => 'value',
            'status'            => 'in_transit',
            'created_at'        => $ahora,
            'updated_at'        => $ahora,
        ]);

        return ['user' => $otro, 'provider' => $proveedor, 'article' => $articulo, 'dispatch_id' => (int) $despacho_id];
    }
}
