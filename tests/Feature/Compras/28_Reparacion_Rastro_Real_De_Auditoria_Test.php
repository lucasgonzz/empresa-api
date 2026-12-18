<?php

namespace Tests\Feature\Compras;

use App\Http\Controllers\Helpers\providerOrder\FacturaDeCompraHelper;
use App\Models\CreditAccount;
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
 * Misión `soporte-t243-m79`, ronda 2 (corrección de la revisión 1) — el comando
 * `soporte:reparar-facturas-de-compra-movidas` frente al RASTRO REAL de auditoría y las guardas que
 * faltaban.
 *
 * Qué se midió (no se supuso): se creó una factura por los endpoints reales, se la vinculó con un
 * `PUT api/provider-order-afip-ticket/{id}` y se leyeron las filas de `audit_logs` que quedaron.
 * El PUT del defecto deja DOS filas de la factura, con el mismo origin:
 *   1. la del `$model->save()` del controlador:
 *      old {"issued_at":"2026-12-18 00:00:00","provider_order_id":<A>,"percepcion_iibb":"3000.00"}
 *      new {"issued_at":"2026-12-18","provider_order_id":<B>,"percepcion_iibb":3000}
 *   2. enseguida, la de `FacturaDeCompraHelper::guardar_totales()` (round(...,2) contra el
 *      decimal(30,2) que la base devuelve como texto "124000.00": Eloquent lo ve sucio y lo audita
 *      aunque el valor sea el mismo):
 *      old {"total_iva":"21000.00","total":"124000.00"}
 *      new {"total_iva":21000,"total":124000}
 * Los tests del 27 insertan una sola fila a mano y no ven la segunda. Acá se arman las dos con esa
 * forma exacta.
 *
 * Cubre los puntos de la revisión 1: 1 (falso positivo de importe_cambiado_despues, y verdadero
 * cambio de importe que sigue frenando), 2 (reversión con el destino borrado), 3 (--desde/--hasta
 * inválidos) y 5 (movimiento de cuenta corriente en otra cuenta de crédito). El 27 NO se toca; los
 * helpers de armado se copian de él.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, readonly, enum ni atributos.
 *
 * @group compras
 */
class Reparacion_Rastro_Real_De_Auditoria_Test extends ComprasTestCase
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
    /* Rastro real del PUT del defecto                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Reproduce el rastro REAL del PUT del defecto sobre FA (A -> B): las dos filas de auditoría
     * (la del save() con provider_order_id y la de guardar_totales() con total/total_iva de igual
     * valor y distinta representación), y deja las dos compras recalculadas.
     *
     * @param  string  $momento  Fecha de las dos filas.
     * @return int  Id de la fila de la reubicación.
     */
    protected function simular_el_defecto_con_rastro_real($momento = null)
    {
        $momento = is_null($momento) ? $this->hace(2) : $momento;

        $audit_id = $this->mover_como_el_defecto($this->factura_a->id, $this->compra_a->id, $this->compra_b->id, $momento, [
            'old_values' => json_encode(['issued_at' => '2026-12-18 00:00:00', 'provider_order_id' => $this->compra_a->id, 'percepcion_iibb' => '3000.00']),
            'new_values' => json_encode(['issued_at' => '2026-12-18', 'provider_order_id' => $this->compra_b->id, 'percepcion_iibb' => 3000]),
        ]);

        $this->insertar_fila_de_la_factura($this->factura_a->id, $momento, ['total_iva' => '21000.00', 'total' => '124000.00'], ['total_iva' => 21000, 'total' => 124000]);

        FacturaDeCompraHelper::recalcular_compra($this->compra_a->id);
        FacturaDeCompraHelper::recalcular_compra($this->compra_b->id);

        $this->assertEqualsWithDelta(0, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, 'Con el defecto: A queda en 0.');
        $this->assertEqualsWithDelta(184500, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, 'Con el defecto: B suma la factura de A.');

        return $audit_id;
    }

    /**
     * Inserta una fila `updated` de una factura con el origin del PUT del formulario.
     *
     * @param  int                  $factura_id
     * @param  string               $momento
     * @param  array<string,mixed>  $viejos
     * @param  array<string,mixed>  $nuevos
     * @return int
     */
    protected function insertar_fila_de_la_factura($factura_id, $momento, $viejos, $nuevos)
    {
        return (int) DB::table('audit_logs')->insertGetId([
            'user_id'        => $this->dueno_id(),
            'actor_id'       => $this->dueno_id(),
            'actor_name'     => 'Dueño de prueba',
            'auditable_type' => self::TIPO_FACTURA,
            'auditable_id'   => $factura_id,
            'event'          => 'updated',
            'old_values'     => json_encode($viejos),
            'new_values'     => json_encode($nuevos),
            'source'         => 'http',
            'origin'         => 'PUT api/provider-order-afip-ticket/' . $factura_id,
            'ip'             => '127.0.0.1',
            'batch_uuid'     => (string) Str::uuid(),
            'created_at'     => $momento,
        ]);
    }

    /**
     * Inserta una fila `updated` de una alícuota.
     *
     * @param  int                  $alicuota_id
     * @param  string               $momento
     * @param  array<string,mixed>  $viejos
     * @param  array<string,mixed>  $nuevos
     * @return int
     */
    protected function insertar_fila_de_la_alicuota($alicuota_id, $momento, $viejos, $nuevos)
    {
        return (int) DB::table('audit_logs')->insertGetId([
            'user_id'        => $this->dueno_id(),
            'actor_id'       => $this->dueno_id(),
            'actor_name'     => 'Dueño de prueba',
            'auditable_type' => 'App\Models\ProviderOrderAfipTicketIva',
            'auditable_id'   => $alicuota_id,
            'event'          => 'updated',
            'old_values'     => json_encode($viejos),
            'new_values'     => json_encode($nuevos),
            'source'         => 'http',
            'origin'         => 'PUT api/provider-order-afip-ticket-iva/' . $alicuota_id,
            'ip'             => '127.0.0.1',
            'batch_uuid'     => (string) Str::uuid(),
            'created_at'     => $momento,
        ]);
    }

    /**
     * Simula y devuelve la salida; exige exit 0.
     *
     * @return string
     */
    protected function simular_ok()
    {
        list($codigo, $salida) = $this->simular();

        $this->assertSame(0, $codigo, 'La simulación sale con 0. Salida: ' . $salida);

        return $salida;
    }

    /* ------------------------------------------------------------------ */
    /* 1 — el rastro real no es un cambio de importe                       */
    /* ------------------------------------------------------------------ */

    /**
     * (a) Con las DOS filas reales del PUT, la factura es REPARABLE y aplicar la devuelve a A con las
     * cifras del plan. "124000.00" -> 124000 es la misma plata, no un cambio de importe.
     *
     * @group compras
     * @test
     */
    public function el_rastro_real_de_dos_filas_es_reparable_y_se_devuelve_a_su_compra()
    {
        $this->armar_escenario();

        $this->simular_el_defecto_con_rastro_real();

        $salida = $this->simular_ok();

        $this->assertNotNull($this->linea_de($salida, 'REPARABLE', $this->factura_a->id), 'FA tiene que ser REPARABLE con el rastro real. Salida: ' . $salida);
        $this->assertSame(1, $this->contador($salida, 'reparables'));

        list($codigo, $salida_aplicar) = $this->simular(['--aplicar' => true, '--huella' => $this->huella_de($salida), '--respaldo' => $this->ruta_de_respaldo()]);

        $this->assertSame(0, $codigo, 'Aplicar sale con 0. Salida: ' . $salida_aplicar);
        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'FA vuelve a A.');
        $this->assertEqualsWithDelta(124000, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, 'A.total 124000.');
        $this->assertEqualsWithDelta(60500, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, 'B.total 60500.');
    }

    /**
     * Una fila `updated` de una alícuota sin diferencia real de valores ("100000.00" -> 100000) tampoco
     * es un cambio de importe.
     *
     * @group compras
     * @test
     */
    public function una_fila_de_alicuota_sin_diferencia_de_valores_no_frena_la_reparacion()
    {
        $this->armar_escenario();

        $this->simular_el_defecto_con_rastro_real();

        $this->insertar_fila_de_la_alicuota(
            $this->alicuota_a->id, $this->hace(1),
            ['neto' => '100000.00', 'iva_importe' => '21000.00'],
            ['neto' => 100000, 'iva_importe' => 21000]
        );

        $salida = $this->simular_ok();

        $this->assertNotNull($this->linea_de($salida, 'REPARABLE', $this->factura_a->id), 'Una alícuota "actualizada" con los mismos valores no frena. Salida: ' . $salida);
    }

    /**
     * (b) Un cambio de importe VERDADERO posterior (124000 -> 130000) sigue dando AMBIGUO.
     *
     * @group compras
     * @test
     */
    public function un_cambio_de_importe_verdadero_posterior_sigue_siendo_ambiguo()
    {
        $this->armar_escenario();

        $this->simular_el_defecto_con_rastro_real();

        $this->insertar_fila_de_la_factura($this->factura_a->id, $this->hace(1), ['total' => '124000.00'], ['total' => 130000]);

        $salida = $this->simular_ok();

        $linea = $this->linea_de($salida, 'AMBIGUO:importe_cambiado_despues', $this->factura_a->id);

        $this->assertNotNull($linea, 'Un cambio real de total frena con importe_cambiado_despues. Salida: ' . $salida);
        $this->assertSame(0, $this->contador($salida, 'reparables'));
    }

    /**
     * Un cambio verdadero en una alícuota (neto 100000 -> 110000) sigue frenando.
     *
     * @group compras
     * @test
     */
    public function un_cambio_verdadero_en_una_alicuota_sigue_siendo_ambiguo()
    {
        $this->armar_escenario();

        $this->simular_el_defecto_con_rastro_real();

        $this->insertar_fila_de_la_alicuota($this->alicuota_a->id, $this->hace(1), ['neto' => '100000.00'], ['neto' => 110000]);

        $salida = $this->simular_ok();

        $this->assertNotNull($this->linea_de($salida, 'AMBIGUO:importe_cambiado_despues', $this->factura_a->id), 'Un neto distinto frena. Salida: ' . $salida);
    }

    /* ------------------------------------------------------------------ */
    /* 2 — reversión con el destino borrado                                */
    /* ------------------------------------------------------------------ */

    /**
     * (c) Si después de reparar la compra de destino se borró, la reversión de ese caso "no se toca" y
     * la factura queda en el origen.
     *
     * @group compras
     * @test
     */
    public function revertir_no_toca_una_factura_cuyo_destino_ya_no_existe()
    {
        $this->armar_escenario();

        $this->simular_el_defecto_con_rastro_real();

        $salida = $this->simular_ok();
        $ruta   = $this->ruta_de_respaldo();

        list($codigo) = $this->simular(['--aplicar' => true, '--huella' => $this->huella_de($salida), '--respaldo' => $ruta]);

        $this->assertSame(0, $codigo, 'Punto de partida: reparada.');

        // La compra de destino desaparece (con su movimiento de cuenta corriente).
        DB::table('current_acounts')->where('provider_order_id', $this->compra_b->id)->delete();
        DB::table('provider_orders')->where('id', $this->compra_b->id)->delete();

        $foto = $this->foto_de_la_base();

        list($codigo_revertir, $salida_revertir) = $this->simular(['--revertir' => true, '--aplicar' => true, '--respaldo' => $ruta]);

        $this->assertSame(0, $codigo_revertir, 'Revertir sale con 0. Salida: ' . $salida_revertir);
        $this->assertStringContainsString('no se toca', $salida_revertir, 'El caso se informa como "no se toca". Salida: ' . $salida_revertir);
        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'FA queda en A: no se la manda a una compra que no existe.');
        $this->assertSame($foto['facturas'], $this->foto_de_la_base()['facturas'], 'No se escribió ninguna factura.');
    }

    /* ------------------------------------------------------------------ */
    /* 3 — --desde / --hasta                                               */
    /* ------------------------------------------------------------------ */

    /**
     * (d) Fechas con formato o valor inválido: exit 1 con mensaje que nombra la opción, y sin escribir.
     *
     * @group compras
     * @test
     */
    public function las_fechas_invalidas_frenan_con_un_mensaje_que_nombra_la_opcion()
    {
        $this->armar_escenario();

        $this->simular_el_defecto_con_rastro_real();

        $foto = $this->foto_de_la_base();

        $casos = [
            ['--desde', '18/12/2026'],
            ['--hasta', '2026-13-40'],
            ['--desde', '2026-02-30'],
        ];

        foreach ($casos as $caso) {

            list($codigo, $salida) = $this->simular([$caso[0] => $caso[1]]);

            $this->assertSame(1, $codigo, $caso[0] . '=' . $caso[1] . ' sale con 1. Salida: ' . $salida);
            $this->assertStringContainsString($caso[0], $salida, 'El mensaje nombra la opción ' . $caso[0] . '. Salida: ' . $salida);
            $this->assertStringNotContainsString('RESUMEN', $salida, 'No simuló nada.');
        }

        list($codigo, $salida) = $this->simular(['--desde' => '2026-12-20', '--hasta' => '2026-12-01']);

        $this->assertSame(1, $codigo, 'desde posterior a hasta sale con 1. Salida: ' . $salida);
        $this->assertStringContainsString('--desde', $salida);

        // Con --aplicar tampoco escribe nada ni crea el respaldo.
        $ruta = $this->ruta_de_respaldo();

        list($codigo, $salida) = $this->simular(['--hasta' => 'ayer', '--aplicar' => true, '--huella' => str_repeat('a', 64), '--respaldo' => $ruta]);

        $this->assertSame(1, $codigo, 'Aplicar con fecha inválida sale con 1. Salida: ' . $salida);
        $this->assertFileDoesNotExist($ruta, 'No se creó el respaldo.');
        $this->assertSame($foto, $this->foto_de_la_base(), 'Nada se escribió.');

        // Las fechas válidas siguen andando.
        list($codigo, $salida) = $this->simular(['--desde' => '2026-12-01', '--hasta' => '2026-12-31']);

        $this->assertSame(0, $codigo, 'Fechas válidas: sale con 0. Salida: ' . $salida);
    }

    /* ------------------------------------------------------------------ */
    /* 5 — movimiento de cuenta corriente en otra cuenta de crédito        */
    /* ------------------------------------------------------------------ */

    /**
     * (e) Si el movimiento de la compra de destino está en otra cuenta de crédito, el recálculo de
     * dominio lo borraría y lo recrearía con el usuario equivocado: el caso va a AMBIGUO y aplicar no
     * lo toca.
     *
     * @group compras
     * @test
     */
    public function un_movimiento_en_otra_cuenta_de_credito_es_ambiguo_y_no_se_toca()
    {
        $this->armar_escenario();

        $this->simular_el_defecto_con_rastro_real();

        $cuenta_de_a = CurrentAcount::where('provider_order_id', $this->compra_a->id)->value('credit_account_id');
        $cuenta_de_b = CurrentAcount::where('provider_order_id', $this->compra_b->id)->value('credit_account_id');

        $this->assertNotNull($cuenta_de_a, 'Punto de partida: A tiene movimiento.');
        $this->assertNotSame((int) $cuenta_de_a, (int) $cuenta_de_b, 'Punto de partida: A y B tienen cuentas de crédito distintas.');

        // El movimiento de B queda en la cuenta del proveedor de A.
        DB::table('current_acounts')->where('provider_order_id', $this->compra_b->id)->update(['credit_account_id' => $cuenta_de_a]);

        $foto = $this->foto_de_la_base();

        $salida = $this->simular_ok();

        $linea = $this->linea_de($salida, 'AMBIGUO:cuenta_corriente_en_otra_cuenta', $this->factura_a->id);

        $this->assertNotNull($linea, 'FA va a AMBIGUO:cuenta_corriente_en_otra_cuenta. Salida: ' . $salida);
        $this->assertSame(0, $this->contador($salida, 'reparables'));
        $this->assertSame($foto, $this->foto_de_la_base(), 'Simular no escribe.');

        list($codigo, $salida_aplicar) = $this->simular(['--aplicar' => true, '--huella' => $this->huella_de($salida), '--respaldo' => $this->ruta_de_respaldo()]);

        $this->assertSame(0, $codigo, 'Aplicar sin reparables sale con 0. Salida: ' . $salida_aplicar);
        $this->assertSame($this->compra_b->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'FA no se movió.');
        $this->assertSame($foto['cuentas'], $this->foto_de_la_base()['cuentas'], 'La cuenta corriente no se tocó.');
    }
}
