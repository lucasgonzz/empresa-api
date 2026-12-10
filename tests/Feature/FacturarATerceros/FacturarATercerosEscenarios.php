<?php

namespace Tests\Feature\FacturarATerceros;

use App\Http\Controllers\Helpers\Afip\AfipNotaCreditoHelper;
use App\Http\Controllers\Helpers\Afip\AfipWsfeHelper;
use App\Http\Controllers\Helpers\Afip\TransporteDeFacturaHelper;
use App\Models\AfipInformation;
use App\Models\AfipTicket;
use App\Models\AfipTipoComprobante;
use App\Models\Article;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\Iva;
use App\Models\IvaCondition;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use ReflectionClass;

/**
 * Misión facturar-a-terceros — escenarios y doblos compartidos por los tests de aceptación de empresa-api.
 *
 * ─── Qué resuelve ─────────────────────────────────────────────────────────────────────────────
 *
 * Todos los archivos de esta carpeta arman el mismo mundo:
 *
 *  - un usuario dueño (`TestingFerreteriaSeeder`) con un punto de venta Responsable inscripto en producción;
 *  - **Juan Perez**: cliente del comercio, `dni 30111222`, sin CUIT, «Consumidor final»;
 *  - **Empresa X SA**: CUIT `30712345671` (dígito verificador válido), «Responsable inscripto»,
 *    domicilio «Av. Siempre Viva 742, Rosario»; **Empresa Y SRL**: CUIT `30700000008`; CUIT inválido
 *    `30712345672`;
 *  - ventas de Juan por `POST api/sale` con 1 artículo (21 %) de $12.100 (cada venta posterior suma $10 por
 *    el candado antiduplicados, igual que en `Facturacion/19_...`);
 *  - un transporte falso (`TransporteDeFacturaATerceros`) que corre el `AfipWsfeHelper` REAL contra un doble
 *    de WSFE que guarda el `$invoice` enviado y responde `A` con CAE;
 *  - para las notas de crédito, un emisor falso (`EmisorDeNcAlTercero`) que redefine el punto de inyección
 *    `wsfe_para_nota_de_credito()` (CONTRATO del plan §2.5) y captura el `$invoice` de la NC.
 *
 * ─── Reglas de seguridad ──────────────────────────────────────────────────────────────────────
 *
 *  - Estos tests NUNCA salen a ARCA: la emisión, la conciliación y la consulta pasan por el transporte falso y
 *    la NC por `wsfe_para_nota_de_credito()`. Si ese método todavía no existe en `AfipNotaCreditoHelper`,
 *    `fat_enlazar_nota_de_credito()` hace fallar el test ANTES de emitir (sin él, `interno()` abriría WSAA/WSFE
 *    reales).
 *  - Las clases de PDF de `app/Http/Controllers/Pdf/` hacen `require` pelado de `fpdf.php` (salvo
 *    `SaleTicketPdf` y `SaleAfipTicketPdf`): dos de ellas no pueden convivir en un proceso. Por eso los
 *    espías de PDF son clases anónimas declaradas ADENTRO de los métodos de prueba y el test de la NC
 *    (`AfipTicketPdf`) corre en un proceso aparte.
 *
 * ─── Contrato que fijan estos tests (lo implementa otro Programador) ──────────────────────────
 *
 *  Tabla `billing_third_parties`; modelo `App\Models\BillingThirdParty`; rutas
 *  `GET|POST api/client/{client_id}/billing-third-parties` y `PUT|DELETE api/billing-third-parties/{id}`;
 *  campo `billing_third_party_id` (opcional) en `POST api/afip-ticket`; columnas `billing_third_party_id`,
 *  `receptor_doc_type`, `receptor_name` y `receptor_address` en `afip_tickets`;
 *  `App\Http\Controllers\Helpers\Afip\InvoiceRecipientHelper`; método protegido
 *  `AfipNotaCreditoHelper::wsfe_para_nota_de_credito($cuit_negocio)`.
 *
 * IMPORTANTE (PHP 7.4): el código tiene que correr en PHP 7.4.
 */
trait FacturarATercerosEscenarios
{
    /**
     * Transporte simulado registrado en el contenedor (cuenta emisiones y consultas y guarda los `$invoice`).
     *
     * @var \Tests\Feature\FacturarATerceros\TransporteDeFacturaATerceros
     */
    protected $fat_transporte;

    /**
     * Ids de los artículos creados por el test, para borrarlos en el tearDown.
     *
     * @var array<int,int>
     */
    protected $fat_articulos_creados = [];

    /**
     * Cantidad de ventas creadas en este test: cada una suma $10 al precio para esquivar el candado
     * antiduplicados (la primera queda en $12.100 exactos, que es lo que fijan los criterios).
     *
     * @var int
     */
    protected $fat_ventas_creadas = 0;

    /**
     * Total de la última venta creada (la consulta con CAE tiene que coincidir con lo enviado).
     *
     * @var float
     */
    protected $fat_ultimo_precio = 0;

    // =========================================================================================
    // Preparación y limpieza
    // =========================================================================================

    /**
     * Registra el transporte simulado en el contenedor. Se llama desde el `setUp()` de cada clase de prueba,
     * después de `parent::setUp()`.
     *
     * @return void
     */
    protected function fat_preparar()
    {
        $this->fat_transporte = new TransporteDeFacturaATerceros();
        $this->app->instance(TransporteDeFacturaHelper::class, $this->fat_transporte);

        $this->fat_articulos_creados = [];
        $this->fat_ventas_creadas = 0;
        $this->fat_ultimo_precio = 0;

        EmisorDeNcAlTercero::$invoices = [];
    }

    /**
     * Borra los artículos que creó el test antes del rollback de `DatabaseTransactions`. Se llama desde el
     * `tearDown()`, antes de `parent::tearDown()`.
     *
     * @return void
     */
    protected function fat_limpiar()
    {
        if (count($this->fat_articulos_creados) >= 1) {
            Article::whereIn('id', $this->fat_articulos_creados)->forceDelete();
        }
    }

    // =========================================================================================
    // Datos fijos del escenario
    // =========================================================================================

    /**
     * CUIT de Empresa X SA (dígito verificador válido).
     *
     * @return string
     */
    protected function fat_cuit_empresa_x()
    {
        return '30712345671';
    }

    /**
     * CUIT de Empresa Y SRL (dígito verificador válido).
     *
     * @return string
     */
    protected function fat_cuit_empresa_y()
    {
        return '30700000008';
    }

    /**
     * CUIT con el dígito verificador mal (el válido sería 1).
     *
     * @return string
     */
    protected function fat_cuit_invalido()
    {
        return '30712345672';
    }

    /**
     * Id del usuario dueño del fixture de testing.
     *
     * @return int
     */
    protected function fat_user_id()
    {
        return (int) User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail()->id;
    }

    /**
     * Condición frente al IVA del catálogo, por nombre. Si falta es un problema del fixture, no algo para
     * saltear.
     *
     * @param  string $nombre
     * @return \App\Models\IvaCondition
     */
    protected function fat_condicion($nombre)
    {
        $condicion = IvaCondition::where('name', $nombre)->first();

        if (is_null($condicion)) {
            $this->fail('No existe la condición de IVA "'.$nombre.'" en la base de testing: es un problema del fixture.');
        }

        return $condicion;
    }

    /**
     * Id de un dueño de comercio DISTINTO del de la prueba (existe de verdad: `clients.user_id` tiene clave foránea).
     * Sirve para probar el aislamiento entre comercios. Se crea una sola vez por test.
     *
     * @return int
     */
    protected function fat_otro_comercio_id()
    {
        if (!isset($this->fat_otro_comercio)) {
            $this->fat_otro_comercio = (int) \App\Models\User::create([
                'name'         => 'Otro comercio FAT',
                'company_name' => 'Otro comercio FAT',
                'email'        => 'otro-comercio-fat-'.uniqid().'@test.local',
                'password'     => \Illuminate\Support\Facades\Hash::make('secret'),
            ])->id;
        }

        return $this->fat_otro_comercio;
    }

    /**
     * Cliente del comercio con los atributos indicados (más una cuenta de crédito en pesos, que necesita
     * cualquier venta a cuenta corriente y cualquier devolución con movimiento).
     *
     * @param  array $atributos Pisan los de por defecto.
     * @return \App\Models\Client
     */
    protected function fat_crear_cliente(array $atributos = [])
    {
        $cliente = Client::create($atributos + [
            'name'    => 'Cliente de prueba de terceros',
            'user_id' => $this->fat_user_id(),
        ]);

        CreditAccount::firstOrCreate(
            ['model_name' => 'client', 'model_id' => $cliente->id, 'moneda_id' => 1],
            ['user_id' => $cliente->user_id, 'saldo' => 0]
        );

        return $cliente;
    }

    /**
     * Juan Perez: cliente con DNI 30111222, sin CUIT, Consumidor final, con domicilio propio (para poder
     * asegurar que NO aparece en lo que se factura al tercero).
     *
     * @param  array $atributos Pisan los de Juan (por ejemplo para darle CUIT y condición RI).
     * @return \App\Models\Client
     */
    protected function fat_crear_juan(array $atributos = [])
    {
        return $this->fat_crear_cliente($atributos + [
            'name'             => 'Juan Perez',
            'dni'              => '30111222',
            'address'          => 'Calle Falsa 123, Rosario',
            'iva_condition_id' => $this->fat_condicion('Consumidor final')->id,
        ]);
    }

    /**
     * Cuerpo del alta de un tercero: Empresa X SA, Responsable inscripto.
     *
     * @param  array $pisar
     * @return array
     */
    protected function fat_datos_empresa_x(array $pisar = [])
    {
        return $pisar + [
            'doc_type'         => 80,
            'doc_number'       => $this->fat_cuit_empresa_x(),
            'name'             => 'Empresa X SA',
            'iva_condition_id' => $this->fat_condicion('Responsable inscripto')->id,
            'address'          => 'Av. Siempre Viva 742, Rosario',
            'email'            => 'facturacion@empresax.test',
        ];
    }

    /**
     * Cuerpo del alta de un tercero: Empresa Y SRL, Responsable inscripto.
     *
     * @param  array $pisar
     * @return array
     */
    protected function fat_datos_empresa_y(array $pisar = [])
    {
        return $pisar + [
            'doc_type'         => 80,
            'doc_number'       => $this->fat_cuit_empresa_y(),
            'name'             => 'Empresa Y SRL',
            'iva_condition_id' => $this->fat_condicion('Responsable inscripto')->id,
            'address'          => 'Calle Larga 1, Córdoba',
            'email'            => null,
        ];
    }

    /**
     * Da de alta un tercero del cliente por el endpoint real y devuelve su id. Exige 201: si la ruta o la
     * tabla no existen el test falla acá, con el cuerpo de la respuesta a la vista.
     *
     * @param  int   $client_id
     * @param  array $datos
     * @return int
     */
    protected function fat_crear_tercero($client_id, array $datos)
    {
        $respuesta = $this->postJson('api/client/'.$client_id.'/billing-third-parties', $datos);

        if ($respuesta->getStatusCode() !== 201) {
            $this->fail('POST api/client/'.$client_id.'/billing-third-parties devolvió '.$respuesta->getStatusCode().'. Cuerpo: '.$respuesta->getContent());
        }

        return (int) $respuesta->json('model.id');
    }

    /**
     * Fila cruda de `billing_third_parties` (sin pasar por el modelo), incluidas las borradas.
     *
     * @param  int $id
     * @return object|null
     */
    protected function fat_fila_de_tercero($id)
    {
        return \Illuminate\Support\Facades\DB::table('billing_third_parties')->where('id', $id)->first();
    }

    // =========================================================================================
    // Ventas y facturas
    // =========================================================================================

    /**
     * Crea una venta de una sola línea por el endpoint real (artículo con 21 % de IVA, precio con IVA
     * incluido). La primera sale en $12.100 exactos; las siguientes suman $10 cada una.
     *
     * @param  int|null $client_id Cliente de la venta (null = consumidor final).
     * @param  bool     $a_cuenta_corriente true = la venta va a la cuenta corriente del cliente.
     * @return \App\Models\Sale
     */
    protected function fat_crear_venta($client_id = null, $a_cuenta_corriente = false)
    {
        $precio = 12100.00 + 10 * $this->fat_ventas_creadas;
        $this->fat_ventas_creadas++;
        $this->fat_ultimo_precio = $precio;

        $iva_21 = Iva::where('percentage', '21')->first();

        $articulo = Article::create([
            'name'       => 'zz Test terceros '.uniqid(),
            'user_id'    => $this->fat_user_id(),
            'costo_real' => 100,
            'iva_id'     => is_null($iva_21) ? null : $iva_21->id,
        ]);

        $this->fat_articulos_creados[] = $articulo->id;

        $respuesta = $this->postJson('api/sale', [
            'client_id'                        => $client_id,
            'address_id'                       => null,
            'save_current_acount'              => $a_cuenta_corriente ? 1 : 0,
            'omitir_en_cuenta_corriente'       => $a_cuenta_corriente ? 0 : 1,
            'to_check'                         => 0,
            'current_acount_payment_method_id' => null,
            'discounts_in_services'            => 1,
            'surchages_in_services'            => 1,
            'employee_id'                      => null,
            'sub_total'                        => $precio,
            'total'                            => $precio,
            'terminada'                        => 1,
            'seller_id'                        => null,
            'cantidad_cuotas'                  => null,
            'cuota_descuento'                  => 0,
            'cuota_recargo'                    => 0,
            'caja_id'                          => null,
            'afip_tipo_comprobante_id'         => null,
            'descuento'                        => null,
            'discounts'                        => [],
            'surchages'                        => [],
            'items'                            => [[
                'is_article'   => true,
                'id'           => $articulo->id,
                'price_vender' => $precio,
                'amount'       => 1,
                'costo_real'   => 100,
            ]],
        ]);

        if ($respuesta->getStatusCode() !== 201) {
            $this->fail('POST api/sale devolvió '.$respuesta->getStatusCode().'. Cuerpo completo: '.$respuesta->getContent());
        }

        return Sale::find($respuesta->json('model.id'));
    }

    /**
     * El punto de venta del fixture como Responsable inscripto en producción (el CUIT del emisor es ficticio:
     * nunca se llama a ARCA).
     *
     * @return \App\Models\AfipInformation
     */
    protected function fat_punto_venta()
    {
        $afip_information = AfipInformation::with('iva_condition')
                                ->where('user_id', $this->fat_user_id())
                                ->where('punto_venta', TestingFerreteriaSeeder::PUNTO_VENTA)
                                ->first();

        if (is_null($afip_information) || is_null($afip_information->iva_condition)) {

            $afip_information = AfipInformation::create([
                'user_id'          => $this->fat_user_id(),
                'punto_venta'      => TestingFerreteriaSeeder::PUNTO_VENTA,
                'iva_condition_id' => $this->fat_condicion('Responsable inscripto')->id,
                'razon_social'     => 'zz Test facturar a terceros',
                'cuit'             => '20111111112',
            ]);
        }

        $afip_information->afip_ticket_production = 1;
        $afip_information->save();

        return $afip_information;
    }

    /**
     * Tipo de comprobante de ARCA por código (lo crea si el catálogo de testing no lo trae).
     *
     * @param  int $codigo 1 (A), 6 (B), 19 (E), 201 (FCE A)...
     * @return \App\Models\AfipTipoComprobante
     */
    protected function fat_tipo($codigo)
    {
        $nombres = [1 => 'Factura A', 6 => 'Factura B', 11 => 'Factura C', 19 => 'Factura E', 51 => 'Factura M', 201 => 'Factura de Crédito Electrónica A'];

        return AfipTipoComprobante::firstOrCreate(
            ['codigo' => $codigo],
            ['name' => isset($nombres[$codigo]) ? $nombres[$codigo] : 'Comprobante '.$codigo]
        );
    }

    /**
     * Cuerpo que manda la interfaz para facturar la venta con el punto de venta del fixture.
     *
     * @param  \App\Models\Sale $venta
     * @param  int              $codigo Código de ARCA del comprobante.
     * @param  mixed            $tercero_id Si es `false`, el cuerpo NO lleva la clave `billing_third_party_id`.
     *                          Cualquier otro valor (incluso null, '' o 0) se manda tal cual.
     * @return array
     */
    protected function fat_cuerpo_de_factura($venta, $codigo, $tercero_id = false)
    {
        $cuerpo = [
            'sale_id'                    => $venta->id,
            'ventas_afip_information_id' => $this->fat_punto_venta()->id,
            'afip_tipo_comprobante_id'   => $this->fat_tipo($codigo)->id,
            'afip_fecha_emision'         => date('Y-m-d'),
        ];

        if ($tercero_id !== false) {
            $cuerpo['billing_third_party_id'] = $tercero_id;
        }

        return $cuerpo;
    }

    /**
     * Factura la venta por el endpoint real. Devuelve la respuesta sin exigir nada (cada test asierta lo suyo).
     *
     * @param  \App\Models\Sale $venta
     * @param  int              $codigo
     * @param  mixed            $tercero_id `false` = sin la clave (ver `fat_cuerpo_de_factura()`).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function fat_facturar($venta, $codigo, $tercero_id = false)
    {
        return $this->postJson('api/afip-ticket', $this->fat_cuerpo_de_factura($venta, $codigo, $tercero_id));
    }

    /**
     * Factura la venta exigiendo 201 y `estado = emitida`; devuelve el ticket recargado de la base.
     *
     * @param  \App\Models\Sale $venta
     * @param  int              $codigo
     * @param  mixed            $tercero_id
     * @return \App\Models\AfipTicket
     */
    protected function fat_facturar_ok($venta, $codigo, $tercero_id = false)
    {
        $respuesta = $this->fat_facturar($venta, $codigo, $tercero_id);

        if ($respuesta->getStatusCode() !== 201) {
            $this->fail('POST api/afip-ticket devolvió '.$respuesta->getStatusCode().'. Cuerpo: '.$respuesta->getContent());
        }

        $this->assertSame('emitida', $respuesta->json('estado'), 'Precondición: la factura tiene que salir autorizada.');

        return AfipTicket::where('sale_id', $venta->id)->whereNull('nota_credito_id')->orderBy('id', 'DESC')->firstOrFail();
    }

    /**
     * Escenario base de casi todos los tests: Juan, Empresa X dada de alta, una venta de Juan facturada con
     * Factura A a Empresa X (exige 201 en cada paso).
     *
     * @return array `juan`, `venta`, `tercero_id`, `ticket`.
     */
    protected function fat_factura_a_empresa_x()
    {
        $juan = $this->fat_crear_juan();
        $tercero_id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $venta = $this->fat_crear_venta($juan->id);
        $ticket = $this->fat_facturar_ok($venta, 1, $tercero_id);

        return ['juan' => $juan, 'venta' => $venta, 'tercero_id' => $tercero_id, 'ticket' => $ticket];
    }

    /**
     * El `FECAEDetRequest` de la última emisión que llegó al doble de WSFE.
     *
     * @return array
     */
    protected function fat_detalle_enviado()
    {
        $this->assertNotEmpty($this->fat_transporte->invoices, 'Precondición: el doble de WSFE tiene que haber recibido una emisión.');

        $invoice = end($this->fat_transporte->invoices);

        return $invoice['FeCAEReq']['FeDetReq']['FECAEDetRequest'];
    }

    /**
     * Concatena todo el texto que dibujó un espía de PDF (para buscar nombres y documentos).
     *
     * @param  array $textos
     * @return string
     */
    protected function fat_texto_dibujado(array $textos)
    {
        return implode(' | ', array_map('strval', $textos));
    }

    // =========================================================================================
    // Notas de crédito
    // =========================================================================================

    /**
     * Enlaza el emisor falso de notas de crédito en el contenedor (`makeWith`, como lo piden
     * `DevolucionesController` y `FacturarNotaCreditoExistenteHelper`). Falla ANTES de emitir si el punto de
     * inyección `wsfe_para_nota_de_credito()` todavía no existe: sin él la NC saldría a ARCA real.
     *
     * @return void
     */
    protected function fat_enlazar_nota_de_credito()
    {
        if (!method_exists(AfipNotaCreditoHelper::class, 'wsfe_para_nota_de_credito')) {
            $this->fail(
                'AfipNotaCreditoHelper no tiene el método protected wsfe_para_nota_de_credito($cuit_negocio) (plan §2.5): '.
                'sin ese punto de inyección la NC no se puede probar sin salir a ARCA, así que el test se corta antes de emitir.'
            );
        }

        EmisorDeNcAlTercero::$invoices = [];

        $this->app->bind(AfipNotaCreditoHelper::class, function ($app, $parametros) {
            return new EmisorDeNcAlTercero($parametros['afip_ticket'], $parametros['nota_credito']);
        });
    }

    /**
     * Guarda una devolución por el total de la venta (1 artículo) por `POST api/devoluciones`, con
     * movimiento en la cuenta corriente del cliente. Si `$factura` viene, la devolución se factura en el mismo
     * pedido (`facturar_nota_credito` = id de la factura).
     *
     * @param  \App\Models\Sale            $venta
     * @param  \App\Models\AfipTicket|null $factura
     * @return \Illuminate\Testing\TestResponse
     */
    protected function fat_devolver_la_venta($venta, $factura = null)
    {
        $venta = Sale::with('articles')->find($venta->id);
        $articulo = $venta->articles->first();

        $this->assertNotNull($articulo, 'Precondición: la venta tiene su artículo.');

        return $this->postJson('api/devoluciones', [
            'sale_id'                   => $venta->id,
            'client_id'                 => $venta->client_id,
            'address_id'                => null,
            'generar_current_acount'    => true,
            'total_devolucion'          => (float) $venta->total,
            'observaciones'             => 'Devolución de la suite de facturar a terceros',
            'items'                     => [[
                'is_article'         => true,
                'id'                 => $articulo->id,
                'name'               => $articulo->name,
                'price_vender'       => (float) $venta->total,
                'amount'             => 1,
                'returned_amount'    => 1,
                'unidades_devueltas' => 1,
                'discount'           => null,
                'costo_real'         => $articulo->costo_real,
                'stock'              => null,
            ]],
            'descriptions'              => [],
            'discounts'                 => [],
            'surchages'                 => [],
            'regresar_stock'            => false,
            'update_unidades_devueltas' => false,
            'facturar_nota_credito'     => is_null($factura) ? null : $factura->id,
        ]);
    }

    /**
     * El movimiento de cuenta corriente de la nota de crédito de la venta (la última creada).
     *
     * @param  \App\Models\Sale $venta
     * @return \App\Models\CurrentAcount
     */
    protected function fat_nota_de_credito_de($venta)
    {
        return \App\Models\CurrentAcount::where('sale_id', $venta->id)
                    ->where('status', 'nota_credito')
                    ->orderBy('id', 'DESC')
                    ->firstOrFail();
    }

    /**
     * El `FECAEDetRequest` de la última nota de crédito que llegó al doble de WSFE de la NC.
     *
     * @return array
     */
    protected function fat_detalle_de_la_nota_de_credito()
    {
        $this->assertNotEmpty(EmisorDeNcAlTercero::$invoices, 'Precondición: el doble de WSFE de la NC tiene que haber recibido una emisión.');

        $invoice = end(EmisorDeNcAlTercero::$invoices);

        return $invoice['FeCAEReq']['FeDetReq']['FECAEDetRequest'];
    }
}

/**
 * Registra el texto que un espía de PDF recibe en los métodos de dibujo. Se mezcla (`use`) en las clases
 * anónimas que los tests declaran adentro de sus métodos, para NO cargar `fpdf.php` al leer este archivo.
 * Las firmas copian las de `CommonLaravel/fpdf/fpdf.php`.
 */
trait RegistraTextoDePdf
{
    /** @var array<int,string> Cada texto que el PDF mandó a dibujar, en orden. */
    public $textos = [];

    public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '')
    {
        $this->textos[] = (string) $txt;
    }

    public function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false)
    {
        $this->textos[] = (string) $txt;
    }

    public function Write($h, $txt, $link = '')
    {
        $this->textos[] = (string) $txt;
    }

    public function SetFont($family, $style = '', $size = 0)
    {
    }

    public function SetX($x)
    {
        $this->x = $x;
    }

    public function SetY($y, $resetX = true)
    {
        $this->y = $y;
    }

    public function Ln($h = null)
    {
    }

    public function SetLineWidth($width)
    {
    }

    public function SetDrawColor($r, $g = null, $b = null)
    {
    }

    public function Line($x1, $y1, $x2, $y2)
    {
    }
}

/**
 * Espía mínimo de FPDF para `AfipPdfHelper::print_receptor_block()` / `receptor_fiscal()`: guarda el texto de
 * cada celda del bloque del receptor. No extiende FPDF (no carga `fpdf.php`). Mismo patrón que
 * `Tests\Unit\Pdf\EspiaDeReceptorFiscal`, con nombre propio porque phpunit carga la carpeta entera.
 */
class EspiaDeBloqueReceptorATerceros
{
    /** @var float */
    public $x = 0;

    /** @var float */
    public $y = 0;

    /** @var array<int,string> */
    public $renglones = [];

    public function Cell($w = 0, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false)
    {
        $this->renglones[] = (string) $txt;
    }

    public function SetFont($family, $style = '', $size = 0)
    {
    }

    public function GetStringWidth($s)
    {
        return 20;
    }

    public function Ln($h = null)
    {
    }

    public function Line($x1, $y1, $x2, $y2)
    {
    }

    public function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false)
    {
        $this->renglones[] = (string) $txt;
    }

    public function Write($h, $txt, $link = '')
    {
        $this->renglones[] = (string) $txt;
    }

    public function SetLeftMargin($margin)
    {
    }

    public function SetRightMargin($margin)
    {
    }

    public function GetPageWidth()
    {
        return 210;
    }
}

/**
 * Subclase de prueba del borde de red de `MakeAfipTicket`: corre el `AfipWsfeHelper` REAL contra un doble de
 * SOAP, cuenta emisiones y consultas, guarda cada `$invoice` que llega a `FECAESolicitar` y no abre ninguna
 * conexión (no pasa por WSAA). Nombre propio: phpunit carga la carpeta entera y las clases equivalentes de
 * `tests/Feature/Facturacion` comparten el estilo.
 *
 * `emitir()` consume el siguiente guion de `$guiones_de_emision`; las consultas usan `$guion_de_consulta`.
 */
class TransporteDeFacturaATerceros extends TransporteDeFacturaHelper
{
    /** @var int Emisiones (`FECAESolicitar`) pedidas. */
    public $emisiones = 0;

    /** @var int Consultas (`FECompConsultar`) pedidas por conciliación o por el botón Consultar. */
    public $consultas = 0;

    /** @var array Guiones de las próximas emisiones, uno por emisión (sin guion: error de red). */
    public $guiones_de_emision = [];

    /** @var array Guion de las consultas (por defecto: ARCA no tiene el comprobante). */
    public $guion_de_consulta = ['consulta' => '602'];

    /** @var array Cada `$invoice` enviado a `FECAESolicitar`, en orden. */
    public $invoices = [];

    /** @var int Contador de CAE sintéticos (cada emisión autorizada recibe uno distinto). */
    public $contador_de_cae = 0;

    /**
     * Emisión real del helper (`procesar()`) con el doble de SOAP.
     *
     * @param  \App\Models\AfipTicket $ticket
     * @return void
     */
    public function emitir($ticket): void
    {
        $this->emisiones++;

        $guion = count($this->guiones_de_emision) > 0 ? array_shift($this->guiones_de_emision) : ['fecae' => 'autorizada'];

        $this->helper($ticket, $guion)->procesar();
    }

    /**
     * Helper de consulta con el doble de SOAP en vez de pasar por WSAA y el webservice.
     *
     * @param  \App\Models\AfipTicket $ticket
     * @return \App\Http\Controllers\Helpers\Afip\AfipWsfeHelper
     */
    protected function helper_para_consultar($ticket)
    {
        $this->consultas++;

        return $this->helper($ticket, $this->guion_de_consulta);
    }

    /**
     * `AfipWsfeHelper` sin constructor (abriría el webservice) con el doble de SOAP.
     *
     * @param  \App\Models\AfipTicket $ticket
     * @param  array $guion
     * @return \App\Http\Controllers\Helpers\Afip\AfipWsfeHelper
     */
    private function helper($ticket, array $guion)
    {
        $helper = (new ReflectionClass(AfipWsfeHelper::class))->newInstanceWithoutConstructor();
        $helper->afip_ticket = $ticket;
        $helper->testing = !$ticket->afip_information->afip_ticket_production;
        $helper->wsfe = new DobleDeWsfeATerceros($guion, $this);

        return $helper;
    }
}

/**
 * Doble de WSFE de la emisión de facturas: contesta según un guion con la forma de `WS::__call()` y guarda
 * en el transporte cada `$invoice` recibido.
 *
 * Guion (claves opcionales):
 *  - `fecae`: `autorizada` (cabecera `A` + detalle `A` con CAE propio de cada emisión, repitiendo el
 *    `DocTipo`/`DocNro` pedidos) o `error_de_red` (la llamada no llega: el intento queda incierto).
 *  - `consulta`: `602` (no existen datos), `con_cae` (el comprobante 1 con CAE; usa `importe`, `doc_tipo`,
 *    `doc_nro`) o cualquier otra cosa (error de red).
 */
class DobleDeWsfeATerceros
{
    /** @var array */
    private $guion;

    /** @var \Tests\Feature\FacturarATerceros\TransporteDeFacturaATerceros */
    private $transporte;

    /**
     * @param  array $guion
     * @param  \Tests\Feature\FacturarATerceros\TransporteDeFacturaATerceros $transporte
     */
    public function __construct(array $guion, TransporteDeFacturaATerceros $transporte)
    {
        $this->guion = $guion;
        $this->transporte = $transporte;
    }

    /**
     * ARCA contesta que no hay comprobantes: la numeración empieza en 1.
     *
     * @param  array $pto_vta
     * @return array
     */
    public function FECompUltimoAutorizado($pto_vta)
    {
        return $this->respuesta((object) [
            'FECompUltimoAutorizadoResult' => (object) [
                'PtoVta'   => $pto_vta['PtoVta'],
                'CbteTipo' => $pto_vta['CbteTipo'],
                'CbteNro'  => 0,
            ],
        ]);
    }

    /**
     * Guarda el `$invoice` y responde según el guion.
     *
     * @param  array $invoice
     * @return array
     */
    public function FECAESolicitar($invoice)
    {
        $this->transporte->invoices[] = $invoice;

        $modo = isset($this->guion['fecae']) ? $this->guion['fecae'] : 'error_de_red';

        if ($modo !== 'autorizada') {
            return $this->error_de_red();
        }

        $cabecera = $invoice['FeCAEReq']['FeCabReq'];
        $detalle = $invoice['FeCAEReq']['FeDetReq']['FECAEDetRequest'];

        $this->transporte->contador_de_cae++;

        return $this->respuesta((object) ['FECAESolicitarResult' => (object) [
            'FeCabResp' => (object) [
                'PtoVta'    => $cabecera['PtoVta'],
                'CbteTipo'  => $cabecera['CbteTipo'],
                'Resultado' => 'A',
            ],
            'FeDetResp' => (object) ['FECAEDetResponse' => (object) [
                'Concepto'  => $detalle['Concepto'],
                'DocTipo'   => $detalle['DocTipo'],
                'DocNro'    => $detalle['DocNro'] == 'NR' ? 0 : $detalle['DocNro'],
                'CbteDesde' => $detalle['CbteDesde'],
                'CbteHasta' => $detalle['CbteHasta'],
                'CbteFch'   => $detalle['CbteFch'],
                'Resultado' => 'A',
                'CAE'       => '7127904'.str_pad((string) $this->transporte->contador_de_cae, 7, '0', STR_PAD_LEFT),
                'CAEFchVto' => '20311231',
            ]],
        ]], '<emision-solicitud/>', '<emision-respuesta-autorizada/>');
    }

    /**
     * Respuesta de `FECompConsultar` según el guion.
     *
     * @param  array $invoice
     * @return array
     */
    public function FECompConsultar($invoice)
    {
        $modo = isset($this->guion['consulta']) ? $this->guion['consulta'] : null;

        if ($modo === '602') {
            return $this->respuesta((object) [
                'FECompConsultarResult' => (object) [
                    'Errors' => (object) [
                        'Err' => (object) ['Code' => 602, 'Msg' => 'No existen datos en nuestros registros para los parámetros ingresados'],
                    ],
                ],
            ], '<consulta-solicitud/>', '<consulta-respuesta-602/>');
        }

        if ($modo === 'con_cae') {
            return $this->respuesta((object) [
                'FECompConsultarResult' => (object) ['ResultGet' => (object) [
                    'PtoVta'          => $invoice['FeCompConsReq']['PtoVta'],
                    'CbteTipo'        => $invoice['FeCompConsReq']['CbteTipo'],
                    'CbteDesde'       => $invoice['FeCompConsReq']['CbteNro'],
                    'CbteHasta'       => $invoice['FeCompConsReq']['CbteNro'],
                    'ImpTotal'        => $this->guion['importe'],
                    'MonId'           => 'PES',
                    'Resultado'       => 'A',
                    'CodAutorizacion' => '71279049999999',
                    'FchVto'          => '20311231',
                    'DocTipo'         => $this->guion['doc_tipo'],
                    'DocNro'          => $this->guion['doc_nro'],
                ]],
            ], '<consulta-solicitud/>', '<consulta-respuesta-con-cae/>');
        }

        return $this->error_de_red();
    }

    /**
     * @param  object $result
     * @param  string $request
     * @param  string $response
     * @return array
     */
    private function respuesta($result, $request = '<request/>', $response = '<response/>')
    {
        return [
            'hubo_un_error' => false,
            'result'        => $result,
            'request'       => $request,
            'response'      => $response,
        ];
    }

    /**
     * Lo que devuelve `WS::__call()` cuando la llamada no llega (el helper lo reconoce como error de red).
     *
     * @return array
     */
    private function error_de_red()
    {
        return [
            'hubo_un_error' => true,
            'result'        => null,
            'error'         => 'Could not connect to host',
            'request'       => '<request/>',
            'response'      => null,
        ];
    }
}

/**
 * Emisor de notas de crédito que NO sale a la red: corre `AfipNotaCreditoHelper::init()` REAL (total
 * facturado, `interno()`, armado del `$invoice`, `registrar_respuesta_interna()`), y sólo reemplaza el punto
 * de inyección `wsfe_para_nota_de_credito()` (plan §2.5) por un doble de WSFE que guarda el `$invoice` y
 * responde `A` con CAE.
 *
 * Mientras ese método no exista en la clase base, este redefinido no se invoca nunca: por eso
 * `fat_enlazar_nota_de_credito()` corta el test antes de emitir.
 */
class EmisorDeNcAlTercero extends AfipNotaCreditoHelper
{
    /** @var array Cada `$invoice` de NC enviado a `FECAESolicitar`, en orden. */
    public static $invoices = [];

    /**
     * Doble de WSFE de la NC (reemplaza WSAA + `new WSFE` + `setXmlTa`).
     *
     * @param  string $cuit_negocio CUIT del emisor.
     * @return \Tests\Feature\FacturarATerceros\DobleDeWsfeDeNotaDeCreditoATerceros
     */
    protected function wsfe_para_nota_de_credito($cuit_negocio)
    {
        return new DobleDeWsfeDeNotaDeCreditoATerceros($cuit_negocio);
    }
}

/**
 * Doble de WSFE de la nota de crédito: numera desde 1, guarda el `$invoice` en `EmisorDeNcAlTercero` y
 * responde `A` con CAE (cabecera con `Cuit` y `CbteTipo`, detalle con `Concepto`, `DocNro`, `CAE` y vencimiento,
 * que es lo que lee `registrar_respuesta_interna()`).
 */
class DobleDeWsfeDeNotaDeCreditoATerceros
{
    /** @var string CUIT del emisor. */
    private $cuit_negocio;

    /** @var int Contador de CAE sintéticos de las NC. */
    private static $contador_de_cae = 0;

    /**
     * @param  string $cuit_negocio
     */
    public function __construct($cuit_negocio)
    {
        $this->cuit_negocio = $cuit_negocio;
    }

    /**
     * ARCA contesta que no hay notas de crédito: la numeración empieza en 1.
     *
     * @param  array $pto_vta
     * @return array
     */
    public function FECompUltimoAutorizado($pto_vta)
    {
        return [
            'hubo_un_error' => false,
            'result'        => (object) ['FECompUltimoAutorizadoResult' => (object) [
                'PtoVta'   => $pto_vta['PtoVta'],
                'CbteTipo' => $pto_vta['CbteTipo'],
                'CbteNro'  => 0,
            ]],
            'request'       => '<request/>',
            'response'      => '<response/>',
        ];
    }

    /**
     * Guarda el `$invoice` de la NC y la autoriza.
     *
     * @param  array $invoice
     * @return array
     */
    public function FECAESolicitar($invoice)
    {
        EmisorDeNcAlTercero::$invoices[] = $invoice;

        self::$contador_de_cae++;

        $cabecera = $invoice['FeCAEReq']['FeCabReq'];
        $detalle = $invoice['FeCAEReq']['FeDetReq']['FECAEDetRequest'];

        return [
            'hubo_un_error' => false,
            'result'        => (object) ['FECAESolicitarResult' => (object) [
                'FeCabResp' => (object) [
                    'Cuit'      => $this->cuit_negocio,
                    'PtoVta'    => $cabecera['PtoVta'],
                    'CbteTipo'  => $cabecera['CbteTipo'],
                    'Resultado' => 'A',
                ],
                'FeDetResp' => (object) ['FECAEDetResponse' => (object) [
                    'Concepto'  => $detalle['Concepto'],
                    'DocTipo'   => $detalle['DocTipo'],
                    'DocNro'    => $detalle['DocNro'] == 'NR' ? 0 : $detalle['DocNro'],
                    'CbteDesde' => $detalle['CbteDesde'],
                    'CbteHasta' => $detalle['CbteHasta'],
                    'CbteFch'   => $detalle['CbteFch'],
                    'Resultado' => 'A',
                    'CAE'       => '7127905'.str_pad((string) self::$contador_de_cae, 7, '0', STR_PAD_LEFT),
                    'CAEFchVto' => '20311231',
                ]],
            ]],
            'request'       => '<nc-solicitud/>',
            'response'      => '<nc-respuesta-autorizada/>',
        ];
    }
}
