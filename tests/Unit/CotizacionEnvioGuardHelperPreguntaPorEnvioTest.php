<?php

namespace Tests\Unit;

use App\Http\Controllers\Helpers\CotizacionEnvioGuardHelper;
use PHPUnit\Framework\TestCase;

/**
 * Misión asistente-diario-20261128-envio (ENMIENDA, REVISION-3) — el detector ESTRICTO de preguntas de envío sobre
 * el texto del CLIENTE. Cuenta sustantivos y preguntas de envío o entrega a domicilio; NO cuentan los verbos sueltos
 * sobre documentos, stock o pagos («enviame la lista», «te envío el comprobante», «¿traen Fernet?»).
 *
 * PHP 7.4.
 */
class CotizacionEnvioGuardHelperPreguntaPorEnvioTest extends TestCase
{
    /**
     * Textos del cliente que SÍ preguntan por el envío (incluye los falsos negativos de la revisión 3).
     *
     * @return array<int, array{0: string}>
     */
    public function preguntas_de_envio()
    {
        $textos = [
            '¿Hacen envíos?', 'hacen envios a La Calera?', '¿Tienen envío?', 'Cuánto cuesta el envío', 'costo de envío a Villa Allende',
            '¿El envío es gratis?', 'Envío gratis?', 'envío a Carlos Paz?', '¿Con envío sin cargo?', '¿Cuál es el costo del envío?',
            '¿Tienen delivery?', 'hacen delivery', '¿Entregan a domicilio?', 'reparto a domicilio?', 'se puede a domicilio',
            '¿Cobran peaje?', 'hay peaje a Carlos Paz', '¿Hay flete a Carlos Paz?', 'cuánto sale el flete', '¿Tienen cadete?',
            '¿Llegan a Villa Allende?', 'llegan hasta Carlos Paz?', '¿Hasta dónde llegan?', 'hasta donde llegan con la entrega',
            '¿Me lo traen a casa?', 'me lo traen?', '¿Me lo acercan hasta la obra?', 'me lo alcanzan a casa?', '¿Me lo mandan?',
            '¿Me lo llevan a mi casa?', '¿Pueden alcanzarlo a casa?', 'se puede acercar a mi local?', 'me lo envían?',
            '¿Mandan a Córdoba?', 'mandan hasta La Calera', '¿Llevan a Villa Allende?', '¿Traen hasta acá?', '¿Entregan en Carlos Paz?',
            'Cuánto sale mandar a Villa Allende', 'cuánto sale mandarlo', 'cuánto cobran por llevarlo', 'cuánto cobran por mandarlo',
            'cuánto sale llevarlo a casa', 'cuánto es el envío', '¿Lo pasan a buscar o hay que retirar?', 'pasan a buscar el pedido?',
            '¿Se retira en el local o lo mandan?', 'me lo dejan en la puerta de mi casa?',
            // Revisión 4: subjuntivos y «me lo pueden…».
            'y para que me lo acerquen?', 'quiero que me lo traigan', '¿Cuánto me sale que me lo traigan?', '¿Me lo pueden mandar?',
            '¿Me lo pueden enviar a Villa María?', '¿Pueden traérmelo?', '¿Envían al interior?', '¿Envían por Andreani?',
            '¿Pueden entregarlo el martes?',
        ];

        return array_map(function ($texto) {
            return [$texto];
        }, $textos);
    }

    /**
     * Textos del cliente que NO preguntan por el envío: documentos, stock, pagos y compras.
     *
     * @return array<int, array{0: string}>
     */
    public function textos_sin_pregunta_de_envio()
    {
        $textos = [
            'enviame la lista', 'enviame el catálogo', 'enviame una foto', 'enviame el total', 'enviame la factura', 'envíame el presupuesto',
            'te envío el comprobante', 'ya te envié la transferencia', 'te lo envío ahora', 'te envío el comprobante de pago',
            '¿Traen Fernet?', '¿Traen Malbec de 750?', '¿Tienen stock de Malbec?', '¿Entregan factura A?', '¿Entregan factura?',
            'quiero llevar 2 botellas', 'me llevo 3', 'me lo llevo', '¿Cuánto sale el Fernet?', '¿Cuánto cuesta el Malbec?',
            '¿Aceptan transferencia?', 'pago con tarjeta', '¿Pueden mandarme el CBU?', 'mandame la foto', 'mandame el precio',
            // Revisión 4: cantidades tras llevar, negociación y retiro por el local.
            '¿Cuánto sale si llevo 6?', '¿Cuánto me cobran por llevar 10 cajas?', '¿Cuánto cuesta llevar 10?', '¿Me lo dejan a $15.000?',
            '¿A qué hora puedo pasar a buscar?',
            'hola, buen día', '¿Qué horarios tienen?', '', 'gracias', 'dale, quiero 6 de Fernet', '¿Me pasan la lista de precios?',
        ];

        return array_map(function ($texto) {
            return [$texto];
        }, $textos);
    }

    /**
     * @dataProvider preguntas_de_envio
     * @param  string  $texto
     * @return void
     */
    public function test_detecta_las_preguntas_de_envio($texto)
    {
        $this->assertTrue(CotizacionEnvioGuardHelper::pregunta_por_envio($texto), $texto);
    }

    /**
     * @dataProvider textos_sin_pregunta_de_envio
     * @param  string  $texto
     * @return void
     */
    public function test_no_toma_por_envio_los_verbos_de_documentos_stock_o_pagos($texto)
    {
        $this->assertFalse(CotizacionEnvioGuardHelper::pregunta_por_envio($texto), $texto);
    }
}
