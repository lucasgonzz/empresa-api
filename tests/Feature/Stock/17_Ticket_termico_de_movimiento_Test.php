<?php

namespace Tests\Feature\Stock;

use App\Http\Controllers\Pdf\Ticket\TicketComanderaEscPos;
use App\Models\Address;
use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\DepositMovement;
use App\Models\PrintAgent;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;

/**
 * Misión soporte-t249-m80 (ticket de soporte #249, Trama) — ticket térmico de control de un
 * movimiento de depósito ya guardado.
 *
 * Contrato que estos tests custodian (CA1 a CA12 del plan):
 *
 *   GET api/deposit-movement/{id}/thermal-ticket?ancho_mm=<mm>
 *
 *  - 403 sin contenido mientras el dueño no active `users.deposit_movement_thermal_ticket`.
 *  - 404 si el movimiento no existe o es de otro comercio (mismo texto que `show`); 401 sin sesión.
 *  - 422 para una transferencia entre unidades y para un ancho fuera de 40-120 mm.
 *  - 200 con `ancho_mm`, `caracteres_por_renglon`, `lineas` y `payload_base64` (ESC/POS en CP850),
 *    sin precios, y sin escribir NADA (ni stock, ni ventas, ni print_jobs, ni el movimiento).
 *
 * Antes de implementar, estos tests tienen que fallar por la ruta inexistente o por la columna
 * `deposit_movement_thermal_ticket` inexistente; nunca por sintaxis ni por el fixture.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados,
 * union types, promoción de constructor, readonly, enum ni #[...].
 *
 * @group stock
 * @group ticket_termico_movimiento
 */
class Ticket_termico_de_movimiento_Test extends AuditoriaStockTestCase
{
    /** Mensaje del 403 (opción apagada). */
    const MENSAJE_APAGADA = 'La impresión de tickets de movimientos de depósito no está activada en este negocio.';

    /** Mensaje del 404 (el mismo de `show`). */
    const MENSAJE_NO_ENCONTRADO = 'No se encontró el movimiento de depósito.';

    /** Mensaje del 422 de las transferencias entre unidades. */
    const MENSAJE_TRANSFERENCIA = 'Las transferencias entre unidades de negocio se imprimen desde su propia pantalla.';

    /** @var \App\Models\Address Depósito de origen. */
    protected $origen;

    /** @var \App\Models\Address Depósito de destino. */
    protected $destino;

    protected function setUp(): void
    {
        parent::setUp();

        $this->origen = $this->sucursal();
        $this->destino = $this->segunda_sucursal();
    }

    // ------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------

    /**
     * Cambia el usuario autenticado (con `Auth::forgetGuards()`: el guard de sanctum cachea).
     *
     * @param \App\Models\User $user
     * @return void
     */
    protected function actuar_como($user)
    {
        Auth::forgetGuards();

        $this->actingAs($user, 'web');
    }

    /**
     * Enciende o apaga la opción del dueño por query directa (si la columna no existe, el test
     * falla acá con "columna inexistente").
     *
     * @param bool $prendida
     * @param int|null $user_id  Dueño; por defecto el del fixture.
     * @return void
     */
    protected function opcion($prendida, $user_id = null)
    {
        $user_id = is_null($user_id) ? $this->usuario()->id : $user_id;

        DB::table('users')->where('id', $user_id)->update(['deposit_movement_thermal_ticket' => $prendida ? 1 : 0]);
    }

    /**
     * Un empleado del dueño del fixture, sin ningún permiso.
     *
     * @param string $nombre
     * @param int|null $owner_id
     * @return \App\Models\User
     */
    protected function crear_empleado($nombre, $owner_id = null)
    {
        return User::create([
            'name'         => $nombre,
            'company_name' => 'zz Ferreteria ticket termico',
            'email'        => 'zz-ticket-termico-'.uniqid().'@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => is_null($owner_id) ? $this->usuario()->id : $owner_id,
            'admin_access' => 0,
        ])->fresh();
    }

    /**
     * Carga stock a un depósito por el endpoint real.
     *
     * @param \App\Models\Article $articulo
     * @param \App\Models\Address $address
     * @param float $cantidad
     * @return void
     */
    protected function cargar_deposito($articulo, $address, $cantidad)
    {
        $this->postJson('api/stock-movement', [
            'model_id'                     => $articulo->id,
            'amount'                       => $cantidad,
            'to_address_id'                => $address->id,
            'concepto_stock_movement_name' => 'Creacion de deposito',
        ])->assertStatus(201);
    }

    /**
     * Estado fijo "En proceso".
     *
     * @return int
     */
    protected function estado_en_proceso_id()
    {
        return (int) DB::table('deposit_movement_statuses')->whereNull('user_id')->where('name', 'En proceso')->orderBy('id')->value('id');
    }

    /**
     * Crea el movimiento por el endpoint real.
     *
     * @param array $renglones  Cada uno: [Article, cantidad, article_variant_id|null].
     * @param array $extra
     * @return \App\Models\DepositMovement
     */
    protected function crear_movimiento($renglones, $extra = [])
    {
        $articles = [];

        foreach ($renglones as $renglon) {
            $articles[] = [
                'id'    => $renglon[0]->id,
                'pivot' => ['amount' => $renglon[1], 'article_variant_id' => isset($renglon[2]) ? $renglon[2] : null],
            ];
        }

        $respuesta = $this->postJson('api/deposit-movement', array_merge([
            'from_address_id'            => $this->origen->id,
            'to_address_id'              => $this->destino->id,
            'deposit_movement_status_id' => $this->estado_en_proceso_id(),
            'employee_id'                => null,
            'recibido_at'                => null,
            'notes'                      => 'Revisar caja 2'."\n".'Frágil',
            'articles'                   => $articles,
        ], $extra));

        $respuesta->assertStatus(201);

        $movimiento = DepositMovement::find($respuesta->json('model.id'));

        $this->assertNotNull($movimiento, 'El POST no dejó el movimiento.');

        return $movimiento;
    }

    /**
     * El fixture del plan (§6): tres renglones, con variante, con código de variante y con código
     * de proveedor. Todos los artículos llevan precio 1234.56 para probar que no sale ninguno.
     *
     * @return array  [movimiento, [articulo1, articulo2, articulo3], variante]
     */
    protected function fixture_completo()
    {
        $tornillo = $this->crear_articulo('Tornillo hexagonal 8mm', ['bar_code' => '7790001']);
        $panuelo = $this->crear_articulo('Pañuelo Ñandú de algodón', ['bar_code' => '7790002']);
        $sin_codigo = $this->crear_articulo('Arandela lisa', ['bar_code' => null, 'provider_code' => 'PX-9']);

        foreach ([$tornillo, $panuelo, $sin_codigo] as $articulo) {
            DB::table('articles')->where('id', $articulo->id)->update([
                'price'       => 1234.56,
                'final_price' => 1234.56,
                'cost'        => 1234.56,
            ]);
            $this->cargar_deposito($articulo, $this->origen, 100);
        }

        $variante = ArticleVariant::create([
            'article_id'          => $panuelo->id,
            'variant_description' => 'Rojo / XL',
            'bar_code'            => 'VAR-55',
            'oculta'              => false,
        ]);

        $movimiento = $this->crear_movimiento([
            [$tornillo, '12.50'],
            [$panuelo, 3, $variante->id],
            [$sin_codigo, '0.25'],
        ]);

        return [$movimiento, [$tornillo, $panuelo, $sin_codigo], $variante];
    }

    /**
     * GET del ticket.
     *
     * @param \App\Models\DepositMovement|int $movimiento
     * @param mixed $ancho  null no manda `ancho_mm`.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_ticket($movimiento, $ancho = 80)
    {
        $id = is_object($movimiento) ? $movimiento->id : $movimiento;

        $query = is_null($ancho) ? '' : '?ancho_mm='.urlencode((string) $ancho);

        return $this->getJson('api/deposit-movement/'.$id.'/thermal-ticket'.$query);
    }

    /**
     * Las líneas de un ticket que tiene que dar 200.
     *
     * @param \App\Models\DepositMovement|int $movimiento
     * @param mixed $ancho
     * @return array
     */
    protected function lineas_de($movimiento, $ancho = 80)
    {
        $respuesta = $this->pedir_ticket($movimiento, $ancho);

        $respuesta->assertStatus(200);

        return $respuesta->json('lineas');
    }

    /**
     * @param \App\Models\DepositMovement $movimiento
     * @return \Illuminate\Testing\TestResponse
     */
    protected function mover_stock($movimiento)
    {
        return $this->postJson('api/deposit-movement/'.$movimiento->id.'/move-stock');
    }

    /**
     * Una línea que contiene el texto (o null).
     *
     * @param array $lineas
     * @param string $texto
     * @return string|null
     */
    protected function linea_que_contiene($lineas, $texto)
    {
        foreach ($lineas as $linea) {
            if (mb_strpos($linea, $texto) !== false) {
                return $linea;
            }
        }

        return null;
    }

    /**
     * Un dueño de otro comercio con la opción encendida y un movimiento propio.
     *
     * @return array  [dueño B, movimiento de B]
     */
    protected function comercio_ajeno()
    {
        $duenio_b = User::create([
            'name'         => 'zz Duenio B ticket termico',
            'company_name' => 'zz Comercio B',
            'email'        => 'zz-duenio-b-'.uniqid().'@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => null,
            'admin_access' => 1,
        ])->fresh();

        $this->opcion(true, $duenio_b->id);

        $movimiento_b = DepositMovement::create([
            'num'                        => 1,
            'user_id'                    => $duenio_b->id,
            'from_address_id'            => $this->origen->id,
            'to_address_id'              => $this->destino->id,
            'deposit_movement_status_id' => $this->estado_en_proceso_id(),
            'notes'                      => 'zz movimiento del comercio B',
        ]);

        return [$duenio_b, $movimiento_b];
    }

    /**
     * Foto de todo lo que imprimir NO puede cambiar (CA12).
     *
     * @param \App\Models\DepositMovement $movimiento
     * @param array $articulos
     * @return array
     */
    protected function foto($movimiento, $articulos)
    {
        $stock = [];
        foreach ($articulos as $articulo) {
            $fila = DB::table('articles')->where('id', $articulo->id)->first();
            $stock[$articulo->id] = [
                'global'     => (float) $fila->stock,
                'origen'     => $this->stock_en_deposito($articulo, $this->origen->id),
                'destino'    => $this->stock_en_deposito($articulo, $this->destino->id),
                'updated_at' => (string) $fila->updated_at,
            ];
        }

        $mov = DB::table('deposit_movements')->where('id', $movimiento->id)->first();

        return [
            'stock'      => $stock,
            'conteos'    => [
                'stock_movements'                 => DB::table('stock_movements')->count(),
                'sales'                           => DB::table('sales')->count(),
                'print_jobs'                      => DB::table('print_jobs')->count(),
                'deposit_movement_modifications'  => DB::table('deposit_movement_modifications')->count(),
            ],
            'movimiento' => [
                'deposit_movement_status_id' => $mov->deposit_movement_status_id,
                'stock_moved_at'             => $mov->stock_moved_at,
                'recibido_at'                => $mov->recibido_at,
                'updated_at'                 => (string) $mov->updated_at,
            ],
        ];
    }

    // ------------------------------------------------------------------------------------------
    // CA1 y CA2 — apagada por defecto, comportamiento previo intacto
    // ------------------------------------------------------------------------------------------

    /**
     * CA1 — apagada por defecto: 403 con el mensaje del contrato, sin datos del movimiento y sin
     * encolar ningún trabajo de impresión.
     *
     * @test
     */
    public function apagada_por_defecto_responde_403_sin_contenido()
    {
        list($movimiento) = $this->fixture_completo();

        $this->assertSame(
            0,
            (int) DB::table('users')->where('id', $this->usuario()->id)->value('deposit_movement_thermal_ticket'),
            'El dueño del fixture nace con la opción apagada.'
        );

        $trabajos_antes = DB::table('print_jobs')->count();

        $respuesta = $this->pedir_ticket($movimiento);

        $respuesta->assertStatus(403);
        $this->assertSame(self::MENSAJE_APAGADA, $respuesta->json('message'));
        $this->assertNull($respuesta->json('lineas'), 'Sin la opción no se devuelve el contenido.');
        $this->assertNull($respuesta->json('payload_base64'), 'Sin la opción no se devuelve el contenido.');
        $this->assertSame($trabajos_antes, DB::table('print_jobs')->count());
    }

    /**
     * CA2 — con la opción apagada o encendida, `show` devuelve los mismos artículos y cantidades.
     *
     * @test
     */
    public function show_y_ruta_del_pdf_no_cambian_con_la_opcion()
    {
        list($movimiento) = $this->fixture_completo();

        $this->opcion(false);
        $apagada = $this->getJson('api/deposit-movement/'.$movimiento->id);
        $apagada->assertStatus(200);

        $this->opcion(true);
        $encendida = $this->getJson('api/deposit-movement/'.$movimiento->id);
        $encendida->assertStatus(200);

        $forma = function ($respuesta) {
            $filas = [];
            foreach ($respuesta->json('model.articles') as $articulo) {
                $filas[] = [$articulo['id'], (float) $articulo['pivot']['amount']];
            }
            return $filas;
        };

        $this->assertCount(3, $forma($apagada));
        $this->assertSame($forma($apagada), $forma($encendida));

        /** La ruta del PDF A4 sigue igual: misma URI, misma acción y mismo middleware. */
        $ruta_pdf = null;
        foreach (Route::getRoutes() as $ruta) {
            if ($ruta->uri() === 'deposit-movement/pdf/{id}') {
                $ruta_pdf = $ruta;
            }
        }

        $this->assertNotNull($ruta_pdf, 'La ruta del PDF A4 tiene que seguir registrada.');
        $this->assertSame('App\Http\Controllers\DepositMovementController@pdf', $ruta_pdf->getActionName());
        $this->assertContains('descarga.comercio:deposit_movement,id', $ruta_pdf->gatherMiddleware());
    }

    /**
     * CA2 — la cola de impresión de la venta sigue aceptando un payload cualquiera (no se tocó).
     *
     * @test
     */
    public function print_jobs_sigue_aceptando_payload()
    {
        $this->opcion(true);

        $duenio = $this->usuario();

        /** Equipo vinculado y en línea, con una impresora reportada. */
        $equipo = PrintAgent::create([
            'user_id'       => $duenio->id,
            'owner_id'      => $duenio->id,
            'token_hash'    => hash('sha256', 'zz-token-ticket-termico'),
            'nombre_equipo' => 'CAJA-ZZ',
            'impresoras'    => json_encode(['XP-80']),
            'last_seen_at'  => now(),
            'vinculado_at'  => now(),
        ]);

        $this->postJson('api/print-jobs', [
            'print_agent_id' => $equipo->id,
            'printer_name'   => 'XP-80',
            'payload_base64' => base64_encode("cualquier cosa\n"),
        ])->assertStatus(201);
    }

    // ------------------------------------------------------------------------------------------
    // CA4 a CA6 — contenido
    // ------------------------------------------------------------------------------------------

    /**
     * CA4 — el dueño imprime con el movimiento pendiente y, después de mover el stock, el
     * ticket sale igual.
     *
     * @test
     */
    public function duenio_imprime_pendiente_y_con_stock_movido()
    {
        list($movimiento) = $this->fixture_completo();
        $this->opcion(true);

        $respuesta = $this->pedir_ticket($movimiento, 80);

        $respuesta->assertStatus(200);
        $this->assertSame(80, (int) $respuesta->json('ancho_mm'));
        $this->assertSame(48, (int) $respuesta->json('caracteres_por_renglon'));

        $lineas_pendiente = $respuesta->json('lineas');
        $fecha = DepositMovement::find($movimiento->id)->created_at->format('d/m/Y H:i');

        $this->assertNotNull($this->linea_que_contiene($lineas_pendiente, 'CONTROL DE MOVIMIENTO'));
        $this->assertNotNull($this->linea_que_contiene($lineas_pendiente, 'Movimiento N° '.$movimiento->num));
        $this->assertNotNull($this->linea_que_contiene($lineas_pendiente, 'Fecha: '.$fecha));
        $this->assertNotNull($this->linea_que_contiene($lineas_pendiente, 'Origen: '.$this->origen->street));
        $this->assertNotNull($this->linea_que_contiene($lineas_pendiente, 'Destino: '.$this->destino->street));
        $this->assertNotNull($this->linea_que_contiene($lineas_pendiente, 'Renglones: 3'));
        $this->assertNotNull($this->linea_que_contiene($lineas_pendiente, 'Observación:'));
        $this->assertNotNull($this->linea_que_contiene($lineas_pendiente, 'Revisar caja 2'));
        $this->assertNotNull($this->linea_que_contiene($lineas_pendiente, 'Frágil'));

        $this->mover_stock($movimiento)->assertStatus(200);

        $this->assertSame($lineas_pendiente, $this->lineas_de($movimiento, 80), 'Con el stock movido el ticket es el mismo.');
    }

    /**
     * CA5 — nunca sale un precio, un costo ni un importe, aunque los artículos los tengan.
     *
     * @test
     */
    public function no_imprime_precios_ni_importes()
    {
        list($movimiento) = $this->fixture_completo();
        $this->opcion(true);

        $lineas = $this->lineas_de($movimiento, 80);

        foreach ($lineas as $linea) {
            foreach (['1234', '$', 'precio', 'Precio', 'total', 'Total', 'IVA', 'importe'] as $prohibido) {
                $this->assertSame(
                    false,
                    mb_strpos($linea, $prohibido),
                    'La línea "'.$linea.'" contiene "'.$prohibido.'": el ticket no lleva precios.'
                );
            }
        }
    }

    /**
     * CA6 — cantidades exactas con coma, variante y el código que corresponde a cada renglón.
     *
     * @test
     */
    public function cantidades_decimales_variantes_y_codigos()
    {
        list($movimiento) = $this->fixture_completo();
        $this->opcion(true);

        $lineas = $this->lineas_de($movimiento, 80);
        $texto = implode("\n", $lineas);

        $this->assertNotNull($this->linea_que_contiene($lineas, '12,5 Tornillo hexagonal 8mm'), $texto);
        $this->assertNotNull($this->linea_que_contiene($lineas, '  3 Pañuelo Ñandú de algodón'), $texto);
        $this->assertNotNull($this->linea_que_contiene($lineas, '0,25 Arandela lisa'), $texto);

        $this->assertStringNotContainsString('12.50', $texto);
        $this->assertStringNotContainsString('0.250', $texto);

        $this->assertNotNull($this->linea_que_contiene($lineas, 'Var: Rojo / XL'), $texto);
        $this->assertNotNull($this->linea_que_contiene($lineas, 'Cód: VAR-55'), 'Con variante sale el código de la variante.');
        $this->assertStringNotContainsString('7790002', $texto, 'El código del artículo no se usa cuando la variante tiene el suyo.');
        $this->assertNotNull($this->linea_que_contiene($lineas, 'Cód: 7790001'), $texto);
        $this->assertNotNull($this->linea_que_contiene($lineas, 'Cód: prov. PX-9'), $texto);
    }

    /**
     * CA6 — un artículo borrado después de crear el movimiento sigue en el ticket y suma a
     * "Renglones".
     *
     * @test
     */
    public function articulo_borrado_sigue_en_el_ticket()
    {
        list($movimiento, $articulos) = $this->fixture_completo();
        $this->opcion(true);

        Article::where('id', $articulos[0]->id)->delete();

        $this->assertNotNull(DB::table('articles')->where('id', $articulos[0]->id)->value('deleted_at'), 'El fixture tiene que borrar el artículo (soft delete).');

        $lineas = $this->lineas_de($movimiento, 80);

        $this->assertNotNull($this->linea_que_contiene($lineas, 'Tornillo hexagonal 8mm'));
        $this->assertNotNull($this->linea_que_contiene($lineas, 'Renglones: 3'));
    }

    /**
     * CA6 — el mismo artículo con dos variantes distintas da dos renglones, cada uno con la suya.
     *
     * @test
     */
    public function mismo_articulo_dos_variantes_dos_renglones()
    {
        $remera = $this->crear_articulo('Remera lisa');

        $roja = ArticleVariant::create(['article_id' => $remera->id, 'variant_description' => 'Roja M', 'oculta' => false]);
        $azul = ArticleVariant::create(['article_id' => $remera->id, 'variant_description' => 'Azul L', 'oculta' => false]);

        $movimiento = $this->crear_movimiento([
            [$remera, 2, $roja->id],
            [$remera, 5, $azul->id],
        ]);

        $this->opcion(true);

        $lineas = $this->lineas_de($movimiento, 80);

        $this->assertNotNull($this->linea_que_contiene($lineas, 'Renglones: 2'), implode("\n", $lineas));
        $this->assertNotNull($this->linea_que_contiene($lineas, 'Var: Roja M'));
        $this->assertNotNull($this->linea_que_contiene($lineas, 'Var: Azul L'));
        $this->assertNotNull($this->linea_que_contiene($lineas, '2 Remera lisa'));
        $this->assertNotNull($this->linea_que_contiene($lineas, '5 Remera lisa'));
    }

    // ------------------------------------------------------------------------------------------
    // CA7 — anchos y nombres largos
    // ------------------------------------------------------------------------------------------

    /**
     * CA7 — para 55, 58, 80 y 72 mm ninguna línea supera los caracteres por renglón.
     *
     * @test
     */
    public function ninguna_linea_supera_el_ancho_55_58_80_72()
    {
        $largo = $this->crear_articulo('Cable unipolar de cobre flexible aislado en PVC 2,5 mm color celeste claro rollo');

        $movimiento = $this->crear_movimiento([[$largo, '1500']]);

        $this->opcion(true);

        foreach ([55 => 33, 58 => 34, 80 => 48, 72 => 43] as $mm => $caracteres) {

            $respuesta = $this->pedir_ticket($movimiento, $mm);
            $respuesta->assertStatus(200);

            $this->assertSame($mm, (int) $respuesta->json('ancho_mm'));
            $this->assertSame($caracteres, (int) $respuesta->json('caracteres_por_renglon'), 'Ancho '.$mm.' mm.');

            foreach ($respuesta->json('lineas') as $linea) {
                $this->assertLessThanOrEqual(
                    $caracteres,
                    mb_strlen($linea),
                    'A '.$mm.' mm la línea "'.$linea.'" supera '.$caracteres.' caracteres.'
                );
            }
        }
    }

    /**
     * CA7 — un nombre de 120 caracteres con una palabra de 60 letras se parte en varios renglones
     * con sangría y no pierde ningún carácter.
     *
     * @test
     */
    public function nombre_largo_se_parte_sin_perder_texto()
    {
        $palabra_larga = str_repeat('Z', 60);
        $nombre = 'Manguera reforzada '.$palabra_larga.' para riego de jardin y huerta familiar de uso intensivo';
        $this->assertGreaterThanOrEqual(120, mb_strlen($nombre) + 12, 'El fixture tiene que ser un nombre largo.');

        $articulo = $this->crear_articulo($nombre);

        $movimiento = $this->crear_movimiento([[$articulo, 7]], ['notes' => null]);

        $this->opcion(true);

        $lineas = $this->lineas_de($movimiento, 80);

        /** Las líneas del renglón: entre el primer y el segundo separador. */
        $separadores = [];
        foreach ($lineas as $indice => $linea) {
            if (preg_match('/^-{48}$/', $linea)) {
                $separadores[] = $indice;
            }
        }
        $this->assertGreaterThanOrEqual(3, count($separadores), implode("\n", $lineas));

        $bloque = array_slice($lineas, $separadores[1] + 1, $separadores[2] - $separadores[1] - 1);

        $this->assertGreaterThan(1, count($bloque), 'El nombre largo ocupa más de un renglón.');

        $this->assertSame(
            '7'.preg_replace('/\s+/', '', $nombre),
            preg_replace('/\s+/', '', implode('', $bloque)),
            'El nombre partido tiene que dar el mismo texto al juntar los trozos.'
        );

        /** Los renglones siguientes al primero van con sangría. */
        $this->assertSame(' ', mb_substr($bloque[1], 0, 1), 'Los trozos siguientes llevan sangría.');
    }

    /**
     * CA7 — una cantidad larga no se corta ni a 40 mm (24 caracteres).
     *
     * @test
     */
    public function cantidad_larga_no_se_corta_en_40mm()
    {
        $articulo = $this->crear_articulo('Tuerca zincada');

        $movimiento = $this->crear_movimiento([[$articulo, '1234567.25']]);

        $this->opcion(true);

        $respuesta = $this->pedir_ticket($movimiento, 40);
        $respuesta->assertStatus(200);

        $this->assertSame(24, (int) $respuesta->json('caracteres_por_renglon'));
        $this->assertNotNull($this->linea_que_contiene($respuesta->json('lineas'), '1234567,25'), implode("\n", $respuesta->json('lineas')));
    }

    /**
     * CA7 — sin `ancho_mm` el ancho es 80.
     *
     * @test
     */
    public function sin_ancho_usa_80()
    {
        list($movimiento) = $this->fixture_completo();
        $this->opcion(true);

        $respuesta = $this->pedir_ticket($movimiento, null);

        $respuesta->assertStatus(200);
        $this->assertSame(80, (int) $respuesta->json('ancho_mm'));
        $this->assertSame(48, (int) $respuesta->json('caracteres_por_renglon'));
    }

    // ------------------------------------------------------------------------------------------
    // CA8 — bytes
    // ------------------------------------------------------------------------------------------

    /**
     * CA8 — el payload es ESC/POS en CP850, con un solo corte y sin bytes de control sueltos.
     *
     * @test
     */
    public function bytes_cp850_y_sin_caracteres_de_control()
    {
        $articulo = $this->crear_articulo('Ñandú ñ á ú 5° “comilla” fin');

        $movimiento = $this->crear_movimiento([[$articulo, 2]], ['notes' => null]);

        $this->opcion(true);

        $respuesta = $this->pedir_ticket($movimiento, 80);
        $respuesta->assertStatus(200);

        $bytes = base64_decode($respuesta->json('payload_base64'), true);

        $this->assertNotFalse($bytes, 'payload_base64 tiene que ser base64 válido.');
        $this->assertSame("\x1B\x74\x02", substr($bytes, 0, 3), 'Arranca con ESC t 2 (CP850).');
        $this->assertSame("\x1D\x56\x00\n", substr($bytes, -4), 'Termina con el corte de papel.');
        $this->assertSame(1, substr_count($bytes, "\x1D\x56"), 'Un solo corte en todo el payload.');

        $this->assertStringContainsString("\xA5", $bytes, 'Ñ = 0xA5');
        $this->assertStringContainsString("\xA4", $bytes, 'ñ = 0xA4');
        $this->assertStringContainsString("\xA0", $bytes, 'á = 0xA0');
        $this->assertStringContainsString("\xF8", $bytes, '° = 0xF8');
        $this->assertStringContainsString("\xA3", $bytes, 'ú = 0xA3');

        $this->assertStringNotContainsString("\x1C", $bytes, 'Las comillas tipográficas no pueden producir 0x1C.');

        /** Sin las secuencias de comando conocidas, no queda ningún byte < 0x20 salvo "\n". */
        $resto = str_replace([
            TicketComanderaEscPos::CORTE,
            TicketComanderaEscPos::INICIO,
            TicketComanderaEscPos::NEGRITA_SI,
            TicketComanderaEscPos::NEGRITA_NO,
            TicketComanderaEscPos::TAMANO_NORMAL,
        ], '', $bytes);

        for ($i = 0; $i < strlen($resto); $i++) {
            $byte = ord($resto[$i]);
            $this->assertTrue($byte >= 0x20 || $byte === 0x0A, 'Byte de control inesperado 0x'.dechex($byte).' en la posición '.$i.'.');
        }
    }

    // ------------------------------------------------------------------------------------------
    // CA9 — ancho incompatible
    // ------------------------------------------------------------------------------------------

    /**
     * CA9 — 30, 121 y "abc" dan 422 con el mensaje del contrato; 40 y 120 imprimen.
     *
     * @test
     */
    public function ancho_fuera_de_rango_responde_422()
    {
        list($movimiento) = $this->fixture_completo();
        $this->opcion(true);

        foreach ([30, 121, 'abc'] as $ancho) {

            $respuesta = $this->pedir_ticket($movimiento, $ancho);

            $respuesta->assertStatus(422);
            $this->assertSame(
                'El ancho configurado en este puesto ('.$ancho.' mm) no corresponde a un rollo de ticket. '
                .'Configurá un rollo de entre 40 y 120 mm (por ejemplo 55, 58 u 80 mm) en la impresora del puesto.',
                $respuesta->json('message')
            );
            $this->assertNull($respuesta->json('payload_base64'));
        }

        $this->pedir_ticket($movimiento, 40)->assertStatus(200);
        $this->pedir_ticket($movimiento, 120)->assertStatus(200);
    }

    // ------------------------------------------------------------------------------------------
    // CA10 — lista extensa
    // ------------------------------------------------------------------------------------------

    /**
     * CA10 — 150 renglones salen en un solo request, con todos los nombres, un solo corte y
     * sin una consulta de variante por renglón.
     *
     * @test
     */
    public function lista_de_150_renglones_sin_n_mas_1()
    {
        $duenio = $this->usuario();
        $renglones = [];

        for ($i = 1; $i <= 150; $i++) {
            $articulo = Article::create([
                'name'    => 'zz Articulo masivo '.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'user_id' => $duenio->id,
            ]);

            $variante_id = null;
            if ($i % 5 === 0) {
                $variante_id = ArticleVariant::create([
                    'article_id'          => $articulo->id,
                    'variant_description' => 'Talle '.$i,
                    'oculta'              => false,
                ])->id;
            }

            $renglones[] = [$articulo, $i, $variante_id];
        }

        $movimiento = $this->crear_movimiento($renglones);

        $this->opcion(true);

        DB::connection()->enableQueryLog();

        $respuesta = $this->pedir_ticket($movimiento, 80);

        $consultas = DB::connection()->getQueryLog();
        DB::connection()->disableQueryLog();

        $respuesta->assertStatus(200);

        $lineas = $respuesta->json('lineas');
        $texto = implode("\n", $lineas);

        $this->assertNotNull($this->linea_que_contiene($lineas, 'Renglones: 150'));

        for ($i = 1; $i <= 150; $i++) {
            $this->assertStringContainsString('zz Articulo masivo '.str_pad((string) $i, 3, '0', STR_PAD_LEFT), $texto);
        }

        $bytes = base64_decode($respuesta->json('payload_base64'), true);
        $this->assertSame(1, substr_count($bytes, "\x1D\x56"), 'Un solo corte.');

        $consultas_de_variantes = 0;
        foreach ($consultas as $consulta) {
            if (stripos($consulta['query'], 'article_variants') !== false) {
                $consultas_de_variantes++;
            }
        }
        $this->assertLessThanOrEqual(1, $consultas_de_variantes, 'Las variantes se cargan en una sola consulta.');
    }

    // ------------------------------------------------------------------------------------------
    // CA11 — autorización y aislamiento
    // ------------------------------------------------------------------------------------------

    /**
     * CA11 — un empleado sin ningún permiso imprime lo mismo que el dueño, pendiente y movido.
     *
     * @test
     */
    public function empleado_sin_permisos_imprime()
    {
        list($movimiento) = $this->fixture_completo();
        $this->opcion(true);

        $lineas_duenio = $this->lineas_de($movimiento, 80);

        $empleado = $this->crear_empleado('zz Empleado sin permisos');
        $this->actuar_como($empleado);

        $this->assertSame($lineas_duenio, $this->lineas_de($movimiento, 80), 'Pendiente.');

        $this->actuar_como($this->usuario());
        $this->mover_stock($movimiento)->assertStatus(200);

        $this->actuar_como($empleado);
        $this->assertSame($lineas_duenio, $this->lineas_de($movimiento, 80), 'Con el stock movido.');
    }

    /**
     * CA11 — otro comercio recibe 404 con el mensaje de `show` y sin contenido, el dueño y su empleado.
     *
     * @test
     */
    public function otro_comercio_recibe_404()
    {
        list($movimiento) = $this->fixture_completo();
        $this->opcion(true);

        list($duenio_b, $movimiento_b) = $this->comercio_ajeno();
        $empleado_b = $this->crear_empleado('zz Empleado de B', $duenio_b->id);

        foreach ([$duenio_b, $empleado_b] as $intruso) {

            $this->actuar_como($intruso);

            $respuesta = $this->pedir_ticket($movimiento, 80);

            $respuesta->assertStatus(404);
            $this->assertSame(self::MENSAJE_NO_ENCONTRADO, $respuesta->json('message'));
            $this->assertNull($respuesta->json('lineas'));
            $this->assertNull($respuesta->json('payload_base64'));
        }

        /** Y el dueño A tampoco puede ver el movimiento de B. */
        $this->actuar_como($this->usuario());
        $this->pedir_ticket($movimiento_b, 80)->assertStatus(404);

        /** Un id inexistente. */
        $this->pedir_ticket(99999999, 80)->assertStatus(404);
    }

    /**
     * CA11 — sin sesión, 401.
     *
     * @test
     */
    public function sin_sesion_401()
    {
        list($movimiento) = $this->fixture_completo();
        $this->opcion(true);

        Auth::guard('web')->logout();
        Auth::forgetGuards();

        $this->getJson('api/deposit-movement/'.$movimiento->id.'/thermal-ticket?ancho_mm=80')->assertStatus(401);
    }

    /**
     * CA11 — una transferencia entre unidades se imprime desde su propia pantalla: 422.
     *
     * @test
     */
    public function transferencia_422()
    {
        list($movimiento) = $this->fixture_completo();
        $this->opcion(true);

        DB::table('deposit_movements')->where('id', $movimiento->id)->update(['transfer_status' => 'pedido']);

        $respuesta = $this->pedir_ticket($movimiento, 80);

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_TRANSFERENCIA, $respuesta->json('message'));
        $this->assertNull($respuesta->json('lineas'));
    }

    // ------------------------------------------------------------------------------------------
    // CA12 — imprimir no altera nada
    // ------------------------------------------------------------------------------------------

    /**
     * CA12 — imprimir y reimprimir no tocan stock, ventas, cola de impresión ni el movimiento, con
     * el movimiento pendiente y con el stock ya movido.
     *
     * @test
     */
    public function imprimir_y_reimprimir_no_alteran_stock_ventas_ni_movimiento()
    {
        list($movimiento, $articulos) = $this->fixture_completo();
        $this->opcion(true);

        $antes = $this->foto($movimiento, $articulos);

        $this->pedir_ticket($movimiento, 80)->assertStatus(200);
        $this->pedir_ticket($movimiento, 80)->assertStatus(200);

        $this->assertSame($antes, $this->foto($movimiento, $articulos), 'Pendiente: imprimir y reimprimir no cambian nada.');

        $this->mover_stock($movimiento)->assertStatus(200);

        $antes_movido = $this->foto($movimiento, $articulos);

        $this->pedir_ticket($movimiento, 80)->assertStatus(200);
        $this->pedir_ticket($movimiento, 58)->assertStatus(200);

        $this->assertSame($antes_movido, $this->foto($movimiento, $articulos), 'Movido: imprimir y reimprimir no cambian nada.');
    }
}
