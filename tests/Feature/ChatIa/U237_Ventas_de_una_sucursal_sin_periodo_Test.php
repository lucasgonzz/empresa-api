<?php

namespace Tests\Feature\ChatIa;

use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261204, unidad U8 (problema E3, baja) — «ventas de <sucursal>» sin período.
 *
 * 🔴 EL CASO REAL (San Cayetano, conversación 13, mensajes 35-38): el dueño escribió «ventas de Pje. Carmen Frías» sin
 * decir cuándo; el asistente preguntó el período (o buscó clientes de esa localidad) en vez de dar lo más probable:
 * las ventas de HOY agrupadas por sucursal. `consultar_resumen_de_ventas` ya agrupa por sucursal; faltaba la regla en
 * su descripción. No hay filtro nuevo: lo que se fija es el texto que le llega al modelo.
 *
 * Ningún test sale a la red. IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados.
 *
 * @group chat-ia
 */
class U237_Ventas_de_una_sucursal_sin_periodo_Test extends TestCase
{
    use DatabaseTransactions;

    /**
     * CA27: la descripción de `consultar_resumen_de_ventas` que ve el modelo dice que, si el nombre es el de una
     * sucursal y no hay período, se contestan «ventas de HOY» agrupadas por sucursal.
     *
     * @test
     */
    public function la_descripcion_prefiere_la_sucursal_y_hoy()
    {
        $comercio = User::create([
            'name'         => 'Comercio sucursal U237',
            'company_name' => 'Distribuidora U237',
            'email'        => 'sucursal-u237-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $descripcion = '';

        foreach ((new AsistenteIaService())->build_tools(true, false, $comercio) as $herramienta) {
            if (isset($herramienta['name']) && $herramienta['name'] === 'consultar_resumen_de_ventas') {
                $descripcion = (string) $herramienta['description'];
            }
        }

        $this->assertNotSame('', $descripcion, 'consultar_resumen_de_ventas está entre las herramientas que ve el modelo.');
        $this->assertStringContainsString('ventas de HOY', $descripcion);
        $this->assertStringContainsString('sucursal', $descripcion);
    }
}
