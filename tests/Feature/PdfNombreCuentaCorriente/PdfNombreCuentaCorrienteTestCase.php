<?php

namespace Tests\Feature\PdfNombreCuentaCorriente;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\DocumentosParaPdf;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;
use Tests\Feature\Pdf\Concerns\ComprobantesConDisenoDePagina;

/**
 * Base común de la suite «nombre del PDF de cuenta corriente» (misión soporte-t205-m70, ticket #205 de
 * Doblep Herrajes).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUE SE PRUEBA Y POR QUE
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Con la opción por negocio `users.current_acount_sale_pdf_name_with_client_and_num` prendida (apagada por
 *  defecto), `GET sale/pdf/{id}` de una venta a cuenta corriente (comprobante interno, sin factura) sugiere
 *  el archivo «Nombre del cliente - Venta N.pdf» en la cabecera `Content-Disposition`. Manda la opción del
 *  DUEÑO DE LA VENTA (`sales.user_id`), no la de la sesión.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  DOS COSAS DEL ENTORNO
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  1. El camino «de siempre» del controlador termina en `exit` (mata PHPUnit): por eso sólo se pide el PDF
 *     por el controlador en los casos que esperan el nombre NUEVO, que emite por
 *     `SalePdfFileNameHelper::$emission_capture` (un seam que sólo usan los tests: recibe las cabeceras y el
 *     cuerpo y vuelve, sin `header()`, sin `echo` y sin `exit`). Los casos «sin cambio» se prueban sobre
 *     `SalePdfFileNameHelper::suggested_file_name()` con datos reales de la base.
 *  2. `DatabaseTransactions` (de `EmpresaTestCase`), nunca `RefreshDatabase`.
 *
 *  Antes de implementar, los tests de la suite tienen que fallar por la clase inexistente
 *  (`Class ...SalePdfFileNameHelper not found`) o por la columna inexistente (`Unknown column ...`),
 *  nunca por el fixture.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
abstract class PdfNombreCuentaCorrienteTestCase extends EmpresaTestCase
{
    use EscenariosDePlata;
    use DocumentosParaPdf;
    use ComprobantesConDisenoDePagina;

    /** Etiqueta con la que tiene que quedar el cambio en el registro de cambios del perfil. */
    const ETIQUETA = 'Incluir cliente y número de venta en el nombre del PDF de cuenta corriente';

    /** Columna de la opción por negocio (contrato del plan §2.1). */
    const COLUMNA = 'current_acount_sale_pdf_name_with_client_and_num';

    /** Monto de la venta de la escena. */
    const MONTO = 1000;

    /**
     * Lo último que emitió el controlador por el seam (`['headers' => [...], 'body' => '...']`) o null.
     *
     * @var array|null
     */
    protected $emitido = null;

    /**
     * Engancha el seam de captura de cabeceras del helper (si la clase no existe, el test falla acá con
     * «Class ... not found», que es el motivo esperado antes de implementar) y fija `$this->dueno`, que
     * necesitan los armadores de perfiles de diseño.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = $this->comercio();

        // Ajuste de fixture: el dueño del seeder trae una `image_url` http(s) y armar el PDF intenta
        // bajarla para el logo; los tests de empresa-api no pueden salir a internet. Sin logo, el PDF
        // se arma igual. Va por query dentro de la transacción del test (se deshace sola).
        DB::table('users')->where('id', $this->dueno->id)->update(['image_url' => null]);

        $this->emitido = null;

        SalePdfFileNameHelper::$emission_capture = function ($headers, $body) {
            $this->emitido = ['headers' => $headers, 'body' => $body];
        };
    }

    /**
     * Suelta el seam (es estático: no puede quedar enganchado a un test que ya terminó) y libera lo que creó
     * el trait EscenariosDePlata antes del rollback de DatabaseTransactions.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if (class_exists(SalePdfFileNameHelper::class)) {
            SalePdfFileNameHelper::$emission_capture = null;
        }

        $this->limpiar_escenarios();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Escena
    // ---------------------------------------------------------------------

    /**
     * El comercio (dueño, `owner_id` null) del fixture.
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
     * Prende o apaga la opción por negocio de un usuario. Va por query a propósito: si la columna no existe,
     * el test falla ACÁ con «Unknown column» (el motivo esperado antes de implementar).
     *
     * @param  bool      $prendida
     * @param  int|null  $user_id   Usuario a tocar (null = el dueño del fixture).
     * @return void
     */
    protected function opcion($prendida, $user_id = null)
    {
        DB::table('users')
            ->where('id', is_null($user_id) ? $this->comercio()->id : $user_id)
            ->update([self::COLUMNA => $prendida ? 1 : 0]);
    }

    /**
     * Lee la opción por negocio por query, sin pasar por el cast del modelo.
     *
     * @param  int  $user_id
     * @return int
     */
    protected function valor_de_la_opcion($user_id)
    {
        return (int) DB::table('users')->where('id', $user_id)->value(self::COLUMNA);
    }

    /**
     * Payload que postea el formulario de configuración: el modelo entero (menos la opción) más los cambios.
     *
     * @param  \App\Models\User  $user
     * @param  array             $cambios
     * @return array
     */
    protected function payload_formulario($user, $cambios = [])
    {
        $payload = User::find($user->id)->toArray();

        unset($payload[self::COLUMNA]);

        return array_merge($payload, $cambios);
    }

    /**
     * El cliente de cuenta corriente del fixture («Cliente Cuenta Corriente»).
     *
     * @return \App\Models\Client
     */
    protected function cliente_cc()
    {
        return $this->resolver_cliente_por_nombre(TestingFerreteriaSeeder::CLIENTE_CC);
    }

    /**
     * El renglón de la venta: el artículo centinela del fixture a precio MONTO.
     *
     * @return array
     */
    protected function renglon()
    {
        $articulo = \App\Models\Article::where('name', TestingFerreteriaSeeder::ARTICULO_CENTINELA)
                                        ->where('user_id', $this->comercio()->id)
                                        ->first();

        if (is_null($articulo)) {
            $this->fail('No existe el artículo "'.TestingFerreteriaSeeder::ARTICULO_CENTINELA.'" en el fixture.');
        }

        return [
            'is_article'   => true,
            'id'           => $articulo->id,
            'price_vender' => self::MONTO,
            'amount'       => 1,
        ];
    }

    /**
     * Una venta a cuenta corriente del cliente, por el endpoint real (`POST api/sale`) y con su débito
     * (armado copiado de Sales/50_Cambiar_cliente_de_venta_cobrada_Test).
     *
     * @param  \App\Models\Client  $cliente
     * @param  array               $overrides  Claves del payload a pisar (p. ej. `omitir_en_cuenta_corriente`).
     * @param  bool                $con_debito Si true, afirma que la venta dejó su débito en la cuenta corriente;
     *                                         si false, afirma que NO lo dejó (venta sin cuenta corriente).
     * @return \App\Models\Sale
     */
    protected function venta_a_cuenta_corriente($cliente, $overrides = [], $con_debito = true)
    {
        // El fixture no precarga la cuenta corriente de los clientes: sin ella el POST de la venta revienta
        // al crear el débito.
        CreditAccountHelper::crear_credit_accounts('client', $cliente->id, $this->comercio()->id);

        $this->avanzar_reloj_de_ventas();

        $response = $this->postJson('api/sale', array_merge([
            'client_id'                  => $cliente->id,
            'address_id'                 => null,
            'save_current_acount'        => 1,
            'omitir_en_cuenta_corriente' => 0,
            'to_check'                   => 0,
            'discounts_in_services'      => 1,
            'surchages_in_services'      => 1,
            'employee_id'                => null,
            'sub_total'                  => self::MONTO,
            'total'                      => self::MONTO,
            'terminada'                  => 1,
            'seller_id'                  => null,
            'cantidad_cuotas'            => null,
            'cuota_descuento'            => 0,
            'cuota_recargo'              => 0,
            'caja_id'                    => null,
            'afip_tipo_comprobante_id'   => null,
            'descuento'                  => 0,
            'moneda_id'                  => 1,
            'discounts'                  => [],
            'surchages'                  => [],
            'items'                      => [$this->renglon()],
        ], $overrides));

        $venta_id = $this->extraer_id_de_respuesta($response, 'api/sale');

        $this->ventas_creadas_por_escenarios[] = $venta_id;

        $venta = Sale::find($venta_id);

        // Guardas del escenario: si la venta no quedó como se pidió, el test mediría otra cosa.
        $debito = CurrentAcount::where('sale_id', $venta->id)->whereNull('haber')->first();

        if ($con_debito) {
            $this->assertNotNull($debito, 'La venta a cuenta corriente de la escena tiene que haber dejado su débito.');
            $this->assertGreaterThan(0, (int) $venta->num, 'La venta de la escena tiene que tener número.');
        } else {
            $this->assertNull($debito, 'La venta de la escena NO tiene que tener débito en la cuenta corriente.');
        }

        return $venta;
    }

    /**
     * Una venta de OTRO comercio con débito en la cuenta corriente, insertada directo en la base (no hay
     * sesión de ese comercio para pasar por el endpoint). El helper decide sólo con hechos de la base:
     * `sales.user_id`, `sales.client_id`, `sales.num` y la fila de `current_acounts` con `debe`.
     *
     * @param  int     $dueno_id  Dueño de la venta.
     * @param  string  $cliente   Nombre del cliente del otro comercio.
     * @return \App\Models\Sale
     */
    protected function venta_directa_a_cuenta_corriente_de($dueno_id, $cliente = 'Cliente del otro comercio')
    {
        $ahora = \Carbon\Carbon::now();

        $client_id = DB::table('clients')->insertGetId([
            'name'       => $cliente,
            'user_id'    => $dueno_id,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        $sale_id = DB::table('sales')->insertGetId([
            'user_id'    => $dueno_id,
            'client_id'  => $client_id,
            'num'        => 770000 + mt_rand(1, 9999),
            'total'      => self::MONTO,
            'moneda_id'  => 1,
            'terminada'  => 1,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        DB::table('current_acounts')->insert([
            'sale_id'    => $sale_id,
            'client_id'  => $client_id,
            'debe'       => self::MONTO,
            'status'     => 'sin_pagar',
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        return Sale::find($sale_id);
    }

    /**
     * Otro dueño (owner_id null) con la opción en su valor por defecto.
     *
     * @return \App\Models\User
     */
    protected function crear_otro_dueno()
    {
        return User::create([
            'name'     => 'zz Otro dueño del nombre de PDF',
            'email'    => 'zz-otro-dueno-nombre-pdf-'.uniqid().'@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);
    }

    /**
     * Un empleado administrador del comercio del fixture (sin dejarlo logueado).
     *
     * @return \App\Models\User
     */
    protected function crear_empleado()
    {
        return User::create([
            'name'         => 'zz Empleado del nombre de PDF',
            'email'        => 'zz-empleado-nombre-pdf-'.uniqid().'@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $this->comercio()->id,
            'admin_access' => 1,
        ]);
    }

    /**
     * Quita la sesión (el PDF lo abre el cliente final con el link del WhatsApp).
     *
     * @return void
     */
    protected function sin_sesion()
    {
        $this->app['auth']->forgetGuards();
    }

    // ---------------------------------------------------------------------
    // El nombre esperado y la emisión por el controlador real
    // ---------------------------------------------------------------------

    /**
     * Las cuatro cabeceras exactas que tiene que emitir el controlador con el nombre nuevo.
     *
     * @param  string  $ascii  Respaldo ASCII del `filename=`.
     * @param  string  $utf8   Nombre UTF-8 del archivo (se percent-encodea para `filename*=`).
     * @return array
     */
    protected function cabeceras_esperadas($ascii, $utf8)
    {
        return [
            'Content-Type: application/pdf',
            'Content-Disposition: inline; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($utf8),
            'Cache-Control: private, max-age=0, must-revalidate',
            'Pragma: public',
        ];
    }

    /**
     * Pide `GET <url>` al controlador real y devuelve lo que emitió por el seam. Sólo se llama en casos que
     * esperan el nombre NUEVO (el camino de siempre hace `exit`). Falla si no se emitió nada.
     *
     * @param  string  $url
     * @return array   `['headers' => [...], 'body' => '...']`
     */
    protected function emitir($url)
    {
        $this->emitido = null;

        $this->get($url)->assertStatus(200);

        $this->assertNotNull($this->emitido, 'El controlador no emitió el PDF por el seam de captura (sigue con el nombre de siempre).');

        return $this->emitido;
    }

    /**
     * Afirma que lo emitido lleva el nombre nuevo «Cliente Cuenta Corriente - Venta N.pdf».
     *
     * @param  array             $emitido
     * @param  \App\Models\Sale  $venta
     * @return void
     */
    protected function assert_nombre_del_cliente_cc($emitido, $venta)
    {
        $nombre = TestingFerreteriaSeeder::CLIENTE_CC.' - Venta '.$venta->num.'.pdf';

        $this->assertSame($this->cabeceras_esperadas($nombre, $nombre), $emitido['headers']);
    }

    // ---------------------------------------------------------------------
    // Lecturas crudas de la base (CA11)
    // ---------------------------------------------------------------------

    /**
     * La fila cruda de `sales` (todas las columnas, tal cual está en la base).
     *
     * @param  int  $sale_id
     * @return array
     */
    protected function foto_de_la_venta($sale_id)
    {
        return (array) DB::table('sales')->where('id', $sale_id)->first();
    }

    /**
     * Las filas de cuenta corriente de la venta, tal cual están en la base.
     *
     * @param  int  $sale_id
     * @return array
     */
    protected function foto_de_lo_que_cuelga($sale_id)
    {
        return DB::table('current_acounts')->where('sale_id', $sale_id)->orderBy('id')->get()->map(function ($fila) {
            return (array) $fila;
        })->all();
    }

    /**
     * Normaliza el único campo de un PDF que cambia entre dos renders (la fecha de creación).
     *
     * @param  string  $pdf
     * @return string
     */
    protected function sin_fecha_de_creacion($pdf)
    {
        return preg_replace('/\/CreationDate \(D:\d{14}\)/', '/CreationDate (D:00000000000000)', $pdf);
    }
}
