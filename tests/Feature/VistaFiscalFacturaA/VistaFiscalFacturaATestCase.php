<?php

namespace Tests\Feature\VistaFiscalFacturaA;

use App\Http\Controllers\Helpers\AfipHelper;
use App\Models\AfipInformation;
use App\Models\AfipTicket;
use App\Models\AfipTipoComprobante;
use App\Models\Article;
use App\Models\Client;
use App\Models\Combo;
use App\Models\Discount;
use App\Models\Iva;
use App\Models\IvaCondition;
use App\Models\Sale;
use App\Models\Service;
use App\Models\Surchage;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Base común de la suite «vista fiscal de Factura A en Vender» (misión soporte-t205-m75, ticket #205 de
 * Doblep Herrajes).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUÉ SE PRUEBA Y POR QUÉ
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Con la opción por negocio `users.vender_factura_a_iva_summary` prendida (apagada por defecto),
 *  `POST api/sale-fiscal-preview` recibe el BORRADOR de una venta de Vender y devuelve el subtotal sin IVA,
 *  el IVA por alícuota y el total con IVA calculados con el MISMO código que la emisión (`AfipHelper::getImportes()`),
 *  sin guardar nada, sin emitir y sin tocar ARCA.
 *
 *  El contrato completo está en `.mision/PLAN.md` §2.4. Esta base arma la escena y ofrece las dos referencias
 *  contra las que se coteja el endpoint:
 *
 *   1. `importes_de_emision($venta)`: lo que da `AfipHelper::getImportes()` sobre la venta REALMENTE guardada
 *      por `POST api/sale` (armado igual que `SaleHelper::set_total_a_facturar()`).
 *   2. `sales.total_a_facturar`: el total que el propio `POST api/sale` deja guardado.
 *
 *  Los números fijos que aparecen en los tests de desglose (4.104,00, 3.878,28, etc.) son los del plan, y TODOS
 *  se contrastan además con esas dos referencias (`cotejar_con_la_emision()`): un número escrito a mano que la
 *  emisión no confirma no sirve de nada.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  COSAS DEL ENTORNO
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  1. `DatabaseTransactions` (de `EmpresaTestCase`), nunca `RefreshDatabase`: la base del slot está sembrada
 *     con `TestingFerreteriaSeeder`.
 *  2. `SaleController::store()` tiene una guarda anti-duplicados (mismo comercio, cliente y total dentro de 5
 *     segundos devuelve 200 vacío en vez de 201). Por eso cada POST de venta de esta suite adelanta el reloj
 *     (`guardar_venta()`), y el reloj se restaura en `tearDown()`.
 *  3. Los artículos del fixture se resuelven por nombre; los que no existen en el seeder (alícuota '50', los de
 *     la otra cuenta) se crean dentro de la transacción del test y se deshacen solos.
 *
 * IMPORTANTE: el código de esta suite es PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
abstract class VistaFiscalFacturaATestCase extends EmpresaTestCase
{
    /** Ruta del endpoint de previsualización. */
    const RUTA = 'api/sale-fiscal-preview';

    /** Columna de `users` que prende la opción (apagada por defecto). */
    const COLUMNA = 'vender_factura_a_iva_summary';

    /** Tolerancia de plata: nunca igualdad exacta sobre floats. */
    const DELTA = 0.01;

    /** Etiqueta con la que el registro de cambios del perfil nombra la opción. */
    const ETIQUETA = 'Mostrar el IVA de la Factura A mientras se carga en Vender';

    /** Alícuota que ARCA no reconoce y que el seeder de IVAs siembra (`IvaSeeder`). */
    const ALICUOTA_DESCONOCIDA = '50';

    /** @var \App\Models\User El dueño del fixture (cuenta A). */
    protected $dueno;

    /** @var \App\Models\AfipInformation Punto de venta Responsable inscripto de la cuenta A. */
    protected $punto_de_venta;

    /** @var \App\Models\Client Cliente Responsable inscripto con CUIT de la cuenta A. */
    protected $cliente_ri;

    /** @var int Secuencia que se manda en cada consulta (el endpoint la devuelve tal cual). */
    protected $secuencia = 0;

    /** @var int Segundos acumulados que se adelantó el reloj para esquivar la guarda anti-duplicados. */
    protected $segundos_adelantados = 0;

    /**
     * Arma la escena común: el dueño con la opción PRENDIDA, su punto de venta RI y un cliente RI.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = $this->comercio();

        $this->segundos_adelantados = 0;
        $this->secuencia = 0;

        $this->punto_de_venta = AfipInformation::where('user_id', $this->dueno->id)->orderBy('id')->first();

        $this->assertNotNull($this->punto_de_venta, 'Falta el punto de venta del fixture.');
        $this->assertSame(
            'Responsable inscripto',
            optional($this->punto_de_venta->iva_condition)->name,
            'El punto de venta del fixture tiene que ser Responsable inscripto.'
        );

        $this->cliente_ri = $this->crear_cliente_ri($this->dueno->id, 'Cliente RI de la vista fiscal');

        $this->opcion(true);
    }

    /**
     * Restaura el reloj que `guardar_venta()` adelantó.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Escena
    // ---------------------------------------------------------------------

    /**
     * El dueño del fixture.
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
     * Prende o apaga la opción de un dueño por query directa.
     *
     * @param  bool      $prendida
     * @param  int|null  $user_id  Por defecto, el dueño del fixture.
     * @return void
     */
    protected function opcion($prendida, $user_id = null)
    {
        DB::table('users')
            ->where('id', is_null($user_id) ? $this->comercio()->id : $user_id)
            ->update([self::COLUMNA => $prendida ? 1 : 0]);
    }

    /**
     * El valor crudo de la opción de un usuario.
     *
     * @param  int  $user_id
     * @return int
     */
    protected function valor_de_la_opcion($user_id)
    {
        return (int) DB::table('users')->where('id', $user_id)->value(self::COLUMNA);
    }

    /**
     * Crea un cliente Responsable inscripto con CUIT para un dueño.
     *
     * @param  int     $dueno_id
     * @param  string  $nombre
     * @return \App\Models\Client
     */
    protected function crear_cliente_ri($dueno_id, $nombre)
    {
        $condicion = IvaCondition::where('name', 'Responsable inscripto')->first();

        $this->assertNotNull($condicion, 'Falta la condición "Responsable inscripto" en la base de testing.');

        return Client::create([
            'name'             => $nombre,
            'user_id'          => $dueno_id,
            'cuit'             => '20111111112',
            'iva_condition_id' => $condicion->id,
        ]);
    }

    /**
     * Crea otro dueño (cuenta B) con su punto de venta RI, un artículo, un servicio y un combo, para probar el
     * aislamiento entre cuentas. El nombre y el precio de sus cosas son reconocibles en una respuesta.
     *
     * @return array  ['dueno', 'punto_de_venta', 'articulo', 'servicio', 'combo']
     */
    protected function crear_cuenta_b()
    {
        $dueno_b = User::create([
            'name'     => 'Dueño B de la vista fiscal',
            'email'    => 'dueno-b-vista-fiscal-'.uniqid().'@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        $condicion = IvaCondition::where('name', 'Responsable inscripto')->first();

        $punto_de_venta_b = AfipInformation::create([
            'user_id'                => $dueno_b->id,
            'punto_venta'            => 7,
            'iva_condition_id'       => $condicion->id,
            'description'            => 'Punto de venta de la cuenta B',
            'razon_social'           => 'Cuenta B SA',
            'domicilio_comercial'    => 'Calle Falsa 123',
            'cuit'                   => '20222222223',
            'ingresos_brutos'        => '20222222223',
            'inicio_actividades'     => '2020-01-01',
            'afip_ticket_production' => 0,
        ]);

        $articulo_b = Article::create([
            'name'    => 'Articulo secreto de la cuenta B',
            'user_id' => $dueno_b->id,
            'iva_id'  => $this->iva_id('21'),
            'cost'    => 10,
            'price'   => 7777,
            'num'     => 1,
            'status'  => 'active',
        ]);

        $servicio_b = Service::create([
            'name'    => 'Servicio secreto de la cuenta B',
            'price'   => 8888,
            'user_id' => $dueno_b->id,
        ]);

        $combo_b = Combo::create([
            'num'     => 9301,
            'name'    => 'Combo secreto de la cuenta B',
            'price'   => 9999,
            'cost'    => 0,
            'user_id' => $dueno_b->id,
        ]);

        return [
            'dueno'          => $dueno_b,
            'punto_de_venta' => $punto_de_venta_b,
            'articulo'       => $articulo_b,
            'servicio'       => $servicio_b,
            'combo'          => $combo_b,
        ];
    }

    /**
     * El id de una alícuota de la tabla global `ivas` por su valor de texto ('21', '10.5', 'Exento', ...).
     *
     * @param  string  $porcentaje
     * @return int
     */
    protected function iva_id($porcentaje)
    {
        $iva = Iva::where('percentage', $porcentaje)->first();

        $this->assertNotNull($iva, 'Falta el IVA "'.$porcentaje.'" en la tabla ivas.');

        return $iva->id;
    }

    /**
     * El id de un tipo de comprobante por su código de ARCA (1 = A, 6 = B, 11 = C, 201 = FCE A).
     *
     * @param  int  $codigo
     * @return int
     */
    protected function tipo_comprobante_id($codigo)
    {
        $tipo = AfipTipoComprobante::where('codigo', $codigo)->first();

        $this->assertNotNull($tipo, 'Falta el tipo de comprobante de código '.$codigo.'.');

        return $tipo->id;
    }

    /**
     * Un artículo del dueño del fixture, por nombre.
     *
     * @param  string  $nombre
     * @return \App\Models\Article
     */
    protected function articulo_del_dueno($nombre)
    {
        $articulo = Article::where('name', $nombre)->where('user_id', $this->dueno->id)->first();

        $this->assertNotNull($articulo, 'Falta el artículo "'.$nombre.'" del fixture.');

        return $articulo;
    }

    /** @return \App\Models\Article «Martillo acero», IVA 21. */
    protected function martillo()
    {
        return $this->articulo_del_dueno('Martillo acero');
    }

    /** @return \App\Models\Article «Cuchilla», IVA 10,5. */
    protected function tornillo()
    {
        return $this->articulo_del_dueno('Cuchilla');
    }

    /** @return \App\Models\Article «Cuchara», IVA Exento. */
    protected function semilla_exenta()
    {
        return $this->articulo_del_dueno('Cuchara');
    }

    /** @return \App\Models\Article «Pintura para cama», IVA No Gravado. */
    protected function libro_no_gravado()
    {
        return $this->articulo_del_dueno('Pintura para cama');
    }

    /**
     * Un artículo del dueño con la alícuota '50', que ARCA no reconoce.
     *
     * @return \App\Models\Article
     */
    protected function articulo_al_50()
    {
        return Article::create([
            'name'    => 'Articulo al 50',
            'user_id' => $this->dueno->id,
            'iva_id'  => $this->iva_id(self::ALICUOTA_DESCONOCIDA),
            'cost'    => 10,
            'price'   => 100,
            'num'     => 90001,
            'status'  => 'active',
        ]);
    }

    /**
     * Un descuento del dueño (no atado a un cliente).
     *
     * @param  float  $porcentaje
     * @return \App\Models\Discount
     */
    protected function crear_descuento($porcentaje)
    {
        return Discount::create([
            'num'        => 9001,
            'name'       => 'Descuento de la vista fiscal',
            'percentage' => $porcentaje,
            'user_id'    => $this->dueno->id,
            'client_id'  => null,
        ]);
    }

    /**
     * Un recargo del dueño.
     *
     * @param  float  $porcentaje
     * @return \App\Models\Surchage
     */
    protected function crear_recargo($porcentaje)
    {
        return Surchage::create([
            'num'        => 9001,
            'name'       => 'Recargo de la vista fiscal',
            'percentage' => $porcentaje,
            'user_id'    => $this->dueno->id,
        ]);
    }

    // ---------------------------------------------------------------------
    // Payloads
    // ---------------------------------------------------------------------

    /**
     * Un renglón de artículo como lo manda Vender (lista de `items`).
     *
     * @param  \App\Models\Article  $articulo
     * @param  float                $precio    `price_vender` (con IVA incluido, como en Vender).
     * @param  float                $cantidad
     * @param  array                $extra     Claves que pisan o agregan (`discount`, `varios_precios`, ...).
     * @return array
     */
    protected function renglon($articulo, $precio, $cantidad, $extra = [])
    {
        $articulo->load('iva');

        return array_merge([
            'is_article'         => true,
            'id'                 => $articulo->id,
            'name'               => $articulo->name,
            'amount'             => $cantidad,
            'price_vender'       => $precio,
            'discount'           => null,
            'iva_id'             => $articulo->iva_id,
            'iva'                => ['percentage' => optional($articulo->iva)->percentage],
            'article_variant_id' => 0,
        ], $extra);
    }

    /**
     * El escenario E1 del plan: Martillo 1.210 × 2, Tornillo 221 × 4, Semilla exenta 500 × 1 y Libro no
     * gravado 300 × 1. Neto 2.800 + exento 500 + no gravado 300; IVA 504; total 4.104.
     *
     * @return array  Lista de `items`.
     */
    protected function items_e1()
    {
        return [
            $this->renglon($this->martillo(), 1210, 2),
            $this->renglon($this->tornillo(), 221, 4),
            $this->renglon($this->semilla_exenta(), 500, 1),
            $this->renglon($this->libro_no_gravado(), 300, 1),
        ];
    }

    /**
     * El total de pantalla de una lista de renglones (precio × cantidad con el descuento del renglón), que es
     * lo que Vender manda en `total` cuando no hay ajustes de venta.
     *
     * @param  array  $items
     * @return float
     */
    protected function total_de_pantalla($items)
    {
        $total = 0;

        foreach ($items as $item) {

            $descuento = isset($item['discount']) ? (float) $item['discount'] : 0;

            $total += $item['price_vender'] * (1 - $descuento / 100) * $item['amount'];
        }

        return round($total, 2);
    }

    /**
     * Payload común a `POST api/sale` y a `POST api/sale-fiscal-preview` (el preview ignora lo que no usa).
     * Es UNO solo para los dos endpoints: así el cotejo compara el mismo borrador contra la venta real.
     *
     * @param  array  $items
     * @param  array  $overrides  Claves que pisan o agregan.
     * @return array
     */
    protected function payload($items, $overrides = [])
    {
        $payload = [
            'client_id'                          => $this->cliente_ri->id,
            'address_id'                         => null,
            'afip_information_id'                => $this->punto_de_venta->id,
            'afip_tipo_comprobante_id'           => $this->tipo_comprobante_id(1),
            'save_current_acount'                => 0,
            'omitir_en_cuenta_corriente'         => 1,
            'to_check'                           => 0,
            'discounts_in_services'              => 1,
            'surchages_in_services'              => 1,
            'aplicar_descuentos_directo_a_items' => 0,
            'aplicar_recargos_directo_a_items'   => 0,
            'employee_id'                        => null,
            'terminada'                          => 1,
            'seller_id'                          => null,
            'cantidad_cuotas'                    => null,
            'cuota_descuento'                    => 0,
            'cuota_recargo'                      => 0,
            'caja_id'                            => null,
            'descuento'                          => 0,
            'moneda_id'                          => 1,
            'valor_dolar'                        => null,
            'forzar_total_monto'                 => null,
            'puntos_canjeados'                   => 0,
            'discounts'                          => [],
            'surchages'                          => [],
            'items'                              => $items,
        ];

        $payload = array_merge($payload, $overrides);

        // El subtotal y el total de pantalla se calculan al final para que respeten los `items` finales,
        // salvo que el test los haya fijado a mano.
        if (!array_key_exists('total', $payload)) {
            $payload['total'] = $this->total_de_pantalla($payload['items']);
        }

        if (!array_key_exists('sub_total', $payload)) {
            $payload['sub_total'] = $payload['total'];
        }

        return $payload;
    }

    // ---------------------------------------------------------------------
    // Llamadas
    // ---------------------------------------------------------------------

    /**
     * Pide la previsualización fiscal y devuelve la respuesta (con la `secuencia` autoincremental).
     *
     * @param  array  $payload
     * @return \Illuminate\Testing\TestResponse
     */
    protected function previsualizar($payload)
    {
        $this->secuencia++;

        return $this->postJson(self::RUTA, array_merge($payload, ['secuencia' => $this->secuencia]));
    }

    /**
     * Pide la previsualización y devuelve el cuerpo decodificado, exigiendo HTTP 200.
     *
     * @param  array  $payload
     * @return array
     */
    protected function previsualizar_ok($payload)
    {
        $response = $this->previsualizar($payload);

        $response->assertStatus(200);

        $cuerpo = json_decode($response->getContent(), true);

        $this->assertIsArray($cuerpo, 'La previsualización no devolvió JSON.');

        return $cuerpo;
    }

    /**
     * Guarda una venta por el endpoint real (`POST api/sale`) y devuelve la venta leída de la base.
     *
     * Adelanta el reloj 10 segundos por llamada para esquivar la guarda anti-duplicados.
     *
     * @param  array  $payload
     * @return \App\Models\Sale
     */
    protected function guardar_venta($payload)
    {
        $this->segundos_adelantados += 10;

        Carbon::setTestNow(Carbon::now()->addSeconds($this->segundos_adelantados));

        $response = $this->postJson('api/sale', $payload);

        if ($response->getStatusCode() >= 500) {
            $this->fail('POST api/sale devolvió '.$response->getStatusCode().': '.$response->getContent());
        }

        $response->assertStatus(201);

        $cuerpo = json_decode($response->getContent(), true);

        $this->assertArrayHasKey('model', $cuerpo, 'POST api/sale no devolvió la venta creada.');

        return Sale::find($cuerpo['model']['id']);
    }

    // ---------------------------------------------------------------------
    // La referencia: el cálculo real de la emisión
    // ---------------------------------------------------------------------

    /**
     * `AfipHelper::getImportes()` sobre una venta YA GUARDADA, armado igual que `SaleHelper::set_total_a_facturar()`:
     * un ticket sin guardar con el punto de venta y el tipo de la venta. Es el cálculo con el que se emite.
     *
     * @param  \App\Models\Sale  $venta
     * @return array  El arreglo crudo de `getImportes()`.
     */
    protected function importes_de_emision($venta)
    {
        $venta = Sale::find($venta->id);

        $ticket = new AfipTicket();
        $ticket->afip_information_id = $venta->afip_information_id;
        $ticket->afip_tipo_comprobante_id = $venta->afip_tipo_comprobante_id;
        $ticket->facturar_importe_personalizado = null;
        $ticket->sale = $venta;

        $helper = new AfipHelper($ticket);

        return $helper->getImportes();
    }

    /**
     * Compara, campo por campo, el bloque `importes` de la previsualización contra el cálculo real de la
     * emisión sobre la venta que guarda `POST api/sale` con el MISMO payload, y contra `sales.total_a_facturar`.
     *
     * Campos: neto gravado, no gravado, exento, IVA total, total y cada alícuota (base e IVA). El mapeo de
     * nombres es el del contrato (PLAN §2.4): `neto_gravado` = `gravado`, `no_gravado` = `neto_no_gravado`,
     * `iva_total` = `iva`.
     *
     * @param  array  $payload  El borrador (el mismo se manda a los dos endpoints).
     * @return array  Los `importes` de la previsualización, por si el test quiere afirmar algo más.
     */
    protected function cotejar_con_la_emision($payload)
    {
        $cuerpo = $this->previsualizar_ok($payload);

        $this->assertSame('ok', $cuerpo['estado'], 'La previsualización tendría que estar ok: '.json_encode($cuerpo));

        $importes = $cuerpo['importes'];

        $venta = $this->guardar_venta($payload);

        $emision = $this->importes_de_emision($venta);

        $this->assertEqualsWithDelta((float) $emision['gravado'], (float) $importes['neto_gravado'], self::DELTA, 'neto gravado');
        $this->assertEqualsWithDelta((float) $emision['neto_no_gravado'], (float) $importes['no_gravado'], self::DELTA, 'no gravado');
        $this->assertEqualsWithDelta((float) $emision['exento'], (float) $importes['exento'], self::DELTA, 'exento');
        $this->assertEqualsWithDelta((float) $emision['iva'], (float) $importes['iva_total'], self::DELTA, 'IVA total');
        $this->assertEqualsWithDelta((float) $emision['total'], (float) $importes['total'], self::DELTA, 'total con IVA');

        // El total que el propio POST api/sale dejó guardado es el mismo número.
        $this->assertEqualsWithDelta(
            (float) $venta->fresh()->total_a_facturar,
            (float) $importes['total'],
            self::DELTA,
            'importes.total tiene que ser sales.total_a_facturar'
        );

        // Cada alícuota con importe de la emisión aparece en la previsualización con la misma base y el mismo IVA.
        $this->cotejar_alicuotas($emision, $importes['alicuotas']);

        // El subtotal sin IVA es la suma de los tres netos.
        $this->assertEqualsWithDelta(
            (float) $emision['gravado'] + (float) $emision['neto_no_gravado'] + (float) $emision['exento'],
            (float) $importes['subtotal_sin_iva'],
            self::DELTA,
            'subtotal sin IVA'
        );

        return $importes;
    }

    /**
     * Compara las alícuotas del cálculo de emisión con las de la previsualización.
     *
     * La emisión las devuelve en `ivas` (una fila por bucket con `Id`, `BaseImp` e `Importe`); la
     * previsualización, en `alicuotas` (`clave`, `base_imponible`, `iva`). Se comparan como multiconjunto de
     * pares (base, IVA) con importe distinto de cero, sin depender del Id de ARCA ni del orden.
     *
     * @param  array  $emision     Arreglo crudo de `getImportes()`.
     * @param  array  $alicuotas   Lista `alicuotas` de la previsualización.
     * @return void
     */
    protected function cotejar_alicuotas($emision, $alicuotas)
    {
        $esperadas = [];

        foreach ($emision['ivas'] as $fila) {

            if (abs((float) $fila['BaseImp']) < 0.005 && abs((float) $fila['Importe']) < 0.005) {
                continue;
            }

            $esperadas[] = sprintf('%.2f|%.2f', (float) $fila['BaseImp'], (float) $fila['Importe']);
        }

        $obtenidas = [];

        foreach ($alicuotas as $fila) {
            $obtenidas[] = sprintf('%.2f|%.2f', (float) $fila['base_imponible'], (float) $fila['iva']);
        }

        sort($esperadas);
        sort($obtenidas);

        $this->assertSame($esperadas, $obtenidas, 'Las alícuotas (base|IVA) de la previsualización tienen que ser las de la emisión.');
    }

    /**
     * Afirma el bloque `importes` contra números explícitos (los del plan). Siempre se usa junto con
     * `cotejar_con_la_emision()` sobre el mismo payload.
     *
     * @param  array  $importes
     * @param  array  $esperado  Claves: neto_gravado, no_gravado, exento, iva_total, total y
     *                           `alicuotas` => [clave => [base, iva]].
     * @return void
     */
    protected function assert_importes($importes, $esperado)
    {
        $this->assertEqualsWithDelta($esperado['neto_gravado'], (float) $importes['neto_gravado'], self::DELTA, 'neto_gravado');
        $this->assertEqualsWithDelta($esperado['no_gravado'], (float) $importes['no_gravado'], self::DELTA, 'no_gravado');
        $this->assertEqualsWithDelta($esperado['exento'], (float) $importes['exento'], self::DELTA, 'exento');
        $this->assertEqualsWithDelta(
            $esperado['neto_gravado'] + $esperado['no_gravado'] + $esperado['exento'],
            (float) $importes['subtotal_sin_iva'],
            self::DELTA,
            'subtotal_sin_iva'
        );
        $this->assertEqualsWithDelta($esperado['iva_total'], (float) $importes['iva_total'], self::DELTA, 'iva_total');
        $this->assertEqualsWithDelta($esperado['total'], (float) $importes['total'], self::DELTA, 'total');

        $obtenidas = [];

        foreach ($importes['alicuotas'] as $fila) {
            $obtenidas[(string) $fila['clave']] = $fila;
        }

        $this->assertEqualsCanonicalizing(
            array_map('strval', array_keys($esperado['alicuotas'])),
            array_keys($obtenidas),
            'Las claves de alícuota con importe tienen que ser exactamente las esperadas.'
        );

        foreach ($esperado['alicuotas'] as $clave => $par) {
            $this->assertEqualsWithDelta($par[0], (float) $obtenidas[(string) $clave]['base_imponible'], self::DELTA, 'base de la alícuota '.$clave);
            $this->assertEqualsWithDelta($par[1], (float) $obtenidas[(string) $clave]['iva'], self::DELTA, 'IVA de la alícuota '.$clave);
        }
    }

    // ---------------------------------------------------------------------
    // Sesión y otros usuarios
    // ---------------------------------------------------------------------

    /**
     * Crea un empleado del dueño del fixture.
     *
     * @return \App\Models\User
     */
    protected function crear_empleado()
    {
        return User::create([
            'name'         => 'Empleado de la vista fiscal',
            'email'        => 'empleado-vista-fiscal-'.uniqid().'@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $this->dueno->id,
            'admin_access' => 1,
        ]);
    }

    /**
     * Quita la sesión del test (para probar el 401).
     *
     * @return void
     */
    protected function sin_sesion()
    {
        $this->app['auth']->forgetGuards();
    }

    // ---------------------------------------------------------------------
    // Conteo de filas (el preview no tiene que escribir nada)
    // ---------------------------------------------------------------------

    /**
     * Tablas que una venta guardada o una emisión escribirían, y que la previsualización no puede tocar.
     *
     * @return array
     */
    protected function tablas_que_no_se_tocan()
    {
        return [
            'sales',
            'afip_tickets',
            'article_sale',
            'sale_service',
            'combo_sale',
            'promocion_vinoteca_sale',
            'discount_sale',
            'sale_surchage',
            'current_acount_payment_method_sale',
            'stock_movements',
            'current_acounts',
            'movimiento_cajas',
        ];
    }

    /**
     * Cuenta las filas de cada tabla de `tablas_que_no_se_tocan()` (las que existan en la base).
     *
     * @return array  nombre de tabla => cantidad de filas.
     */
    protected function conteo_de_filas()
    {
        $conteo = [];

        foreach ($this->tablas_que_no_se_tocan() as $tabla) {

            if (\Illuminate\Support\Facades\Schema::hasTable($tabla)) {
                $conteo[$tabla] = DB::table($tabla)->count();
            }
        }

        return $conteo;
    }
}
