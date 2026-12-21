<?php

namespace Tests\Feature\CuentaCorriente;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ExtencionEmpresa;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Misión soporte-t250-m82 (ticket 250, Arfren) — CA11b: la nota de crédito de proveedor con `to_pay_id` espera el candado
 * de la cuenta corriente ANTES de leer el destino, y si no lo consigue corta sin crear la NC.
 *
 * Mismo patrón que `7_Los_endpoints_esperan_el_candado_Test`: una SEGUNDA conexión retiene `SELECT ... FOR UPDATE` sobre la
 * fila del proveedor y la del request corre con `innodb_lock_wait_timeout = 1`. Lo que se fija es que:
 *   - el request espere ~1 s y corte con un lock wait timeout sobre `providers` (el candado se toma al entrar);
 *   - la relectura del destino con candado (`SELECT ... FOR UPDATE` sobre `current_acounts`) NO haya corrido antes de
 *     tener el candado de la cuenta: sin el candado nadie lee el saldo pendiente para decidir;
 *   - no quede ninguna NC creada.
 *
 * Es una regresión: pasa hoy (el controlador ignora el destino y ya toma el candado primero) y tiene que seguir pasando
 * cuando el destino se valida.
 *
 * 🔴 Sin DatabaseTransactions: la otra conexión tiene que ver al proveedor, así que los datos se commitean y se borran en
 * tearDown(). El request que se prueba corta y hace rollback, así que no deja nada.
 *
 * @group cuenta-corriente
 */
class Nota_credito_a_compra_espera_el_candado_Test extends TestCase
{
    /** Usuario del fixture de testing (TestingFerreteriaSeeder). */
    const USER_ID = 500;

    /** Slug de la extensión nueva. */
    const SLUG = 'nota_credito_proveedor_a_compra';

    /** La otra conexión, clonada de la default en runtime. */
    const OTRA_CONEXION = 'cc_otro_request_nc_compra';

    /** @var int|null Proveedor creado por el test. */
    protected $proveedor_id = null;

    /** @var int|null Fila del catálogo creada por el test (null si ya existía). */
    protected $extension_creada_id = null;

    /** @var array<int,\Throwable> Excepciones que el handler reportó durante el request. */
    protected $reportadas = [];

    /** @var array<int,string> SQL ejecutado por el request, en orden. */
    protected $sentencias = [];

    /**
     * Autentica al dueño del fixture y deja lista la segunda conexión y el escucha de excepciones reportadas.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.'.self::OTRA_CONEXION => config('database.connections.'.config('database.default'))]);

        $this->actingAs(User::find(self::USER_ID), 'web');

        Event::listen(MessageLogged::class, function ($mensaje) {
            if (isset($mensaje->context['error']) && $mensaje->context['error'] instanceof \Throwable) {
                $this->reportadas[] = $mensaje->context['error'];
            }
        });
    }

    /**
     * Suelta la otra conexión y borra lo que el test commiteó.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        DB::connection(self::OTRA_CONEXION)->rollBack();
        DB::purge(self::OTRA_CONEXION);

        DB::statement('SET SESSION innodb_lock_wait_timeout = 50');

        if (!is_null($this->proveedor_id)) {
            $ids = DB::table('current_acounts')->where('provider_id', $this->proveedor_id)->pluck('id')->all();
            DB::table('pagado_por')->whereIn('debe_id', $ids)->delete();
            DB::table('pagado_por')->whereIn('haber_id', $ids)->delete();
            DB::table('current_acounts')->where('provider_id', $this->proveedor_id)->delete();
            DB::table('credit_accounts')->where('model_name', 'provider')->where('model_id', $this->proveedor_id)->delete();
            DB::table('providers')->where('id', $this->proveedor_id)->delete();
        }

        DB::table('extencion_empresa_user')
            ->where('user_id', self::USER_ID)
            ->whereIn('extencion_empresa_id', DB::table('extencion_empresas')->where('slug', self::SLUG)->pluck('id'))
            ->delete();

        if (!is_null($this->extension_creada_id)) {
            DB::table('extencion_empresas')->where('id', $this->extension_creada_id)->delete();
        }

        parent::tearDown();
    }

    /**
     * Prende la extensión del dueño y deja commiteado un proveedor con tres compras: la cuenta, D1, D2 y D3.
     *
     * @return array [cuenta, d3]
     */
    protected function proveedor_con_tres_compras()
    {
        $extension = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => self::SLUG, 'name' => 'Nota de crédito de proveedor a la compra elegida']);
            $this->extension_creada_id = $extension->id;
        }

        User::find(self::USER_ID)->extencions()->syncWithoutDetaching([$extension->id]);

        $proveedor = Provider::create(['name' => 'zz Proveedor candado NC '.uniqid(), 'user_id' => self::USER_ID, 'status' => 'active']);
        $this->proveedor_id = $proveedor->id;

        CreditAccountHelper::crear_credit_accounts('provider', $proveedor->id, self::USER_ID);

        $cuenta = CreditAccount::where('model_name', 'provider')->where('model_id', $proveedor->id)->where('moneda_id', 1)->first();

        $d3 = null;

        foreach ([[1000, '2026-01-10'], [500, '2026-02-10'], [800, '2026-03-10']] as $i => $fila) {
            $d3 = CurrentAcount::create([
                'credit_account_id' => $cuenta->id,
                'provider_id'       => $proveedor->id,
                'user_id'           => self::USER_ID,
                'moneda_id'         => 1,
                'debe'              => $fila[0],
                'pagandose'         => 0,
                'is_provisorio'     => 0,
                'status'            => 'sin_pagar',
                'detalle'           => 'Compra N°'.(1001 + $i),
                'created_at'        => $fila[1].' 10:00:00',
                'updated_at'        => $fila[1].' 10:00:00',
            ]);
        }

        CurrentAcountHelper::checkSaldos($cuenta->id);

        return [$cuenta, $d3];
    }

    /**
     * La otra conexión toma la fila del proveedor y la retiene; la del request espera 1 s como mucho.
     *
     * @param int $proveedor_id
     * @return void
     */
    protected function otro_request_retiene_la_cuenta_de($proveedor_id)
    {
        $otra = DB::connection(self::OTRA_CONEXION);

        $otra->beginTransaction();
        $otra->select('SELECT id FROM providers WHERE id = ? FOR UPDATE', [$proveedor_id]);

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    /**
     * @test
     */
    public function la_nc_dirigida_espera_el_candado_del_proveedor()
    {
        list($cuenta, $d3) = $this->proveedor_con_tres_compras();

        $notas_antes = DB::table('current_acounts')->where('credit_account_id', $cuenta->id)->where('status', 'nota_credito')->count();

        $this->otro_request_retiene_la_cuenta_de($this->proveedor_id);

        DB::listen(function ($consulta) {
            $this->sentencias[] = $consulta->sql;
        });

        $inicio = microtime(true);

        $respuesta = $this->postJson('api/current-acount/nota-credito', [
            'credit_account_id' => $cuenta->id,
            'model_name'        => 'provider',
            'model_id'          => $this->proveedor_id,
            'form'              => ['nota_credito' => 300, 'description' => 'NC dirigida que espera el candado'],
            'to_pay_id'         => $d3->id,
        ]);

        $segundos = microtime(true) - $inicio;

        $this->assertEquals(500, $respuesta->getStatusCode(), 'La NC tenía que cortar esperando la cuenta: '.$respuesta->getContent());

        $this->assertGreaterThanOrEqual(0.9, $segundos, 'El request no esperó el candado.');

        $esperas = array_filter($this->reportadas, function ($e) {
            return strpos($e->getMessage(), 'Lock wait timeout') !== false
                && stripos($e->getMessage(), 'from `providers`') !== false
                && stripos($e->getMessage(), 'for update') !== false;
        });

        $this->assertNotEmpty($esperas, 'No se reportó un lock wait timeout sobre la fila del proveedor. Reportadas: '.implode(' | ', array_map(function ($e) {
            return substr($e->getMessage(), 0, 200);
        }, $this->reportadas)));

        // Nadie releyó el destino con candado antes de tener el de la cuenta: ninguna lectura FOR UPDATE de movimientos.
        $lecturas_con_candado = array_filter($this->sentencias, function ($sql) {
            return stripos($sql, 'from `current_acounts`') !== false && stripos($sql, 'for update') !== false;
        });

        $this->assertEmpty($lecturas_con_candado, 'El destino se leyó con candado antes de esperar el de la cuenta: '.implode(' | ', $lecturas_con_candado));

        // Y cortó sin escribir: ninguna NC nueva ni imputación.
        $this->assertEquals($notas_antes, DB::table('current_acounts')->where('credit_account_id', $cuenta->id)->where('status', 'nota_credito')->count(), 'La NC que cortó no puede quedar creada.');
        $this->assertEquals(0, DB::table('pagado_por')->whereIn('debe_id', DB::table('current_acounts')->where('credit_account_id', $cuenta->id)->pluck('id'))->count(), 'Ninguna imputación nueva.');
    }
}
