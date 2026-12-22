<?php

namespace Tests\Feature\PreciosSinIvaEnVender;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\PdfDocumentSetupHelper;
use App\Models\Article;
use App\Models\Budget;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VistaFiscalFacturaA\VistaFiscalFacturaATestCase;

/**
 * Base común de la suite «precios sin IVA en Vender» (misión soporte-t251-m83, ticket #251 de Doblep Herrajes).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUÉ SE PRUEBA Y POR QUÉ
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Con la opción por negocio `users.vender_net_unit_prices` prendida (apagada por defecto), Vender (SPA) muestra
 *  y deja editar el precio unitario NETO de cada renglón en Factura A y en presupuestos a Responsables
 *  inscriptos. La SPA sigue guardando y mandando sólo el precio FINAL con IVA: la conversión neto -> final
 *  ocurre una única vez en la pantalla. Del lado de la API la misión sólo agrega:
 *
 *    1. la columna `users.vender_net_unit_prices` (default false) y su guard de dueño en `PUT api/user/{id}`;
 *    2. el gate de `POST api/sale-fiscal-preview`: responde si CUALQUIERA de las dos opciones
 *       (`vender_factura_a_iva_summary` o `vender_net_unit_prices`) está prendida.
 *
 *  El resto (guardado de la venta, emisión, presupuesto, PDF) NO cambia, y las suites de cotejo (3 y 4) lo
 *  fijan como REGRESIÓN DECLARADA: pasan hoy y tienen que seguir pasando después de la implementación.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  FIXTURE
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Se reusa entero el de `VistaFiscalFacturaATestCase` (dueño de la ferretería de testing, punto de venta
 *  Responsable inscripto, cliente RI, artículos al 21 / 10,5 / Exento / No Gravado / 50, `renglon()`,
 *  `payload()`, `cotejar_con_la_emision()`, `crear_empleado()`, `crear_cuenta_b()`).
 *
 *  🔴 El `setUp()` del padre deja prendida la opción VIEJA (`vender_factura_a_iva_summary`) porque el preview
 *  la exige hoy. Esta base NO toca la columna nueva en el `setUp()`: así los tests de regresión (CA19 y CA20)
 *  no dependen de que la columna exista, y los de CA1, CA2 y CA18 fallan por el motivo correcto (columna
 *  inexistente o gate 403) y no por un fixture roto. Cada test que necesita la columna nueva la prende o
 *  apaga con `prender_opcion_neta()`.
 */
abstract class PreciosSinIvaEnVenderTestCase extends VistaFiscalFacturaATestCase
{
    /** Columna de la opción nueva (fila del dueño en `users`). */
    const COLUMNA_NETA = 'vender_net_unit_prices';

    /** Etiqueta con la que la opción figura en el registro de cambios del perfil. */
    const ETIQUETA_NETA = 'Cargar y ver los precios sin IVA en Factura A y en presupuestos a responsables inscriptos';

    // ---------------------------------------------------------------------
    // Opción nueva
    // ---------------------------------------------------------------------

    /**
     * Prende o apaga la opción nueva en la fila de un usuario, directo en la base.
     *
     * Con la columna inexistente (estado de hoy) la consulta falla: es el rojo esperado de CA1, CA2 y CA18.
     *
     * @param  bool      $prendida  true la prende, false la apaga.
     * @param  int|null  $user_id   Usuario a tocar; null = el dueño del fixture.
     * @return void
     */
    protected function prender_opcion_neta($prendida, $user_id = null)
    {
        DB::table('users')
            ->where('id', is_null($user_id) ? $this->comercio()->id : $user_id)
            ->update([self::COLUMNA_NETA => $prendida ? 1 : 0]);
    }

    /**
     * Valor crudo (0 o 1) de la opción nueva en la fila de un usuario.
     *
     * @param  int  $user_id  Usuario a leer.
     * @return int
     */
    protected function valor_de_la_opcion_neta($user_id)
    {
        return (int) DB::table('users')->where('id', $user_id)->value(self::COLUMNA_NETA);
    }

    // ---------------------------------------------------------------------
    // Renglones extra (el fixture del padre no trae un segundo artículo al 21 ni un servicio)
    // ---------------------------------------------------------------------

    /**
     * Crea un artículo del dueño gravado al 21 %.
     *
     * @param  string  $nombre  Nombre del artículo.
     * @return \App\Models\Article
     */
    protected function articulo_al_21($nombre)
    {
        return Article::create([
            'name'    => $nombre,
            'user_id' => $this->dueno->id,
            'iva_id'  => $this->iva_id('21'),
            'cost'    => 10,
            'price'   => 100,
            'num'     => 90100 + $this->secuencia_de_articulos(),
            'status'  => 'active',
        ]);
    }

    /**
     * Contador interno para que cada artículo creado en un mismo test tenga un `num` distinto.
     *
     * @return int
     */
    protected function secuencia_de_articulos()
    {
        static $contador = 0;

        $contador++;

        return $contador;
    }

    /**
     * Crea un servicio del dueño.
     *
     * @param  string  $nombre  Nombre del servicio.
     * @param  float   $precio  Precio de catálogo (el de la venta viaja en el renglón).
     * @return \App\Models\Service
     */
    protected function servicio_del_dueno($nombre, $precio)
    {
        return Service::create([
            'name'    => $nombre,
            'price'   => $precio,
            'user_id' => $this->dueno->id,
        ]);
    }

    /**
     * Renglón de servicio tal como lo arma Vender (el IVA del servicio es 21 % fijo en la emisión).
     *
     * @param  \App\Models\Service  $servicio  Servicio vendido.
     * @param  float                $precio    Precio final con IVA.
     * @param  int                  $cantidad  Cantidad.
     * @return array
     */
    protected function renglon_de_servicio($servicio, $precio, $cantidad)
    {
        return [
            'is_service'   => true,
            'id'           => $servicio->id,
            'name'         => $servicio->name,
            'amount'       => $cantidad,
            'price_vender' => $precio,
            'discount'     => null,
        ];
    }

    // ---------------------------------------------------------------------
    // Venta guardada y cuenta corriente
    // ---------------------------------------------------------------------

    /**
     * Última venta guardada del dueño del fixture.
     *
     * @return \App\Models\Sale
     */
    protected function ultima_venta_del_dueno()
    {
        $venta = Sale::where('user_id', $this->dueno->id)->orderBy('id', 'desc')->first();

        $this->assertNotNull($venta, 'No se guardó ninguna venta.');

        return $venta;
    }

    /**
     * Garantiza que el cliente tenga su cuenta corriente en pesos (sin ella, guardar a cuenta corriente revienta).
     *
     * @param  \App\Models\Client  $cliente  Cliente de la venta.
     * @return void
     */
    protected function asegurar_cuenta_del_cliente($cliente)
    {
        $existe = DB::table('credit_accounts')
            ->where('model_name', 'client')
            ->where('model_id', $cliente->id)
            ->where('moneda_id', 1)
            ->exists();

        if (!$existe) {
            CreditAccountHelper::crear_credit_accounts('client', $cliente->id, $this->dueno->id);
        }
    }

    /**
     * Suma del `debe` de los movimientos de cuenta corriente de una venta.
     *
     * @param  int  $sale_id  Venta.
     * @return float
     */
    protected function debe_en_cuenta_corriente($sale_id)
    {
        return (float) CurrentAcount::where('sale_id', $sale_id)->sum('debe');
    }

    // ---------------------------------------------------------------------
    // Presupuestos (patrón de tests/Feature/Presupuestos/PdfPresupuestoIvaTest.php)
    // ---------------------------------------------------------------------

    /**
     * Prepara los diseños de PDF del dueño del fixture (los de «Presupuesto», «Remito», etc.).
     *
     * @return void
     */
    protected function preparar_disenos_de_pdf()
    {
        PdfDocumentSetupHelper::apply_for_owner($this->dueno->id);
    }

    /**
     * Artículo y renglón de presupuesto tal como los manda Vender con el precio ya convertido a final.
     *
     * @param  string  $nombre  Nombre del artículo a crear.
     * @param  float   $precio  Precio unitario FINAL (con IVA).
     * @param  mixed   $alicuota  Alícuota que viaja en `pdf_iva_rate`; null = renglón sin evidencia (histórico).
     * @return array
     */
    protected function renglon_de_presupuesto($nombre, $precio, $alicuota)
    {
        $articulo = $this->articulo_al_21($nombre);

        $renglon = [
            'id'         => $articulo->id,
            'name'       => $articulo->name,
            'amount'     => 1,
            'price'      => $precio,
            'costo_real' => 5,
            'bonus'      => 0,
            'location'   => null,
        ];

        if (!is_null($alicuota)) {
            $renglon['pdf_iva_rate'] = $alicuota;
        }

        return $renglon;
    }

    /**
     * Datos mínimos de alta de un presupuesto para el cliente RI del fixture.
     *
     * @param  float  $total     Total de Vender (final, con IVA).
     * @param  array  $renglones Renglones de `renglon_de_presupuesto()`.
     * @return array
     */
    protected function datos_de_presupuesto($total, array $renglones)
    {
        return [
            'budget_status_id'      => 1,
            'client_id'             => $this->cliente_ri->id,
            'discount_stock'        => 0,
            'iva_aplicado'          => 1,
            'discounts_in_services' => 1,
            'surchages_in_services' => 1,
            'total'                 => $total,
            'articles'              => $renglones,
            'discounts'             => [],
            'surchages'             => [],
            'services'              => [],
            'promocion_vinotecas'   => [],
            'combos'                => [],
        ];
    }

    /**
     * Crea el presupuesto por su ruta normal (POST budget) y lo relee de la base.
     *
     * @param  array  $datos  Datos de `datos_de_presupuesto()`.
     * @return \App\Models\Budget
     */
    protected function guardar_presupuesto(array $datos)
    {
        $response = $this->postJson('api/budget', $datos);

        $response->assertStatus(201);

        return Budget::findOrFail($response->json('model.id'));
    }
}
