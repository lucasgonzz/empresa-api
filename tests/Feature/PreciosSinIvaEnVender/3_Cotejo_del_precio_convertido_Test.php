<?php

namespace Tests\Feature\PreciosSinIvaEnVender;

/**
 * CA19 de la misión soporte-t251-m83: cotejo del precio convertido contra la emisión (REGRESIÓN DECLARADA).
 *
 * La SPA convierte el neto tipeado a precio final UNA vez (`final = neto * (1 + alícuota)`) y manda a
 * `POST api/sale` sólo el final, igual que hoy. Estos tests guardan ventas con los renglones que arma la SPA
 * (precio final, alícuota del artículo) y fijan que el motor de emisión (`AfipHelper::getImportes()`) obtiene
 * exactamente el neto y el IVA esperados, y que el preview devuelve lo mismo (`cotejar_con_la_emision`).
 *
 * PASAN HOY: prueban que la representación canónica (precio final con IVA) no cambia el guardado ni la emisión.
 * Después de la implementación tienen que seguir pasando sin tocarse.
 */
class Cotejo_del_precio_convertido_Test extends PreciosSinIvaEnVenderTestCase
{
    /**
     * Los dos artículos del ticket #251: 1747,95 y 695,10 al 21 % dan neto 2019,05, IVA 424,00 y total 2443,05.
     *
     * @return void
     */
    public function test_dos_articulos_del_ticket()
    {
        $items = [
            $this->renglon($this->martillo(), 1747.95, 1),
            $this->renglon($this->articulo_al_21('Segundo articulo del ticket 251'), 695.10, 1),
        ];

        $importes = $this->cotejar_con_la_emision($this->payload($items));

        $this->assert_importes($importes, [
            'neto_gravado' => 2019.05,
            'no_gravado'   => 0.00,
            'exento'       => 0.00,
            'iva_total'    => 424.00,
            'total'        => 2443.05,
            'alicuotas'    => ['21' => [2019.05, 424.00]],
        ]);

        $venta = $this->ultima_venta_del_dueno();

        $this->assertEqualsWithDelta(2443.05, (float) $venta->total, self::DELTA, 'sales.total es la suma de los precios finales.');
    }

    /**
     * Neto tipeado 1000 al 21 % = precio final 1210 en el renglón: la emisión obtiene neto 1000 e IVA 210.
     *
     * @return void
     */
    public function test_neto_1000_emite_1000_y_210()
    {
        $items = [$this->renglon($this->martillo(), 1210, 1)];

        $importes = $this->cotejar_con_la_emision($this->payload($items));

        $this->assert_importes($importes, [
            'neto_gravado' => 1000.00,
            'no_gravado'   => 0.00,
            'exento'       => 0.00,
            'iva_total'    => 210.00,
            'total'        => 1210.00,
            'alicuotas'    => ['21' => [1000.00, 210.00]],
        ]);

        $venta = $this->ultima_venta_del_dueno();

        $this->assertEqualsWithDelta(1210.00, (float) $venta->total, self::DELTA, 'sales.total = precio final.');

        // El precio del renglón se guarda tal cual lo mandó la SPA: una sola representación, el final con IVA.
        $precio_guardado = (float) $venta->articles()->first()->pivot->price;

        $this->assertEqualsWithDelta(1210.00, $precio_guardado, self::DELTA, 'article_sale.price es el final, sin IVA duplicado.');
    }

    /**
     * Tasas mixtas: 1210 al 21 + 1105 al 10,5 + 500 Exento + 300 No Gravado.
     *
     * Total = 1210 + 1105 + 500 + 300 = 3115 (neto gravado 2000 + IVA 210 + 105 + exento 500 + no gravado 300).
     * El PLAN §6 CA19 dice 3415 por un error de suma: las demás cifras del plan (2000, 210, 105, 500, 300)
     * suman 3115 y es lo que emite el motor.
     *
     * @return void
     */
    public function test_tasas_mixtas()
    {
        $items = [
            $this->renglon($this->martillo(), 1210, 1),
            $this->renglon($this->tornillo(), 1105, 1),
            $this->renglon($this->semilla_exenta(), 500, 1),
            $this->renglon($this->libro_no_gravado(), 300, 1),
        ];

        $importes = $this->cotejar_con_la_emision($this->payload($items));

        $this->assert_importes($importes, [
            'neto_gravado' => 2000.00,
            'no_gravado'   => 300.00,
            'exento'       => 500.00,
            'iva_total'    => 315.00,
            'total'        => 3115.00,
            'alicuotas'    => ['21' => [1000.00, 210.00], '10' => [1000.00, 105.00]],
        ]);

        $venta = $this->ultima_venta_del_dueno();

        $this->assertEqualsWithDelta(3115.00, (float) $venta->total, self::DELTA, 'sales.total de las tasas mixtas.');
    }

    /**
     * Un servicio de 1210 se emite al 21 % fijo: base 1000 e IVA 210.
     *
     * @return void
     */
    public function test_servicio_al_21()
    {
        $servicio = $this->servicio_del_dueno('Servicio del ticket 251', 1210);

        $items = [$this->renglon_de_servicio($servicio, 1210, 1)];

        $importes = $this->cotejar_con_la_emision($this->payload($items));

        $this->assert_importes($importes, [
            'neto_gravado' => 1000.00,
            'no_gravado'   => 0.00,
            'exento'       => 0.00,
            'iva_total'    => 210.00,
            'total'        => 1210.00,
            'alicuotas'    => ['21' => [1000.00, 210.00]],
        ]);
    }

    /**
     * Venta a cuenta corriente: la cuenta del cliente se debita con el precio final (1210), sin IVA aparte.
     *
     * @return void
     */
    public function test_cuenta_corriente_igual_al_total()
    {
        $this->asegurar_cuenta_del_cliente($this->cliente_ri);

        $items = [$this->renglon($this->martillo(), 1210, 1)];

        $payload = $this->payload($items, [
            'save_current_acount'        => 1,
            'omitir_en_cuenta_corriente' => 0,
        ]);

        $venta = $this->guardar_venta($payload);

        $this->assertEqualsWithDelta(1210.00, (float) $venta->total, self::DELTA, 'sales.total.');
        $this->assertEqualsWithDelta(
            1210.00,
            $this->debe_en_cuenta_corriente($venta->id),
            self::DELTA,
            'current_acounts.debe de la venta tiene que ser el total con IVA.'
        );

        $importes = $this->importes_de_emision($venta);

        $this->assertEqualsWithDelta(1000.00, (float) $importes['gravado'], self::DELTA, 'La emisión de esa venta tiene neto 1000.');
        $this->assertEqualsWithDelta(210.00, (float) $importes['iva'], self::DELTA, 'La emisión de esa venta tiene IVA 210.');
    }
}
