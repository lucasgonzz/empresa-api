<?php

namespace Tests\Feature\Compras;

use App\Http\Controllers\Helpers\providerOrder\FacturaDeCompraHelper;
use App\Models\CurrentAcount;
use App\Models\Iva;
use App\Models\Provider;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderAfipTicket;
use App\Models\ProviderOrderAfipTicketIva;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Misión `soporte-t243-m79` (ticket de soporte #243, Ferretotal) — el comando
 * `soporte:reparar-facturas-de-compra-movidas`, que revisa `audit_logs`, separa las facturas de compra
 * que el defecto reubicó (con certeza) de las dudosas, y las devuelve a su compra con respaldo,
 * huella y reversión.
 *
 * Cómo se produce el defecto en estos tests: el endpoint ya arreglado no lo genera, así que se
 * simula con lo que dejó en producción:
 *   1. La factura se crea por el endpoint, con su alta auditada de verdad.
 *   2. `UPDATE provider_order_afip_tickets SET provider_order_id = destino` (query builder).
 *   3. Una fila de `audit_logs` con el `PUT api/provider-order-afip-ticket/{id}` y
 *      `old_values`/`new_values` con el `provider_order_id`, tal como la deja el listener.
 *   4. `FacturaDeCompraHelper::recalcular_compra()` de las dos compras (estado "con el defecto").
 *
 * La línea de tiempo es coherente: todo lo que arma el escenario se retrocede a T0 (hace 3 horas),
 * la reubicación va a T1 (hace 2 horas) y lo que ocurre "después" va a T2 (hace 1 hora).
 *
 * Contrato de la salida que fijan estos tests (el comando escribe texto en español):
 *   - una línea por factura candidata que empieza con su estado (`REPARABLE`, `YA_EN_ORIGEN`,
 *     `FACTURA_BORRADA`, `AMBIGUO:<motivo>`) e incluye id de la factura, importe y número de la
 *     compra de origen y de destino;
 *   - contadores como `vínculos iniciales=N`, `reubicaciones=N`, `facturas candidatas=N`;
 *   - un `RESUMEN … reparables=N ambiguas=M huella=<sha256>`.
 *
 * Los comandos corren SIN sesión (`Auth::forgetGuards()`), como en la consola del servidor.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types,
 * promoción de constructor, readonly, enum ni #[...].
 *
 * @group compras
 */
class Comando_Reparar_Facturas_De_Compra_Movidas_Test extends ComprasTestCase
{
    /** Nombre del comando bajo prueba. */
    const COMANDO = 'soporte:reparar-facturas-de-compra-movidas';

    /** Tolerancia de las comparaciones de plata (las columnas son decimal(x,2)). */
    const DELTA = 0.01;

    /** Clase de modelo tal como la guarda `audit_logs.auditable_type`. */
    const TIPO_FACTURA = 'App\Models\ProviderOrderAfipTicket';

    /** @var array<int,int> Compras creadas por el test en curso. */
    protected $compras_creadas = [];

    /** @var array<int,int> Facturas creadas por el test en curso. */
    protected $facturas_creadas = [];

    /** @var array<int,int> Usuarios creados a mano por el test en curso. */
    protected $usuarios_creados = [];

    /** @var array<int,string> Archivos temporales (respaldos) que el tearDown borra. */
    protected $archivos_temporales = [];

    /** @var int Último id de `audit_logs` antes de armar el escenario (para retroceder lo creado). */
    protected $audit_id_inicial = 0;

    /** @var \App\Models\ProviderOrder Compra A (proveedor Rosario). */
    protected $compra_a;

    /** @var \App\Models\ProviderOrder Compra B (proveedor Buenos Aires). */
    protected $compra_b;

    /** @var \App\Models\ProviderOrderAfipTicket Factura FA (de A; la que el defecto lleva a B). */
    protected $factura_a;

    /** @var \App\Models\ProviderOrderAfipTicket Factura FB (de B). */
    protected $factura_b;

    /** @var \App\Models\ProviderOrderAfipTicketIva Alícuota de FA. */
    protected $alicuota_a;

    /** @var array<string,float|null> Saldos de las cuentas de A y B antes de simular el defecto. */
    protected $saldos_antes_del_defecto = [];

    /* ------------------------------------------------------------------ */
    /* Línea de tiempo                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Momento a `$horas` horas atrás, como texto de la base.
     *
     * @param  float  $horas
     * @return string
     */
    protected function hace($horas)
    {
        return Carbon::now()->subMinutes((int) round($horas * 60))->format('Y-m-d H:i:s');
    }

    /* ------------------------------------------------------------------ */
    /* Armado del escenario (por los endpoints reales)                     */
    /* ------------------------------------------------------------------ */

    /**
     * Id del dueño del comercio del fixture (el usuario autenticado por `EmpresaTestCase`).
     *
     * @return int
     */
    protected function dueno_id()
    {
        $usuario = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->assertNull($usuario->owner_id, 'El usuario del fixture tiene que ser un dueño (owner_id null).');

        return (int) $usuario->id;
    }

    /**
     * Crea una compra manual por el endpoint real.
     *
     * @param  int                  $provider_id
     * @param  array<string,mixed>  $overrides
     * @return \App\Models\ProviderOrder
     */
    protected function crear_compra($provider_id, $overrides = [])
    {
        $payload = $this->payload_compra(array_merge([
            'provider_id'                            => $provider_id,
            'modo_facturacion'                       => 'manual',
            'update_prices'                          => 0,
            'update_stock'                           => 0,
            'total_with_iva'                         => 0,
            'generate_current_acount'                => 1,
            'total_from_provider_order_afip_tickets' => 1,
            'articles'                               => [$this->item('Marco para cama', 1000, 1)],
        ], $overrides));

        $response = $this->postJson('api/provider-order', $payload);

        $response->assertStatus(201);

        $this->compras_creadas[] = $response->json('model.id');

        return ProviderOrder::find($response->json('model.id'));
    }

    /**
     * Compra "suelta" para los casos ambiguos: sin cuenta corriente y sin sumar facturas, así ningún
     * recálculo la toca y la regla `sin_cuenta_corriente` no interviene.
     *
     * @return \App\Models\ProviderOrder
     */
    protected function crear_compra_suelta()
    {
        return $this->crear_compra($this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO)->id, [
            'generate_current_acount'                => 0,
            'total_from_provider_order_afip_tickets' => 0,
        ]);
    }

    /**
     * Crea una factura (con `model_id` de una compra, o sin él para un alta temporal).
     *
     * @param  int|null             $provider_order_id
     * @param  array<string,mixed>  $overrides
     * @return \App\Models\ProviderOrderAfipTicket
     */
    protected function crear_factura($provider_order_id, $overrides = [])
    {
        $cuerpo = array_merge([
            'code'            => '0001-00000001',
            'issued_at'       => '2026-12-18',
            'percepcion_iibb' => null,
            'percepcion_iva'  => null,
        ], $overrides);

        if (!is_null($provider_order_id)) {
            $cuerpo['model_id'] = $provider_order_id;
        }

        $response = $this->postJson('api/provider-order-afip-ticket', $cuerpo);

        $response->assertStatus(201);

        $this->facturas_creadas[] = $response->json('model.id');

        return ProviderOrderAfipTicket::find($response->json('model.id'));
    }

    /**
     * Agrega una alícuota 21% a una factura, por el endpoint real.
     *
     * @param  int    $ticket_id
     * @param  float  $neto
     * @param  float  $iva_importe
     * @return \App\Models\ProviderOrderAfipTicketIva
     */
    protected function agregar_alicuota($ticket_id, $neto, $iva_importe)
    {
        $iva = Iva::where('percentage', '21')->first();

        $this->assertNotNull($iva, 'La base de testing tiene que tener sembrada la alícuota "21".');

        $response = $this->postJson('api/provider-order-afip-ticket-iva', [
            'model_id'    => $ticket_id,
            'iva_id'      => $iva->id,
            'neto'        => $neto,
            'iva_importe' => $iva_importe,
        ]);

        $response->assertStatus(201);

        return ProviderOrderAfipTicketIva::find($response->json('model.id'));
    }

    /**
     * Factura de $12.100 (neto 10000 + IVA 2100) colgada de una compra suelta.
     *
     * @param  int     $compra_id
     * @param  string  $codigo
     * @return \App\Models\ProviderOrderAfipTicket
     */
    protected function crear_factura_con_importe($compra_id, $codigo)
    {
        $factura = $this->crear_factura($compra_id, ['code' => $codigo]);

        $this->agregar_alicuota($factura->id, 10000, 2100);

        return ProviderOrderAfipTicket::find($factura->id);
    }

    /**
     * Escenario E: compra A (Rosario) con FA (124000) y compra B (Buenos Aires) con FB (60500),
     * las dos manuales, sumando facturas y con cuenta corriente. Verifica las cifras de partida,
     * guarda los saldos "de antes del defecto" y retrocede lo creado a T0.
     *
     * @param  bool  $con_factura_temporal  Si es true, además crea una factura temporal sin importe y
     *                                      la vincula a A por el endpoint (un vínculo inicial null -> A).
     * @return void
     */
    protected function armar_escenario($con_factura_temporal = false)
    {
        $this->audit_id_inicial = (int) DB::table('audit_logs')->max('id');

        $this->quitar_bonificaciones_de_buenos_aires();

        $this->compra_a = $this->crear_compra($this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO)->id);
        $this->compra_b = $this->crear_compra($this->proveedor(TestingFerreteriaSeeder::PROVIDER_BSAS)->id);

        $this->factura_a  = $this->crear_factura($this->compra_a->id, ['code' => '0001-00000001', 'percepcion_iibb' => 3000]);
        $this->alicuota_a = $this->agregar_alicuota($this->factura_a->id, 100000, 21000);

        $this->factura_b = $this->crear_factura($this->compra_b->id, ['code' => '0001-00000002']);
        $this->agregar_alicuota($this->factura_b->id, 50000, 10500);

        if ($con_factura_temporal) {

            $temporal = $this->crear_factura(null, ['code' => '0001-00000009']);

            $this->assertNull($temporal->provider_order_id, 'La factura temporal nace sin compra.');

            $this->putJson('api/provider-order-afip-ticket/' . $temporal->id, [
                'code'      => '0001-00000009',
                'issued_at' => '2026-12-18',
                'model_id'  => $this->compra_a->id,
            ])->assertStatus(200);

            $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($temporal->id)->provider_order_id, 'Vínculo inicial: la factura temporal queda en A.');
        }

        $this->assertEqualsWithDelta(124000, (float) $this->factura_a->refresh()->total, self::DELTA, 'Punto de partida: FA.total.');
        $this->assertEqualsWithDelta(60500, (float) $this->factura_b->refresh()->total, self::DELTA, 'Punto de partida: FB.total.');
        $this->assertEqualsWithDelta(124000, (float) $this->compra_a->refresh()->total, self::DELTA, 'Punto de partida: A.total.');
        $this->assertEqualsWithDelta(60500, (float) $this->compra_b->refresh()->total, self::DELTA, 'Punto de partida: B.total.');
        $this->assertEqualsWithDelta(21000, (float) $this->compra_a->total_iva, self::DELTA, 'Punto de partida: A.total_iva.');
        $this->assertEqualsWithDelta(10500, (float) $this->compra_b->total_iva, self::DELTA, 'Punto de partida: B.total_iva.');
        $this->assertEqualsWithDelta(124000, $this->debe_de($this->compra_a), self::DELTA, 'Punto de partida: CC(A).debe.');
        $this->assertEqualsWithDelta(60500, $this->debe_de($this->compra_b), self::DELTA, 'Punto de partida: CC(B).debe.');

        $audit_de_alta = DB::table('audit_logs')
                            ->where('auditable_type', self::TIPO_FACTURA)
                            ->where('auditable_id', $this->factura_a->id)
                            ->where('event', 'created')
                            ->count();

        $this->assertGreaterThan(0, $audit_de_alta, 'Punto de partida: el alta de FA quedó auditada por el endpoint real.');

        $this->saldos_antes_del_defecto = [
            'a' => $this->saldo_del_proveedor_de($this->compra_a),
            'b' => $this->saldo_del_proveedor_de($this->compra_b),
        ];

        $this->retroceder_lo_creado();
    }

    /**
     * Retrocede a T0 (hace 3 horas) todo lo que armó el escenario: las filas de auditoría nuevas y la
     * fecha de alta de las facturas. Así la reubicación (T1) y lo posterior (T2) quedan después.
     *
     * @return void
     */
    protected function retroceder_lo_creado()
    {
        DB::table('audit_logs')->where('id', '>', $this->audit_id_inicial)->update(['created_at' => $this->hace(3)]);

        if (count($this->facturas_creadas) > 0) {
            DB::table('provider_order_afip_tickets')->whereIn('id', $this->facturas_creadas)->update(['created_at' => $this->hace(3)]);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Simulación del defecto                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Reproduce en la base lo que el defecto dejó: la factura pasa de `origen` a `destino` por query
     * builder y queda la fila de auditoría del `PUT` que la movió.
     *
     * @param  int                  $factura_id
     * @param  int|null             $origen
     * @param  int|null             $destino
     * @param  string               $momento     Fecha de la fila de auditoría.
     * @param  array<string,mixed>  $audit       Overrides de la fila (por ejemplo `source` u `origin`).
     * @return int  Id de la fila de `audit_logs`.
     */
    protected function mover_como_el_defecto($factura_id, $origen, $destino, $momento, $audit = [])
    {
        DB::table('provider_order_afip_tickets')->where('id', $factura_id)->update(['provider_order_id' => $destino]);

        $fila = array_merge([
            'user_id'        => $this->dueno_id(),
            'actor_id'       => $this->dueno_id(),
            'actor_name'     => 'Dueño de prueba',
            'auditable_type' => self::TIPO_FACTURA,
            'auditable_id'   => $factura_id,
            'event'          => 'updated',
            'old_values'     => json_encode(['provider_order_id' => $origen]),
            'new_values'     => json_encode(['provider_order_id' => $destino]),
            'source'         => 'http',
            'origin'         => 'PUT api/provider-order-afip-ticket/' . $factura_id,
            'ip'             => '127.0.0.1',
            'batch_uuid'     => (string) Str::uuid(),
            'created_at'     => $momento,
        ], $audit);

        return (int) DB::table('audit_logs')->insertGetId($fila);
    }

    /**
     * Simula el defecto del ticket 243 sobre FA (A -> B) y deja las dos compras recalculadas, o sea el
     * estado "con el defecto": A.total 0, B.total 184500 y CC(A).debe 0.
     *
     * @return int  Id de la fila de auditoría de la reubicación.
     */
    protected function simular_el_defecto_de_fa()
    {
        $audit_id = $this->mover_como_el_defecto($this->factura_a->id, $this->compra_a->id, $this->compra_b->id, $this->hace(2));

        FacturaDeCompraHelper::recalcular_compra($this->compra_a->id);
        FacturaDeCompraHelper::recalcular_compra($this->compra_b->id);

        $this->assertEqualsWithDelta(0, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, 'Con el defecto: A queda sin su factura (total 0).');
        $this->assertEqualsWithDelta(184500, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, 'Con el defecto: B suma la factura de A (184500).');
        $this->assertEqualsWithDelta(0, $this->debe_de($this->compra_a), self::DELTA, 'Con el defecto: CC(A).debe = 0.');
        $this->assertEqualsWithDelta(184500, $this->debe_de($this->compra_b), self::DELTA, 'Con el defecto: CC(B).debe = 184500.');

        return $audit_id;
    }

    /* ------------------------------------------------------------------ */
    /* Lecturas y comparaciones                                            */
    /* ------------------------------------------------------------------ */

    /**
     * `debe` del movimiento de cuenta corriente que la compra le generó al proveedor.
     *
     * @param  \App\Models\ProviderOrder  $compra
     * @return float|null
     */
    protected function debe_de($compra)
    {
        $movimiento = CurrentAcount::where('provider_order_id', $compra->id)->first();

        return is_null($movimiento) ? null : (float) $movimiento->debe;
    }

    /**
     * Saldo del último movimiento de la cuenta corriente del proveedor de la compra.
     *
     * @param  \App\Models\ProviderOrder  $compra
     * @return float|null
     */
    protected function saldo_del_proveedor_de($compra)
    {
        $movimiento = CurrentAcount::where('provider_id', $compra->provider_id)->orderBy('id', 'DESC')->first();

        return is_null($movimiento) ? null : (float) $movimiento->saldo;
    }

    /**
     * Foto de lo que el comando no puede tocar al simular: facturas (compra y total), compras (total
     * e IVA), cuenta corriente (debe y saldo) y la cantidad de filas de auditoría.
     *
     * @return array<string,mixed>
     */
    protected function foto_de_la_base()
    {
        return [
            'facturas'  => json_encode(DB::table('provider_order_afip_tickets')->orderBy('id')->get(['id', 'provider_order_id', 'total'])->all()),
            'compras'   => json_encode(DB::table('provider_orders')->orderBy('id')->get(['id', 'total', 'total_iva'])->all()),
            'cuentas'   => json_encode(DB::table('current_acounts')->orderBy('id')->get(['id', 'debe', 'saldo'])->all()),
            'auditoria' => DB::table('audit_logs')->count(),
        ];
    }

    /**
     * Quita la sesión (como en la consola del servidor) y corre el comando.
     *
     * @param  array<string,mixed>  $opciones
     * @return array{0:int,1:string}  Código de salida y texto.
     */
    protected function correr($opciones = [])
    {
        Auth::forgetGuards();

        $this->assertGuest('web');

        $codigo = Artisan::call(self::COMANDO, $opciones);

        return [$codigo, Artisan::output()];
    }

    /**
     * Simulación (dry-run) del dueño del fixture, con las opciones extra que se pidan.
     *
     * @param  array<string,mixed>  $extra
     * @return array{0:int,1:string}
     */
    protected function simular($extra = [])
    {
        return $this->correr(array_merge(['--negocio' => $this->dueno_id()], $extra));
    }

    /**
     * La huella de 64 hexadecimales que imprimió la simulación.
     *
     * @param  string  $salida
     * @return string
     */
    protected function huella_de($salida)
    {
        $this->assertSame(1, preg_match('/huella=([0-9a-f]{64})/', $salida, $coincidencia), 'La salida tiene que traer "huella=" con un SHA-256. Salida: ' . $salida);

        return $coincidencia[1];
    }

    /**
     * Número entero de un contador `etiqueta=N` de la salida.
     *
     * @param  string  $salida
     * @param  string  $etiqueta
     * @return int
     */
    protected function contador($salida, $etiqueta)
    {
        $this->assertSame(1, preg_match('/' . preg_quote($etiqueta, '/') . '=(\d+)/u', $salida, $coincidencia), 'La salida tiene que traer "' . $etiqueta . '=N". Salida: ' . $salida);

        return (int) $coincidencia[1];
    }

    /**
     * La línea de la salida que empieza con el estado dado y menciona la factura.
     *
     * @param  string  $salida
     * @param  string  $estado
     * @param  int     $factura_id
     * @return string|null
     */
    protected function linea_de($salida, $estado, $factura_id)
    {
        foreach (preg_split('/\R/u', $salida) as $linea) {
            if (strpos(trim($linea), $estado) === 0 && preg_match('/\b' . $factura_id . '\b/', $linea)) {
                return $linea;
            }
        }

        return null;
    }

    /**
     * Número que ve el usuario de una compra (`num`, o el id si no tiene).
     *
     * @param  \App\Models\ProviderOrder  $compra
     * @return string
     */
    protected function numero_de($compra)
    {
        return (string) (is_null($compra->num) ? $compra->id : $compra->num);
    }

    /**
     * Ruta absoluta de un respaldo temporal que todavía no existe.
     *
     * @return string
     */
    protected function ruta_de_respaldo()
    {
        $ruta = sys_get_temp_dir() . '/t243-respaldo-' . uniqid() . '.json';

        $this->archivos_temporales[] = $ruta;

        return $ruta;
    }

    /**
     * Borra todo lo que crearon los tests de esta clase.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $ticket_ids = $this->facturas_creadas;

        foreach ($this->compras_creadas as $compra_id) {
            $ticket_ids = array_merge($ticket_ids, ProviderOrderAfipTicket::where('provider_order_id', $compra_id)->pluck('id')->all());
        }

        $ticket_ids = array_unique($ticket_ids);

        if (count($ticket_ids) > 0) {
            ProviderOrderAfipTicketIva::whereIn('provider_order_afip_ticket_id', $ticket_ids)->delete();
            ProviderOrderAfipTicket::whereIn('id', $ticket_ids)->delete();
        }

        foreach ($this->compras_creadas as $compra_id) {
            CurrentAcount::where('provider_order_id', $compra_id)->delete();
            ProviderOrder::where('id', $compra_id)->delete();
        }

        if (count($this->usuarios_creados) > 0) {
            User::whereIn('id', $this->usuarios_creados)->delete();
        }

        foreach ($this->archivos_temporales as $ruta) {
            if (file_exists($ruta)) {
                unlink($ruta);
            }
        }

        $this->compras_creadas     = [];
        $this->facturas_creadas    = [];
        $this->usuarios_creados    = [];
        $this->archivos_temporales = [];

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /* CA12 — simular no escribe                                           */
    /* ------------------------------------------------------------------ */

    /**
     * CA12 — La simulación lista el caso y no escribe nada.
     *
     * Además del defecto de FA hay una factura temporal que se vinculó a A por el formulario (null ->
     * A): es un vínculo inicial legítimo, se cuenta aparte y no es candidata.
     *
     * @group compras
     * @test
     */
    public function simular_no_escribe_y_lista_el_caso()
    {
        $this->armar_escenario(true);

        $this->simular_el_defecto_de_fa();

        $foto_antes = $this->foto_de_la_base();

        list($codigo, $salida) = $this->simular();

        $this->assertSame(0, $codigo, 'La simulación sale con 0. Salida: ' . $salida);

        $linea = $this->linea_de($salida, 'REPARABLE', $this->factura_a->id);

        $this->assertNotNull($linea, 'FA tiene que figurar como REPARABLE con su id. Salida: ' . $salida);
        $this->assertStringContainsString('124000', $linea, 'La línea trae el importe de la factura.');
        $this->assertSame(1, preg_match('/\b' . preg_quote($this->numero_de($this->compra_a), '/') . '\b/', $linea), 'La línea trae el número de la compra de origen (A).');
        $this->assertSame(1, preg_match('/\b' . preg_quote($this->numero_de($this->compra_b), '/') . '\b/', $linea), 'La línea trae el número de la compra de destino (B).');

        $this->assertSame(1, $this->contador($salida, 'reparables'), 'Una sola reparable.');
        $this->assertSame(1, $this->contador($salida, 'reubicaciones'), 'Una sola reubicación: la de FA.');
        $this->assertSame(1, $this->contador($salida, 'facturas candidatas'), 'Una sola candidata.');
        $this->assertSame(1, $this->contador($salida, 'vínculos iniciales'), 'El vínculo inicial null -> A de la factura temporal se cuenta aparte.');
        $this->huella_de($salida);

        $this->assertSame($foto_antes, $this->foto_de_la_base(), 'Simular no escribe: facturas, compras, cuentas y auditoría quedan idénticas.');
    }

    /* ------------------------------------------------------------------ */
    /* CA13 — aplicar                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * CA13 — Aplicar devuelve la factura a su compra y recalcula las dos compras, sin sesión.
     *
     * @group compras
     * @test
     */
    public function aplicar_devuelve_la_factura_y_recalcula_las_dos_compras()
    {
        $this->armar_escenario();

        $this->simular_el_defecto_de_fa();

        list($codigo_simulacion, $salida_simulacion) = $this->simular();

        $this->assertSame(0, $codigo_simulacion, 'La simulación sale con 0. Salida: ' . $salida_simulacion);

        $huella  = $this->huella_de($salida_simulacion);
        $ruta    = $this->ruta_de_respaldo();
        $audit_id_antes = (int) DB::table('audit_logs')->max('id');

        list($codigo, $salida) = $this->simular(['--aplicar' => true, '--huella' => $huella, '--respaldo' => $ruta]);

        $this->assertSame(0, $codigo, 'Aplicar sale con 0. Salida: ' . $salida);

        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'FA vuelve a la compra A.');
        $this->assertEqualsWithDelta(124000, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, 'A.total vuelve a 124000.');
        $this->assertEqualsWithDelta(60500, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, 'B.total vuelve a 60500.');
        $this->assertEqualsWithDelta(21000, (float) ProviderOrder::find($this->compra_a->id)->total_iva, self::DELTA, 'A.total_iva vuelve a 21000.');
        $this->assertEqualsWithDelta(10500, (float) ProviderOrder::find($this->compra_b->id)->total_iva, self::DELTA, 'B.total_iva vuelve a 10500.');
        $this->assertEqualsWithDelta(124000, $this->debe_de($this->compra_a), self::DELTA, 'CC(A).debe vuelve a 124000.');
        $this->assertEqualsWithDelta(60500, $this->debe_de($this->compra_b), self::DELTA, 'CC(B).debe vuelve a 60500.');
        $this->assertEqualsWithDelta($this->saldos_antes_del_defecto['a'], $this->saldo_del_proveedor_de($this->compra_a), self::DELTA, 'El saldo de la cuenta del proveedor de A vuelve al de antes del defecto.');
        $this->assertEqualsWithDelta($this->saldos_antes_del_defecto['b'], $this->saldo_del_proveedor_de($this->compra_b), self::DELTA, 'El saldo de la cuenta del proveedor de B vuelve al de antes del defecto.');

        $this->assertFileExists($ruta, 'El respaldo se escribió antes de tocar nada.');

        $respaldo = json_decode(file_get_contents($ruta), true);

        $this->assertIsArray($respaldo, 'El respaldo es un JSON válido.');
        $this->assertArrayHasKey('casos', $respaldo);
        $this->assertCount(1, $respaldo['casos'], 'Un solo caso respaldado.');
        $this->assertSame($this->factura_a->id, (int) $respaldo['casos'][0]['factura_id']);
        $this->assertSame($this->compra_a->id, (int) $respaldo['casos'][0]['origen']);
        $this->assertSame($this->compra_b->id, (int) $respaldo['casos'][0]['destino']);
        $this->assertEqualsWithDelta(184500, (float) $respaldo['casos'][0]['compras']['destino']['total'], self::DELTA, 'El respaldo guarda el estado de B antes de reparar.');

        $filas_de_consola = DB::table('audit_logs')
                                ->where('id', '>', $audit_id_antes)
                                ->where('auditable_type', self::TIPO_FACTURA)
                                ->where('auditable_id', $this->factura_a->id)
                                ->where('source', 'console')
                                ->get();

        $this->assertGreaterThan(0, count($filas_de_consola), 'La reparación quedó auditada con source=console.');

        $nuevos = json_decode($filas_de_consola[0]->new_values, true);

        $this->assertSame($this->compra_a->id, (int) $nuevos['provider_order_id'], 'La fila auditada dice provider_order_id = A.');

        $this->assertNotNull(ProviderOrderAfipTicket::find($this->factura_a->id), 'La factura no se borró.');
        $this->assertSame(1, ProviderOrderAfipTicketIva::where('provider_order_afip_ticket_id', $this->factura_a->id)->count(), 'Su alícuota sigue colgando de FA.');
    }

    /* ------------------------------------------------------------------ */
    /* CA14 — idempotencia                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * CA14 — Una segunda corrida con `--aplicar` no cambia nada ni crea respaldo.
     *
     * @group compras
     * @test
     */
    public function la_segunda_corrida_no_cambia_nada()
    {
        $this->armar_escenario();

        $this->simular_el_defecto_de_fa();

        list(, $salida_simulacion) = $this->simular();

        $huella = $this->huella_de($salida_simulacion);

        list($codigo_primera) = $this->simular(['--aplicar' => true, '--huella' => $huella, '--respaldo' => $this->ruta_de_respaldo()]);

        $this->assertSame(0, $codigo_primera, 'La primera corrida repara.');
        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'Punto de partida: FA ya está en A.');

        $foto = $this->foto_de_la_base();
        $otra_ruta = $this->ruta_de_respaldo();

        list($codigo, $salida) = $this->simular(['--aplicar' => true, '--huella' => $huella, '--respaldo' => $otra_ruta]);

        $this->assertSame(0, $codigo, 'La segunda corrida sale con 0. Salida: ' . $salida);
        $this->assertStringContainsString('Nada para reparar', $salida);
        $this->assertFileDoesNotExist($otra_ruta, 'Sin nada para reparar no se crea un respaldo.');
        $this->assertSame($foto, $this->foto_de_la_base(), 'La segunda corrida no cambia nada.');

        list($codigo_simulacion, $salida_simulacion_2) = $this->simular();

        $this->assertSame(0, $codigo_simulacion);
        $this->assertNotNull($this->linea_de($salida_simulacion_2, 'YA_EN_ORIGEN', $this->factura_a->id), 'FA figura como YA_EN_ORIGEN. Salida: ' . $salida_simulacion_2);
        $this->assertSame(0, $this->contador($salida_simulacion_2, 'reparables'));
    }

    /* ------------------------------------------------------------------ */
    /* CA15 — casos ambiguos                                               */
    /* ------------------------------------------------------------------ */

    /**
     * CA15 — Seis facturas ambiguas, cada una por un motivo distinto, más una reparable: la simulación
     * lista cada motivo, y aplicar repara solo la reparable.
     *
     * @group compras
     * @test
     */
    public function los_casos_ambiguos_se_informan_y_no_se_tocan()
    {
        $this->armar_escenario();

        // Compras sueltas: destino común de los ambiguos (Z), una tercera compra (C) y un origen por caso.
        $compra_z = $this->crear_compra_suelta();
        $compra_c = $this->crear_compra_suelta();
        $origen_1 = $this->crear_compra_suelta();
        $origen_2 = $this->crear_compra_suelta();
        $origen_3 = $this->crear_compra_suelta();
        $origen_4 = $this->crear_compra_suelta();
        $origen_5 = $this->crear_compra_suelta();
        $origen_6 = $this->crear_compra_suelta();

        $f1 = $this->crear_factura_con_importe($origen_1->id, '0001-00000101');
        $f2 = $this->crear_factura_con_importe($origen_2->id, '0001-00000102');
        $f3 = $this->crear_factura_con_importe($origen_3->id, '0001-00000103');
        $f4 = $this->crear_factura_con_importe($origen_4->id, '0001-00000104');
        $f5 = $this->crear_factura_con_importe($origen_5->id, '0001-00000105');
        $f6 = $this->crear_factura_con_importe($origen_6->id, '0001-00000106');

        // f4: el emisor del comprobante es el proveedor del destino, no el del origen.
        Provider::where('id', $origen_4->provider_id)->update(['cuit' => '20111111112']);
        DB::table('provider_order_afip_tickets')->where('id', $f4->id)->update(['emisor_cuit' => '30-22222222-3']);
        Provider::where('id', $this->compra_b->provider_id)->update(['cuit' => '30222222223']);

        $this->retroceder_lo_creado();

        // La reparable (FA: A -> B) y, a partir de ahí, solo UPDATE y auditoría: ningún recálculo toca a los ambiguos.
        $this->simular_el_defecto_de_fa();

        // 1) Varios movimientos: origen_1 -> Z -> C.
        $this->mover_como_el_defecto($f1->id, $origen_1->id, $compra_z->id, $this->hace(2));
        $this->mover_como_el_defecto($f1->id, $compra_z->id, $compra_c->id, $this->hace(1.8));

        // 2) Origen inexistente: la compra de origen se borra por query builder después del movimiento.
        $this->mover_como_el_defecto($f2->id, $origen_2->id, $compra_z->id, $this->hace(2));
        DB::table('provider_orders')->where('id', $origen_2->id)->delete();

        // 3) El origen recibió otra factura después de la reubicación.
        $this->mover_como_el_defecto($f3->id, $origen_3->id, $compra_z->id, $this->hace(2));
        $recargada = $this->crear_factura_con_importe($origen_3->id, '0001-00000107');
        DB::table('provider_order_afip_tickets')->where('id', $recargada->id)->update(['created_at' => $this->hace(1)]);

        // 4) Proveedor que no coincide: el CUIT del emisor es el del destino.
        $this->mover_como_el_defecto($f4->id, $origen_4->id, $compra_z->id, $this->hace(2));

        // 5) Importe cambiado después: una fila de auditoría posterior cambia el total de la factura.
        $this->mover_como_el_defecto($f5->id, $origen_5->id, $compra_z->id, $this->hace(2));
        DB::table('audit_logs')->insert([
            'user_id'        => $this->dueno_id(),
            'actor_id'       => $this->dueno_id(),
            'actor_name'     => 'Dueño de prueba',
            'auditable_type' => self::TIPO_FACTURA,
            'auditable_id'   => $f5->id,
            'event'          => 'updated',
            'old_values'     => json_encode(['total' => '12100.00']),
            'new_values'     => json_encode(['total' => '15000.00']),
            'source'         => 'http',
            'origin'         => 'PUT api/provider-order-afip-ticket/' . $f5->id,
            'ip'             => '127.0.0.1',
            'batch_uuid'     => (string) Str::uuid(),
            'created_at'     => $this->hace(1),
        ]);

        // 6) Modo automático: el origen regenera sus facturas solo.
        $this->mover_como_el_defecto($f6->id, $origen_6->id, $compra_z->id, $this->hace(2));
        DB::table('provider_orders')->where('id', $origen_6->id)->update(['modo_facturacion' => 'automatico']);

        $ambiguas = [$f1, $f2, $f3, $f4, $f5, $f6];
        $ambiguas_ids = [];
        foreach ($ambiguas as $factura) {
            $ambiguas_ids[] = $factura->id;
        }
        $compras_ambiguas_ids = [$origen_1->id, $origen_2->id, $origen_3->id, $origen_4->id, $origen_5->id, $origen_6->id, $compra_z->id, $compra_c->id];

        $foto_ambiguas = function () use ($ambiguas_ids, $compras_ambiguas_ids) {
            return json_encode([
                DB::table('provider_order_afip_tickets')->whereIn('id', $ambiguas_ids)->orderBy('id')->get(['id', 'provider_order_id', 'total'])->all(),
                DB::table('provider_orders')->whereIn('id', $compras_ambiguas_ids)->orderBy('id')->get(['id', 'total', 'total_iva', 'modo_facturacion'])->all(),
            ]);
        };

        $foto_completa_antes = $this->foto_de_la_base();
        $ambiguas_antes      = $foto_ambiguas();

        list($codigo, $salida) = $this->simular();

        $this->assertSame(0, $codigo, 'La simulación sale con 0. Salida: ' . $salida);
        $this->assertSame($foto_completa_antes, $this->foto_de_la_base(), 'Simular no escribe.');

        $this->assertNotNull($this->linea_de($salida, 'REPARABLE', $this->factura_a->id), 'FA es la única reparable. Salida: ' . $salida);
        $this->assertSame(1, $this->contador($salida, 'reparables'));
        $this->assertSame(6, $this->contador($salida, 'ambiguas'), 'Seis ambiguas.');

        $motivos = [
            [$f1, 'AMBIGUO:varios_movimientos'],
            [$f2, 'AMBIGUO:origen_inexistente'],
            [$f3, 'AMBIGUO:origen_recibio_otra_factura'],
            [$f4, 'AMBIGUO:proveedor_no_coincide'],
            [$f5, 'AMBIGUO:importe_cambiado_despues'],
            [$f6, 'AMBIGUO:modo_automatico'],
        ];

        foreach ($motivos as $par) {
            $this->assertNotNull(
                $this->linea_de($salida, $par[1], $par[0]->id),
                'La factura ' . $par[0]->id . ' tiene que figurar como ' . $par[1] . '. Salida: ' . $salida
            );
        }

        $huella = $this->huella_de($salida);

        list($codigo_aplicar, $salida_aplicar) = $this->simular(['--aplicar' => true, '--huella' => $huella, '--respaldo' => $this->ruta_de_respaldo()]);

        $this->assertSame(0, $codigo_aplicar, 'Aplicar sale con 0. Salida: ' . $salida_aplicar);

        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'La reparable vuelve a A.');
        $this->assertEqualsWithDelta(124000, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, 'A.total vuelve a 124000.');
        $this->assertEqualsWithDelta(60500, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, 'B.total vuelve a 60500.');

        $this->assertSame($ambiguas_antes, $foto_ambiguas(), 'Las seis ambiguas quedan con su compra y la de ellas igual que antes.');
    }

    /* ------------------------------------------------------------------ */
    /* CA16 — reversión                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * CA16 — La reversión simula sin escribir y, con `--aplicar`, deja el estado con el defecto; una
     * segunda reversión no cambia nada.
     *
     * @group compras
     * @test
     */
    public function revertir_simula_y_despues_deshace()
    {
        $this->armar_escenario();

        $this->simular_el_defecto_de_fa();

        list(, $salida_simulacion) = $this->simular();

        $ruta = $this->ruta_de_respaldo();

        list($codigo_aplicar) = $this->simular(['--aplicar' => true, '--huella' => $this->huella_de($salida_simulacion), '--respaldo' => $ruta]);

        $this->assertSame(0, $codigo_aplicar, 'Punto de partida: la reparación se aplicó.');
        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'Punto de partida: FA está en A.');
        $this->assertFileExists($ruta);

        $foto_reparada = $this->foto_de_la_base();

        // Sin --aplicar: solo simula.
        list($codigo_simulado, $salida_simulada) = $this->simular(['--revertir' => true, '--respaldo' => $ruta]);

        $this->assertSame(0, $codigo_simulado, 'Simular la reversión sale con 0. Salida: ' . $salida_simulada);
        $this->assertSame($foto_reparada, $this->foto_de_la_base(), 'Simular la reversión no escribe.');

        // Con --aplicar: vuelve al estado con el defecto.
        list($codigo_revertido, $salida_revertida) = $this->simular(['--revertir' => true, '--aplicar' => true, '--respaldo' => $ruta]);

        $this->assertSame(0, $codigo_revertido, 'Revertir sale con 0. Salida: ' . $salida_revertida);
        $this->assertSame($this->compra_b->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'FA vuelve a B (el estado con el defecto).');
        $this->assertEqualsWithDelta(0, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, 'A.total vuelve a 0.');
        $this->assertEqualsWithDelta(184500, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, 'B.total vuelve a 184500.');
        $this->assertEqualsWithDelta(0, $this->debe_de($this->compra_a), self::DELTA, 'CC(A).debe vuelve a 0.');
        $this->assertEqualsWithDelta(184500, $this->debe_de($this->compra_b), self::DELTA, 'CC(B).debe vuelve a 184500.');

        $foto_revertida = $this->foto_de_la_base();

        // Una segunda reversión hace 0 cambios.
        list($codigo_otra, $salida_otra) = $this->simular(['--revertir' => true, '--aplicar' => true, '--respaldo' => $ruta]);

        $this->assertSame(0, $codigo_otra, 'La segunda reversión sale con 0. Salida: ' . $salida_otra);
        $this->assertStringContainsStringIgnoringCase('ya revertido', $salida_otra);
        $this->assertSame($foto_revertida, $this->foto_de_la_base(), 'La segunda reversión no cambia nada.');
    }

    /* ------------------------------------------------------------------ */
    /* CA17 — guardas                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Casos de opciones inválidas: nombre del caso => [fragmento que el mensaje tiene que nombrar].
     *
     * @return array<string,array<int,string>>
     */
    public function casos_de_guardas()
    {
        return [
            'aplicar sin huella'       => ['sin_huella', '--huella'],
            'aplicar con huella mala'  => ['huella_incorrecta', 'volvé a simular'],
            'aplicar sin negocio'      => ['sin_negocio', '--negocio'],
            'negocio de un empleado'   => ['negocio_empleado', 'dueño'],
            'respaldo ya existente'    => ['respaldo_existente', '--respaldo'],
            'respaldo relativo'        => ['respaldo_relativo', '--respaldo'],
        ];
    }

    /**
     * CA17 — Cada opción inválida sale con 1, con un mensaje en español que dice qué pasa, y no
     * escribe nada (ni la base ni el respaldo).
     *
     * @group compras
     * @dataProvider casos_de_guardas
     * @test
     *
     * @param  string  $caso
     * @param  string  $fragmento_del_mensaje
     */
    public function guardas_de_opciones($caso, $fragmento_del_mensaje)
    {
        $this->armar_escenario();

        $this->simular_el_defecto_de_fa();

        list(, $salida_simulacion) = $this->simular();

        $huella = $this->huella_de($salida_simulacion);
        $ruta   = $this->ruta_de_respaldo();

        $opciones = ['--negocio' => $this->dueno_id(), '--aplicar' => true, '--huella' => $huella, '--respaldo' => $ruta];

        if ($caso == 'sin_huella') {
            unset($opciones['--huella']);
        }

        if ($caso == 'huella_incorrecta') {
            $opciones['--huella'] = str_repeat('0', 64);
        }

        if ($caso == 'sin_negocio') {
            unset($opciones['--negocio']);
        }

        if ($caso == 'negocio_empleado') {
            $empleado = User::create([
                'name'     => 'zz Empleado del comando de facturas movidas',
                'email'    => 'empleado-facturas-movidas-' . uniqid() . '@test.local',
                'password' => bcrypt('secreto-de-prueba'),
                'owner_id' => $this->dueno_id(),
            ]);

            $this->usuarios_creados[] = $empleado->id;

            $opciones['--negocio'] = $empleado->id;
        }

        if ($caso == 'respaldo_existente') {
            file_put_contents($ruta, '{"ya":"existia"}');
        }

        if ($caso == 'respaldo_relativo') {
            $opciones['--respaldo'] = 'respaldo-relativo-t243.json';
            $this->archivos_temporales[] = getcwd() . '/respaldo-relativo-t243.json';
        }

        $foto = $this->foto_de_la_base();

        list($codigo, $salida) = $this->correr($opciones);

        $this->assertSame(1, $codigo, 'La opción inválida sale con 1. Salida: ' . $salida);
        $this->assertStringContainsString($fragmento_del_mensaje, $salida, 'El mensaje en español tiene que decir qué pasa. Salida: ' . $salida);
        $this->assertSame($foto, $this->foto_de_la_base(), 'Una opción inválida no escribe nada.');

        if ($caso == 'respaldo_existente') {
            $this->assertSame('{"ya":"existia"}', file_get_contents($ruta), 'El respaldo que ya existía no se pisa.');
        } elseif ($caso == 'respaldo_relativo') {
            $this->assertFileDoesNotExist(getcwd() . '/respaldo-relativo-t243.json', 'No se escribe un respaldo con ruta relativa.');
        } else {
            $this->assertFileDoesNotExist($ruta, 'No se creó el respaldo.');
        }
    }

    /**
     * CA17 — El rango de fechas acota la revisión: con `--desde` posterior a la reubicación no queda
     * ninguna candidata; con el día de la reubicación, sí.
     *
     * @group compras
     * @test
     */
    public function el_rango_de_fechas_acota()
    {
        $this->armar_escenario();

        $audit_id = $this->simular_el_defecto_de_fa();

        $dia = Carbon::parse(DB::table('audit_logs')->where('id', $audit_id)->value('created_at'));

        list($codigo_dentro, $salida_dentro) = $this->simular(['--desde' => $dia->toDateString(), '--hasta' => $dia->toDateString()]);

        $this->assertSame(0, $codigo_dentro, 'Salida: ' . $salida_dentro);
        $this->assertSame(1, $this->contador($salida_dentro, 'facturas candidatas'), 'El día de la reubicación la factura es candidata.');

        list($codigo_despues, $salida_despues) = $this->simular(['--desde' => $dia->copy()->addDay()->toDateString()]);

        $this->assertSame(0, $codigo_despues, 'Salida: ' . $salida_despues);
        $this->assertSame(0, $this->contador($salida_despues, 'facturas candidatas'), '--desde posterior a la reubicación: ninguna candidata.');

        list($codigo_antes, $salida_antes) = $this->simular(['--hasta' => $dia->copy()->subDay()->toDateString()]);

        $this->assertSame(0, $codigo_antes, 'Salida: ' . $salida_antes);
        $this->assertSame(0, $this->contador($salida_antes, 'facturas candidatas'), '--hasta anterior a la reubicación: ninguna candidata.');
    }
}
