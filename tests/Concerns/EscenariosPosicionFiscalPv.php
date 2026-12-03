<?php

namespace Tests\Concerns;

use App\Models\AfipInformation;
use App\Models\AfipTicket;
use App\Models\CurrentAcount;
use App\Models\Expense;
use App\Models\ExpenseConcept;
use App\Models\IvaCondition;
use App\Models\Provider;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderAfipTicket;
use App\Models\RetencionSufrida;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Hash;

/**
 * Fixtures compartidos de la misión iva-posicion-fiscal-pv: siembran comprobantes, compras, gastos
 * y retenciones con IVA conocido, por punto de venta y por moneda, para los tests de la Posición
 * Fiscal (`Reportes/15`, `16` y `17`).
 *
 * Reglas del trait:
 *  - Todo se crea con `Model::create()` directo (no hay forma de facturar de verdad sin hablar con
 *    ARCA): mismo patrón que `Reportes/2_Posicion_Fiscal_Test` e `Iva/5_Txt_Regimen_...`.
 *  - Nada se borra a mano: `EmpresaTestCase` usa `DatabaseTransactions` y verifica que la base sea
 *    InnoDB, así que el rollback del test alcanza (mismo criterio que el test 5 de `Iva/`).
 *  - Las fechas son de 2031: ningún otro test de `Reportes/`, `Iva/` ni `Contabilidad/` siembra
 *    ahí, y la base de testing no trae comprobantes.
 *  - El emisor del fixture (`PUNTO_VENTA` 1 del dueño) se saca de en medio con
 *    `sacar_emisor_del_fixture()` cuando el test necesita una lista de puntos de venta exacta.
 */
trait EscenariosPosicionFiscalPv
{
    /** CUIT del emisor de prueba (el del ejemplo del plan: 20-11111111-2). */
    protected $cuit_pv = '20111111112';

    /** Contador para que cada comprobante tenga un número distinto. */
    protected $proximo_numero_pv = 70000;

    /**
     * Dueño del fixture de testing (el usuario autenticado por `EmpresaTestCase::setUp()`).
     *
     * @return \App\Models\User
     */
    protected function dueno_pv()
    {
        return User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
    }

    /**
     * Otro comercio en la misma base (`owner_id` null): sirve para probar que nada ajeno se cuela.
     *
     * @return \App\Models\User
     */
    protected function otro_dueno_pv()
    {
        return User::create([
            'name'     => 'Otro comercio posicion fiscal pv',
            'email'    => 'pf-pv-otro-'.uniqid().'@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => null,
        ]);
    }

    /**
     * Borra la configuración fiscal que trae el fixture del dueño (CUIT del certificado de
     * homologación, punto de venta 1) para que `puntos_de_venta_del_negocio` devuelva SOLO lo que
     * siembra el test. El rollback de la transacción la restaura.
     *
     * @return void
     */
    protected function sacar_emisor_del_fixture()
    {
        AfipInformation::where('user_id', $this->dueno_pv()->id)->delete();
    }

    /**
     * Crea un emisor (`afip_information`) de un dueño.
     *
     * @param  int $user_id
     * @param  string $cuit
     * @param  int $punto_venta
     * @param  string|null $razon_social
     * @return \App\Models\AfipInformation
     */
    protected function emisor_pv($user_id, $cuit, $punto_venta, $razon_social = null)
    {
        $condicion = IvaCondition::where('name', 'Responsable inscripto')->firstOrFail();

        return AfipInformation::create([
            'user_id'                => $user_id,
            'iva_condition_id'       => $condicion->id,
            'razon_social'           => is_null($razon_social) ? 'Emisor de prueba '.$punto_venta : $razon_social,
            'cuit'                   => $cuit,
            'punto_venta'            => $punto_venta,
            'afip_ticket_production' => 0,
        ]);
    }

    /**
     * Una venta terminada de un dueño, en la moneda indicada.
     *
     * @param  int $user_id
     * @param  string $fecha Y-m-d (día de creación de la venta).
     * @param  int $moneda_id 1 pesos, 2 dólares.
     * @param  float|null $valor_dolar Cotización de la venta (sólo en dólares).
     * @param  float $total
     * @return \App\Models\Sale
     */
    protected function venta_pv($user_id, $fecha, $moneda_id = 1, $valor_dolar = null, $total = 1000)
    {
        return Sale::create([
            'user_id'     => $user_id,
            'client_id'   => null,
            'moneda_id'   => $moneda_id,
            'valor_dolar' => $valor_dolar,
            'total'       => $total,
            'terminada'   => 1,
            'created_at'  => $fecha.' 10:00:00',
        ]);
    }

    /**
     * Factura autorizada (`resultado = 'A'`) de una venta, con el IVA y el total declarados.
     *
     * Por defecto el comprobante trae `afip_fecha_emision` = `$fecha` y `created_at` = `$fecha`;
     * `$extra` pisa cualquier columna (por ejemplo `['afip_fecha_emision' => null]` para el
     * histórico sin fecha).
     *
     * @param  \App\Models\Sale $venta
     * @param  int $punto_venta
     * @param  float $importe_iva
     * @param  float $importe_total
     * @param  string $fecha Y-m-d
     * @param  array $extra
     * @return \App\Models\AfipTicket
     */
    protected function factura_pv($venta, $punto_venta, $importe_iva, $importe_total, $fecha, $extra = [])
    {
        $this->proximo_numero_pv++;

        return AfipTicket::create(array_merge([
            'sale_id'            => $venta->id,
            'resultado'          => 'A',
            'importe_iva'        => $importe_iva,
            'importe_total'      => $importe_total,
            'afip_fecha_emision' => $fecha,
            'punto_venta'        => (string) $punto_venta,
            'cuit_negocio'       => $this->cuit_pv,
            'cbte_numero'        => (string) $this->proximo_numero_pv,
            'cbte_letra'         => 'A',
            'cbte_tipo'          => 1,
            'cae'                => '71279049124261',
            'created_at'         => $fecha.' 10:00:00',
        ], $extra));
    }

    /**
     * Nota de crédito autorizada: el movimiento de cuenta corriente y su ticket (`sale_id` NULL y
     * `sale_nota_credito_id` apuntando a la venta, igual que lo deja `AfipNotaCreditoHelper`).
     *
     * @param  \App\Models\Sale $venta Venta que se acredita.
     * @param  int $punto_venta
     * @param  float $importe_iva
     * @param  float $importe_total
     * @param  string $fecha Y-m-d
     * @param  array $extra Columnas del ticket a pisar.
     * @return \App\Models\AfipTicket
     */
    protected function nota_credito_pv($venta, $punto_venta, $importe_iva, $importe_total, $fecha, $extra = [])
    {
        $this->proximo_numero_pv++;

        $movimiento = CurrentAcount::create([
            'detalle'     => 'Nota Credito de test pf pv',
            'description' => 'Devolucion de test',
            'haber'       => $importe_total,
            'status'      => 'nota_credito',
            'sale_id'     => $venta->id,
            'user_id'     => $venta->user_id,
            'moneda_id'   => 1,
            'created_at'  => $fecha.' 11:00:00',
        ]);

        return AfipTicket::create(array_merge([
            'sale_id'              => null,
            'nota_credito_id'      => $movimiento->id,
            'sale_nota_credito_id' => $venta->id,
            'resultado'            => 'A',
            'importe_iva'          => $importe_iva,
            'importe_total'        => $importe_total,
            'afip_fecha_emision'   => $fecha,
            'punto_venta'          => (string) $punto_venta,
            'cuit_negocio'         => $this->cuit_pv,
            'cbte_numero'          => (string) $this->proximo_numero_pv,
            'cbte_letra'           => 'A',
            'cbte_tipo'            => 3,
            'cae'                  => '71279049124262',
            'created_at'           => $fecha.' 11:00:00',
        ], $extra));
    }

    /**
     * Factura de compra con IVA (y, opcionalmente, percepción de IVA) de un dueño, colgada de una
     * compra que existe (`deCompraExistente()` descarta las huérfanas).
     *
     * @param  int $user_id
     * @param  string $fecha Y-m-d (`issued_at`).
     * @param  float $total_iva
     * @param  float $percepcion_iva
     * @param  int $moneda_id Moneda de la compra.
     * @return \App\Models\ProviderOrderAfipTicket
     */
    protected function compra_con_iva_pv($user_id, $fecha, $total_iva, $percepcion_iva = 0, $moneda_id = 1)
    {
        $proveedor = Provider::where('name', TestingFerreteriaSeeder::PROVIDER_BSAS)->firstOrFail();

        $compra = ProviderOrder::create([
            'user_id'     => $user_id,
            'provider_id' => $proveedor->id,
            'moneda_id'   => $moneda_id,
        ]);

        return ProviderOrderAfipTicket::create([
            'user_id'           => $user_id,
            'provider_order_id' => $compra->id,
            'code'              => 'A-0001-'.str_pad((string) $compra->id, 8, '0', STR_PAD_LEFT),
            'issued_at'         => $fecha.' 12:00:00',
            'total_iva'         => $total_iva,
            'total'             => $total_iva * 6,
            'percepcion_iva'    => $percepcion_iva,
            'emisor_cuit'       => '30111111118',
        ]);
    }

    /**
     * Gasto con IVA de un dueño (segunda fuente del IVA crédito).
     *
     * @param  int $user_id
     * @param  string $fecha Y-m-d (`created_at`).
     * @param  float $importe_iva
     * @param  int $moneda_id
     * @return \App\Models\Expense
     */
    protected function gasto_con_iva_pv($user_id, $fecha, $importe_iva, $moneda_id = 1)
    {
        $concepto = ExpenseConcept::where('name', TestingFerreteriaSeeder::CONCEPTO_GASTO_OPERATIVO)->firstOrFail();

        return Expense::create([
            'user_id'            => $user_id,
            'expense_concept_id' => $concepto->id,
            'amount'             => $importe_iva * 6,
            'importe_iva'        => $importe_iva,
            'moneda_id'          => $moneda_id,
            'observations'       => 'Gasto de test pf pv',
            'created_at'         => $fecha.' 12:00:00',
        ]);
    }

    /**
     * Certificado de retención de IVA que le practicaron al comercio.
     *
     * @param  int $user_id
     * @param  string $fecha Y-m-d
     * @param  float $importe
     * @return \App\Models\RetencionSufrida
     */
    protected function retencion_iva_pv($user_id, $fecha, $importe)
    {
        return RetencionSufrida::create([
            'user_id'  => $user_id,
            'impuesto' => 'iva',
            'fecha'    => $fecha,
            'importe'  => $importe,
            'origen'   => RetencionSufrida::ORIGEN_COBRO,
        ]);
    }

    /**
     * Escenario CA5/CA12 (junio de 2031) del dueño del fixture:
     *
     *   PV 3: venta 12100 (IVA 2100)
     *   PV 7: venta  2420 (IVA  420) y nota de crédito 605 (IVA 105)
     *   compra con IVA 630 y percepción de IVA 50; retención de IVA 30
     *
     * Todos los comprobantes salen con la misma `afip_fecha_emision` (10/6) para que el escenario
     * no dependa del criterio de fecha de la misión (eso lo miden los tests de `15_`).
     *
     * @return void
     */
    protected function sembrar_escenario_pv_junio()
    {
        $dueno = $this->dueno_pv();

        $this->sacar_emisor_del_fixture();
        $this->emisor_pv($dueno->id, $this->cuit_pv, 3);
        $this->emisor_pv($dueno->id, $this->cuit_pv, 7);

        $venta_pv3 = $this->venta_pv($dueno->id, '2031-06-10');
        $this->factura_pv($venta_pv3, 3, 2100, 12100, '2031-06-10');

        $venta_pv7 = $this->venta_pv($dueno->id, '2031-06-10');
        $this->factura_pv($venta_pv7, 7, 420, 2420, '2031-06-10');
        $this->nota_credito_pv($venta_pv7, 7, 105, 605, '2031-06-12');

        $this->compra_con_iva_pv($dueno->id, '2031-06-15', 630, 50);
        $this->retencion_iva_pv($dueno->id, '2031-06-20', 30);
    }

    /**
     * Escenario CA6/CA12 (julio de 2031): una venta en pesos (IVA 420, total 2420), una venta en
     * dólares (cotización 1000, IVA 2100 y total 12100 YA en pesos, como se declaró a ARCA) y un
     * gasto en pesos con IVA 63.
     *
     * @return void
     */
    protected function sembrar_escenario_pv_julio()
    {
        $dueno = $this->dueno_pv();

        $venta_pesos = $this->venta_pv($dueno->id, '2031-07-10', 1);
        $this->factura_pv($venta_pesos, 3, 420, 2420, '2031-07-10');

        $venta_dolares = $this->venta_pv($dueno->id, '2031-07-11', 2, 1000);
        $this->factura_pv($venta_dolares, 3, 2100, 12100, '2031-07-11');

        $this->gasto_con_iva_pv($dueno->id, '2031-07-15', 63);
    }

    /**
     * Pega contra `GET api/reportes/posicion-fiscal` con los parámetros dados y devuelve la
     * respuesta cruda (para poder mirar status y cuerpo).
     *
     * @param  array $parametros `desde`, `hasta` y, opcionales, `moneda`, `punto_venta`, `cuit`.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_posicion_pv($parametros)
    {
        return $this->getJson('api/reportes/posicion-fiscal?'.http_build_query($parametros));
    }

    /**
     * Igual que `pedir_posicion_pv()` pero exige 200 y devuelve el array `posicion_fiscal`.
     *
     * @param  array $parametros
     * @return array
     */
    protected function posicion_pv($parametros)
    {
        $respuesta = $this->pedir_posicion_pv($parametros);

        if ($respuesta->getStatusCode() !== 200) {
            $this->fail('GET api/reportes/posicion-fiscal devolvió '.$respuesta->getStatusCode().'. Cuerpo: '.substr($respuesta->getContent(), 0, 300));
        }

        return $respuesta->json('posicion_fiscal');
    }
}
