<?php

namespace Tests\Feature\Compras;

use App\Exports\ProviderOrderExport;
use App\Http\Controllers\Helpers\Numbers;
use App\Models\ProviderOrder;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Misión `compras-cantidades-decimales` (3/12/2026) — criterios de aceptación CA2 a CA5 del PLAN.
 *
 * El problema: las columnas `article_provider_order.amount`, `amount_pedida` y `received` (y
 * `article_provider.amount`) eran INT. Una compra de 2,5 kg dejaba el pivote en 3 (la base
 * redondea sin error), el total y la deuda con el proveedor salían con 3, cada edición sin
 * cambios restaba 0,5 al stock (el delta se calcula contra el pivote redondeado) y borrar la
 * compra devolvía 3 en lugar de 2,5.
 *
 * Todos los tests le pegan al endpoint real (`POST/PUT/DELETE api/provider-order`) con base de
 * por medio. Escenario base: Pinza (costo 1000), `moneda_id` 1, `total_with_iva` 0,
 * `update_stock` 1, `update_prices` 0. El stock se mide RELATIVO al inicial del test.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados,
 * union types, promoción de constructor, readonly, enum ni #[...].
 */
class Cantidades_decimales_Test extends ComprasTestCase
{
    /**
     * Tolerancia para comparar cantidades e importes (centavos).
     */
    const DELTA = 0.001;

    /**
     * Arma el payload de la compra de Pinza con las banderas del escenario base de la misión.
     *
     * @param float $amount Cantidad pedida.
     * @param float|null $received Cantidad recibida (null = no cargada).
     * @return array<string,mixed>
     */
    protected function payload_de_pinza($amount, $received)
    {
        return $this->payload_compra([
            'moneda_id'      => 1,
            'total_with_iva' => 0,
            'update_stock'   => 1,
            'update_prices'  => 0,
            'articles'       => [
                $this->item('Pinza', 1000, $amount, ['received' => $received]),
            ],
        ]);
    }

    /**
     * Crea la compra por el endpoint real y devuelve el modelo persistido.
     *
     * @param array<string,mixed> $payload
     * @return \App\Models\ProviderOrder
     */
    protected function crear_compra($payload)
    {
        $response = $this->postJson('api/provider-order', $payload);

        $response->assertStatus(201);

        return ProviderOrder::find($response->json('model.id'));
    }

    /**
     * Fila cruda del pivote `article_provider_order` de Pinza en la compra (strings tal cual los
     * devuelve la base, sin casts del modelo).
     *
     * @param \App\Models\ProviderOrder $compra
     * @return object
     */
    protected function pivote_de_pinza($compra)
    {
        $fila = DB::table('article_provider_order')
                    ->where('provider_order_id', $compra->id)
                    ->where('article_id', $this->articulo('Pinza')->id)
                    ->first();

        $this->assertNotNull($fila, 'La compra no dejó el renglón de Pinza en article_provider_order.');

        return $fila;
    }

    /**
     * Stock actual de Pinza como float.
     *
     * @return float
     */
    protected function stock_de_pinza()
    {
        return (float) $this->articulo('Pinza')->stock;
    }

    /**
     * Debe de la cuenta corriente del proveedor generado por la compra.
     *
     * @param \App\Models\ProviderOrder $compra
     * @return float
     */
    protected function debe_de_la_compra($compra)
    {
        return (float) DB::table('current_acounts')
                            ->where('provider_order_id', $compra->id)
                            ->value('debe');
    }

    /**
     * Cantidad que el historial de proveedores (`article_provider`) guarda para el par
     * Pinza / proveedor de la compra.
     *
     * @param \App\Models\ProviderOrder $compra
     * @return string|null
     */
    protected function cantidad_en_historial_de_proveedor($compra)
    {
        return DB::table('article_provider')
                    ->where('article_id', $this->articulo('Pinza')->id)
                    ->where('provider_id', $compra->provider_id)
                    ->value('amount');
    }

    /**
     * CA2 — una compra de 2,5 kg (recibida sin cargar): el pivote guarda 2,50 (no 3), el stock
     * suma 2,5, el total y la deuda con el proveedor son 2500 y el historial de proveedores
     * también dice 2,50.
     *
     * @group compras
     * @test
     */
    public function una_compra_de_dos_kilos_y_medio_suma_dos_y_medio()
    {
        $this->set_condicion_iva('RRII');
        $this->quitar_bonificaciones_de_buenos_aires();

        $pinza = $this->articulo('Pinza');
        $snapshot = $this->snapshot_articulo($pinza);
        $stock_inicial = (float) $pinza->stock;

        try {
            $compra = $this->crear_compra($this->payload_de_pinza(2.5, null));
            $pivote = $this->pivote_de_pinza($compra);

            $this->assertEqualsWithDelta(2.5, (float) $pivote->amount, self::DELTA, 'El pivote tiene que guardar amount 2,50 y no redondearlo a entero.');
            $this->assertNull($pivote->received, 'received sin cargar tiene que quedar NULL.');

            $this->assertEqualsWithDelta($stock_inicial + 2.5, $this->stock_de_pinza(), self::DELTA, 'El stock tiene que sumar 2,5.');

            $compra->refresh();
            $this->assertEqualsWithDelta(2500, (float) $compra->total, self::DELTA, 'El total de la compra tiene que ser 2,5 x 1000 = 2500 (con el pivote entero daba 3000).');
            $this->assertEqualsWithDelta(2500, $this->debe_de_la_compra($compra), self::DELTA, 'La deuda con el proveedor tiene que ser 2500.');

            $this->assertEqualsWithDelta(2.5, (float) $this->cantidad_en_historial_de_proveedor($compra), self::DELTA, 'article_provider.amount tiene que registrar 2,50.');
        } finally {
            $this->restaurar_articulo($pinza, $snapshot);
        }
    }

    /**
     * CA2 — la misma compra de 2,5 con la recibida también cargada en 2,5: pivote 2,50 / 2,50 y
     * los mismos números.
     *
     * @group compras
     * @test
     */
    public function con_la_recibida_cargada_tambien_guarda_dos_y_medio()
    {
        $this->set_condicion_iva('RRII');
        $this->quitar_bonificaciones_de_buenos_aires();

        $pinza = $this->articulo('Pinza');
        $snapshot = $this->snapshot_articulo($pinza);
        $stock_inicial = (float) $pinza->stock;

        try {
            $compra = $this->crear_compra($this->payload_de_pinza(2.5, 2.5));
            $pivote = $this->pivote_de_pinza($compra);

            $this->assertEqualsWithDelta(2.5, (float) $pivote->amount, self::DELTA, 'El pivote tiene que guardar amount 2,50.');
            $this->assertEqualsWithDelta(2.5, (float) $pivote->received, self::DELTA, 'El pivote tiene que guardar received 2,50.');

            $this->assertEqualsWithDelta($stock_inicial + 2.5, $this->stock_de_pinza(), self::DELTA, 'El stock tiene que sumar 2,5.');

            $compra->refresh();
            $this->assertEqualsWithDelta(2500, (float) $compra->total, self::DELTA, 'El total tiene que ser 2500.');
            $this->assertEqualsWithDelta(2500, $this->debe_de_la_compra($compra), self::DELTA, 'La deuda con el proveedor tiene que ser 2500.');
        } finally {
            $this->restaurar_articulo($pinza, $snapshot);
        }
    }

    /**
     * CA3 — recepción parcial de 1,25: pedida 2,5 y recibida 1,25 → pivote 2,50 / 1,25, el stock
     * suma 1,25 y el total es 1250 (se cobra lo recibido).
     *
     * @group compras
     * @test
     */
    public function la_recepcion_parcial_de_uno_veinticinco_suma_eso()
    {
        $this->set_condicion_iva('RRII');
        $this->quitar_bonificaciones_de_buenos_aires();

        $pinza = $this->articulo('Pinza');
        $snapshot = $this->snapshot_articulo($pinza);
        $stock_inicial = (float) $pinza->stock;

        try {
            $compra = $this->crear_compra($this->payload_de_pinza(2.5, 1.25));
            $pivote = $this->pivote_de_pinza($compra);

            $this->assertEqualsWithDelta(2.5, (float) $pivote->amount, self::DELTA, 'El pivote tiene que guardar la pedida 2,50.');
            $this->assertEqualsWithDelta(1.25, (float) $pivote->received, self::DELTA, 'El pivote tiene que guardar la recibida 1,25 (con INT queda en 1).');

            $this->assertEqualsWithDelta($stock_inicial + 1.25, $this->stock_de_pinza(), self::DELTA, 'El stock tiene que sumar 1,25.');

            $compra->refresh();
            $this->assertEqualsWithDelta(1250, (float) $compra->total, self::DELTA, 'El total tiene que ser 1,25 x 1000 = 1250 (con INT daba 1000).');
        } finally {
            $this->restaurar_articulo($pinza, $snapshot);
        }
    }

    /**
     * CA3 — completar la recepción: la compra tenía recibida 1,25 y se edita a 2,5. El stock
     * queda en inicial + 2,50 con UN movimiento "Act Compra a proveedor" de 1,25, y el total
     * pasa a 2500.
     *
     * @group compras
     * @test
     */
    public function completar_la_recepcion_suma_la_diferencia()
    {
        $this->set_condicion_iva('RRII');
        $this->quitar_bonificaciones_de_buenos_aires();

        $pinza = $this->articulo('Pinza');
        $snapshot = $this->snapshot_articulo($pinza);
        $stock_inicial = (float) $pinza->stock;

        try {
            $compra = $this->crear_compra($this->payload_de_pinza(2.5, 1.25));

            // Marca de agua: sólo cuentan los movimientos que genera la edición.
            $marca_de_agua = (int) StockMovement::max('id');

            $this->putJson('api/provider-order/'.$compra->id, $this->payload_de_pinza(2.5, 2.5))->assertStatus(200);

            $this->assertEqualsWithDelta($stock_inicial + 2.5, $this->stock_de_pinza(), self::DELTA, 'Tras completar la recepción el stock tiene que ser inicial + 2,50 (con INT movía 1,5).');

            $nuevos = StockMovement::where('provider_order_id', $compra->id)
                                    ->where('id', '>', $marca_de_agua)
                                    ->get();

            $this->assertCount(1, $nuevos, 'La edición tiene que generar un solo movimiento de stock.');
            $this->assertEqualsWithDelta(1.25, (float) $nuevos->first()->amount, self::DELTA, 'El movimiento de la edición tiene que ser la diferencia: 1,25.');

            $compra->refresh();
            $this->assertEqualsWithDelta(2500, (float) $compra->total, self::DELTA, 'El total tiene que pasar a 2500.');
        } finally {
            $this->restaurar_articulo($pinza, $snapshot);
        }
    }

    /**
     * CA4 — editar sin cambios no mueve el stock: con el pivote redondeado a 3 el delta contra
     * el request (2,5) daba -0,5 y cada guardado restaba medio kilo. Con decimales no hay
     * movimiento nuevo y el stock sigue en inicial + 2,50.
     *
     * @group compras
     * @test
     */
    public function editar_sin_cambios_no_mueve_el_stock()
    {
        $this->set_condicion_iva('RRII');
        $this->quitar_bonificaciones_de_buenos_aires();

        $pinza = $this->articulo('Pinza');
        $snapshot = $this->snapshot_articulo($pinza);
        $stock_inicial = (float) $pinza->stock;

        try {
            $payload = $this->payload_de_pinza(2.5, null);
            $compra = $this->crear_compra($payload);

            $movimientos_antes = StockMovement::where('provider_order_id', $compra->id)->count();

            $this->putJson('api/provider-order/'.$compra->id, $payload)->assertStatus(200);

            $this->assertEqualsWithDelta($stock_inicial + 2.5, $this->stock_de_pinza(), self::DELTA, 'Guardar sin cambios no puede alterar el stock (con INT lo bajaba 0,5).');
            $this->assertSame(
                $movimientos_antes,
                StockMovement::where('provider_order_id', $compra->id)->count(),
                'Guardar sin cambios no tiene que crear ningún movimiento de stock.'
            );

            $this->assertEqualsWithDelta(2.5, (float) $this->pivote_de_pinza($compra)->amount, self::DELTA, 'El pivote sigue en 2,50 tras la edición.');
        } finally {
            $this->restaurar_articulo($pinza, $snapshot);
        }
    }

    /**
     * CA4 — borrar la compra de 2,5 devuelve exactamente 2,5 (con el pivote en 3 devolvía 3 y el
     * stock quedaba medio kilo por debajo de donde empezó).
     *
     * @group compras
     * @test
     */
    public function borrar_devuelve_dos_y_medio_exacto()
    {
        $this->set_condicion_iva('RRII');
        $this->quitar_bonificaciones_de_buenos_aires();

        $pinza = $this->articulo('Pinza');
        $snapshot = $this->snapshot_articulo($pinza);
        $stock_inicial = (float) $pinza->stock;

        try {
            $compra = $this->crear_compra($this->payload_de_pinza(2.5, null));

            $this->assertEqualsWithDelta($stock_inicial + 2.5, $this->stock_de_pinza(), self::DELTA, 'La compra tiene que haber sumado 2,5; si no, el escenario no sirve.');

            $this->deleteJson('api/provider-order/'.$compra->id)->assertStatus(200);

            $this->assertEqualsWithDelta($stock_inicial, $this->stock_de_pinza(), self::DELTA, 'Borrar la compra tiene que devolver 2,5 y dejar el stock en el inicial exacto (con INT devolvía 3).');
        } finally {
            $this->restaurar_articulo($pinza, $snapshot);
        }
    }

    /**
     * CA5 — las compras enteras no cambian: pedida 10 / recibida 8 → pivote 10 / 8, stock +8,
     * total 8000 y la descripción del total sigue diciendo "x 10 u." (no "x 10.00 u.").
     * Este test pasa ya antes del cambio: protege que la migración y el formateo no rompan lo
     * entero.
     *
     * @group compras
     * @test
     */
    public function una_compra_entera_queda_igual_que_antes()
    {
        $this->set_condicion_iva('RRII');
        $this->quitar_bonificaciones_de_buenos_aires();

        $pinza = $this->articulo('Pinza');
        $snapshot = $this->snapshot_articulo($pinza);
        $stock_inicial = (float) $pinza->stock;

        try {
            $compra = $this->crear_compra($this->payload_de_pinza(10, 8));
            $pivote = $this->pivote_de_pinza($compra);

            $this->assertSame(10.0, (float) $pivote->amount, 'La pedida entera sigue valiendo 10.');
            $this->assertSame(8.0, (float) $pivote->received, 'La recibida entera sigue valiendo 8.');

            $this->assertEqualsWithDelta($stock_inicial + 8, $this->stock_de_pinza(), self::DELTA, 'El stock suma la recibida (8).');

            $compra->refresh();
            $this->assertEqualsWithDelta(8000, (float) $compra->total, self::DELTA, 'El total es 8 x 1000 = 8000.');

            $this->assertStringContainsString('x 10 u.', (string) $compra->price_description, 'La descripción del total tiene que seguir diciendo "x 10 u.".');
            $this->assertStringNotContainsString('10.00', (string) $compra->price_description, 'La descripción no tiene que mostrar "10.00".');
        } finally {
            $this->restaurar_articulo($pinza, $snapshot);
        }
    }

    /**
     * CA5 (PDF y Excel) — el formateador de cantidades y la planilla de la compra no muestran
     * ceros de más: "Ped: 10 / Rec: 8" para una compra entera (como hoy) y "Ped: 2,5 / Rec: 1,25"
     * para una decimal; el Excel trae las cantidades como número (2.5 y 10.0 float).
     *
     * @group compras
     * @test
     */
    public function el_pdf_y_el_excel_muestran_la_cantidad_sin_ceros_de_mas()
    {
        $this->assertTrue(
            method_exists(Numbers::class, 'cantidad'),
            'Falta Numbers::cantidad($valor), el formateador de cantidades del PDF y de la descripción del total.'
        );

        $this->set_condicion_iva('RRII');
        $this->quitar_bonificaciones_de_buenos_aires();

        $pinza = $this->articulo('Pinza');
        $snapshot = $this->snapshot_articulo($pinza);

        try {
            $compra_entera = $this->crear_compra($this->payload_de_pinza(10, 8));
            $compra_decimal = $this->crear_compra($this->payload_de_pinza(2.5, 1.25));

            // Lo que imprime ProviderOrderPdf::printArticle(): "Ped: <amount> / Rec: <received>".
            $pivote_entero = $this->pivote_de_pinza($compra_entera);
            $this->assertSame('Ped: 10 / Rec: 8', 'Ped: '.Numbers::cantidad($pivote_entero->amount).' / Rec: '.Numbers::cantidad($pivote_entero->received));

            $pivote_decimal = $this->pivote_de_pinza($compra_decimal);
            $this->assertSame('Ped: 2,5 / Rec: 1,25', 'Ped: '.Numbers::cantidad($pivote_decimal->amount).' / Rec: '.Numbers::cantidad($pivote_decimal->received));

            // Excel: la columna de cantidad (índice 3) es numérica, no el string "10.00".
            $fila_entera = (new ProviderOrderExport($compra_entera->id))->array()[0];
            $this->assertSame(10.0, $fila_entera[3], 'El Excel tiene que traer la cantidad entera como número (10.0).');

            $fila_decimal = (new ProviderOrderExport($compra_decimal->id))->array()[0];
            $this->assertSame(2.5, $fila_decimal[3], 'El Excel tiene que traer la cantidad decimal como número (2.5).');
        } finally {
            $this->restaurar_articulo($pinza, $snapshot);
        }
    }
}
