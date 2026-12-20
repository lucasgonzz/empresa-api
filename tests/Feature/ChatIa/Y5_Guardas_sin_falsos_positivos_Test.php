<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ContraparteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\DejarDeMandarIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\EsquemaDeDatosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\MencionesIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Client;
use App\Models\PermissionEmpresa;
use App\Models\Provider;
use App\Services\AsistenteIa\AsistenteIaService;
use Tests\Feature\AsistenteWhatsapp\AsistenteWhatsappTestCase;

/**
 * Misión asistente-diario-20261220, ronda 2 (Y5): las guardas de veracidad de Y1 e Y3 no pueden disparar con frases
 * verdaderas de otros flujos, y la otra entidad de una consulta vacía respeta los permisos de lectura.
 *
 * Lo que fija este archivo:
 *  1. `alta_inexistente`: «el pedido al proveedor X quedó creado», «la venta del cliente quedó creada» y similares NO
 *     disparan; «El cliente ya quedó creado, con CUIT…» sigue disparando.
 *  2. `existencia_negada`: no dispara si el turno usó otra consulta de lectura de clientes, proveedores, cuentas, compras o
 *     ventas, ni con frases que no niegan la existencia por nombre; sin herramientas, «no tengo ningún cliente con ese
 *     nombre» sigue disparando.
 *  3. `dejar_de_mandar`: sólo se refiere a informes, resúmenes, reportes, mensajes o «nada»; los avisos de pedidos o de
 *     stock y el Excel no cuentan.
 *  4. `clientes_que_coinciden` / `proveedores_que_coinciden` sólo viajan si la persona del turno puede leer esa entidad, y
 *     sólo con id, nombre y saldo (sin CUIT ni condición de IVA).
 *
 * Ningún test sale a la red: la clave del modelo queda en null.
 *
 * PHP 7.4 estricto (ver RESTRICCIONES.md).
 *
 * @group chat-ia
 */
class Y5_Guardas_sin_falsos_positivos_Test extends AsistenteWhatsappTestCase
{
    /** @var AsistenteIaService */
    protected $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension();

        config([
            'services.deepseek.api_key'                         => null,
            'proteccion_asistente.herramientas.persona_minuto'  => 1000,
            'proteccion_asistente.herramientas.persona_hora'    => 1000,
            'proteccion_asistente.herramientas.negocio_minuto'  => 1000,
            'proteccion_asistente.herramientas.negocio_hora'    => 1000,
        ]);

        EsquemaDeDatosIaHelper::olvidar();

        $this->service = new AsistenteIaService();
    }

    // ---------------------------------------------------------------------
    // 1. alta_inexistente
    // ---------------------------------------------------------------------

    /**
     * @return array<int, array<int, string>>
     */
    public function frases_de_otros_flujos_que_no_son_un_alta()
    {
        return [
            ['El pedido al proveedor Distribuidora Sur quedó creado.'],
            ['El presupuesto para el cliente Pérez quedó creado.'],
            ['El presupuesto del cliente García fue creado.'],
            ['La venta del cliente quedó creada con el número 45.'],
            ['La venta al cliente Juan queda creada cuando confirmes la tarjeta.'],
            ['La tarea para llamar al cliente quedó creada.'],
            ['La compra al proveedor Sur quedó creada.'],
            ['El gasto del proveedor Sur quedó creado.'],
        ];
    }

    /**
     * @test
     * @dataProvider frases_de_otros_flujos_que_no_son_un_alta
     */
    public function el_alta_no_se_afirma_con_cosas_que_quedaron_creadas_de_otros_flujos($frase)
    {
        $this->assertFalse(ContraparteIaHelper::afirma_un_alta($frase), 'No es un alta de cliente: ' . $frase);
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function frases_que_si_afirman_un_alta()
    {
        return [
            ['El cliente ya quedó creado, con CUIT 20235859131 y condición Monotributista.'],
            ['El cliente Trascarton quedó creado.'],
            ['Di de alta al cliente Trascarton.'],
            ['Listo, el proveedor Sur quedó dado de alta.'],
        ];
    }

    /**
     * @test
     * @dataProvider frases_que_si_afirman_un_alta
     */
    public function el_alta_se_sigue_afirmando_cuando_el_sujeto_es_el_cliente_o_el_proveedor($frase)
    {
        $this->assertTrue(ContraparteIaHelper::afirma_un_alta($frase), 'Es un alta afirmada: ' . $frase);
    }

    // ---------------------------------------------------------------------
    // 2. existencia_negada
    // ---------------------------------------------------------------------

    /**
     * @return array<int, array<int, string>>
     */
    public function frases_que_no_niegan_la_existencia_por_nombre()
    {
        return [
            ['No tengo ningún cliente que te deba plata.'],
            ['No tengo ningún proveedor con facturas vencidas hoy.'],
            ['No aparece ningún cliente nuevo este mes.'],
            ['En esa venta no figura el cliente.'],
        ];
    }

    /**
     * @test
     * @dataProvider frases_que_no_niegan_la_existencia_por_nombre
     */
    public function la_existencia_no_se_niega_con_listas_vacias_ni_datos_faltantes_de_una_venta($frase)
    {
        $this->assertFalse(ContraparteIaHelper::niega_sin_haber_buscado($frase, ['consultar_cuentas_corrientes']), 'Con una consulta de cuentas: ' . $frase);
        $this->assertFalse(ContraparteIaHelper::niega_sin_haber_buscado($frase, []), 'Sin herramientas tampoco niega un nombre: ' . $frase);
    }

    /**
     * @test
     */
    public function otra_consulta_de_lectura_del_turno_alcanza_para_no_disparar()
    {
        foreach (['consultar_cuentas_corrientes', 'consultar_ventas_impagas_de_un_cliente', 'consultar_quien_compro_un_articulo', 'consultar_compras_a_un_proveedor'] as $herramienta) {
            $this->assertFalse(
                ContraparteIaHelper::niega_sin_haber_buscado('No tengo ningún cliente con ese nombre.', [$herramienta]),
                'Con ' . $herramienta . ' el turno ya miró clientes o proveedores.'
            );
        }
    }

    /**
     * @test
     */
    public function sin_ninguna_herramienta_negar_el_nombre_sigue_disparando()
    {
        $this->assertTrue(ContraparteIaHelper::niega_sin_haber_buscado('No tengo ningún cliente con ese nombre.', []));
        $this->assertTrue(ContraparteIaHelper::niega_sin_haber_buscado('No encontré ese proveedor.', []));
    }

    // ---------------------------------------------------------------------
    // 3. dejar_de_mandar
    // ---------------------------------------------------------------------

    /**
     * @return array<int, array<int, string>>
     */
    public function frases_que_no_prometen_cortar_los_informes()
    {
        return [
            ['Listo, ya no te llegan los avisos de pedidos nuevos.'],
            ['Listo, ya no te llegan los avisos de artículos sin stock.'],
            ['Listo: no te mando más avisos de stock en cero.'],
            ['No te mando más el Excel, te lo escribo acá.'],
            ['Con 3 unidades ya no te llega para el pedido de 5.'],
        ];
    }

    /**
     * @test
     * @dataProvider frases_que_no_prometen_cortar_los_informes
     */
    public function no_dispara_si_lo_que_se_deja_de_mandar_no_son_los_informes($frase)
    {
        $this->assertFalse(DejarDeMandarIaHelper::promete_dejar_de_mandar($frase), $frase);
    }

    /**
     * @test
     */
    public function la_promesa_real_sin_tarjeta_sigue_disparando()
    {
        $frase = 'Me lo anoto. No te mando nada hasta que me lo pidas.';

        $this->assertTrue(DejarDeMandarIaHelper::promete_dejar_de_mandar($frase));

        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);
        $assistant    = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente']);

        $this->assertTrue(DejarDeMandarIaHelper::promete_sin_cortar($frase, $assistant, $this->comercio));

        $this->assertTrue(DejarDeMandarIaHelper::promete_dejar_de_mandar('Ya no te llegan los informes diarios.'));
        $this->assertTrue(DejarDeMandarIaHelper::promete_dejar_de_mandar('No te mando más resúmenes.'));
    }

    // ---------------------------------------------------------------------
    // 4. Permisos de la otra entidad
    // ---------------------------------------------------------------------

    /**
     * Deja a la persona con EXACTAMENTE esos permisos (crea el slug si la base no lo tiene).
     *
     * @param  \App\Models\User  $persona
     * @param  array  $slugs
     * @return void
     */
    protected function dar_permisos($persona, array $slugs)
    {
        $ids = [];

        foreach ($slugs as $slug) {

            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {
                $permiso = PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'Asistente']);
            }

            $ids[] = $permiso->id;
        }

        $persona->permissions()->sync($ids);
        $persona->load('permissions');
    }

    /**
     * Ejecuta UNA herramienta por el camino real del loop, a nombre de la persona.
     *
     * @param  \App\Models\User  $persona
     * @param  string  $tool
     * @param  array  $input
     * @return array  El contenido decodificado.
     */
    protected function ejecutar_como($persona, $tool, array $input)
    {
        $conversation = AiConversation::create([
            'user_id'         => $this->comercio->id,
            'auth_user_id'    => $persona->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'last_message_at' => now(),
        ]);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultados = $this->service->execute_tool_calls([
            ['type' => 'tool_use', 'id' => 'toolu_y5_' . uniqid(), 'name' => $tool, 'input' => $input],
        ], $conversation, $assistant);

        return json_decode((string) $resultados[0]['content'], true);
    }

    /**
     * @test
     */
    public function el_empleado_sin_client_index_no_recibe_clientes_al_buscar_un_proveedor()
    {
        Client::create(['name' => 'TRASCARTON DIEGO GOLDBERG', 'user_id' => $this->comercio->id, 'cuit' => '20235859131']);

        $this->dar_permisos($this->empleado, ['provider.index']);

        $r = $this->ejecutar_como($this->empleado, 'consultar_proveedores', ['busqueda' => 'TRASCARTON']);

        $this->assertArrayNotHasKey('clientes_que_coinciden', $r, 'Sin client.index no viajan clientes: ' . json_encode($r));
        $this->assertStringNotContainsString('20235859131', json_encode($r));
        $this->assertStringNotContainsString('TRASCARTON DIEGO', json_encode($r));
    }

    /**
     * @test
     */
    public function el_empleado_sin_provider_index_no_recibe_proveedores_al_buscar_un_cliente()
    {
        Provider::create(['name' => 'ZORZAL DISTRIBUIDORA Y5', 'user_id' => $this->comercio->id]);

        $this->dar_permisos($this->empleado, ['client.index']);

        $r = $this->ejecutar_como($this->empleado, 'consultar_clientes', ['busqueda' => 'ZORZAL']);

        $this->assertArrayNotHasKey('proveedores_que_coinciden', $r, 'Sin provider.index no viajan proveedores: ' . json_encode($r));
        $this->assertStringNotContainsString('ZORZAL DISTRIBUIDORA', json_encode($r));
    }

    /**
     * @test
     */
    public function con_el_permiso_viajan_solo_id_nombre_y_saldo()
    {
        $cliente = Client::create(['name' => 'TRASCARTON DIEGO GOLDBERG', 'user_id' => $this->comercio->id, 'cuit' => '20235859131']);

        $this->dar_permisos($this->empleado, ['provider.index', 'client.index']);

        foreach ([$this->empleado, $this->comercio] as $persona) {

            $r = $this->ejecutar_como($persona, 'consultar_proveedores', ['busqueda' => 'TRASCARTON']);

            $this->assertArrayHasKey('clientes_que_coinciden', $r, 'Con client.index (o dueño) viajan: ' . json_encode($r));
            $fila = $r['clientes_que_coinciden'][0];
            $this->assertSame((int) $cliente->id, (int) $fila['id']);
            $this->assertSame('TRASCARTON DIEGO GOLDBERG', $fila['nombre']);
            $this->assertArrayHasKey('saldo', $fila);
            $this->assertArrayNotHasKey('cuit', $fila);
            $this->assertArrayNotHasKey('condicion_iva', $fila);
            $this->assertStringNotContainsString('20235859131', json_encode($r));
        }
    }

    /**
     * El envoltorio nuevo de `consultar_clientes` sigue siendo legible para las menciones.
     *
     * @test
     */
    public function las_menciones_leen_el_envoltorio_de_consultar_clientes_vacio()
    {
        $cliente = Client::create(['name' => 'TRASCARTON DIEGO GOLDBERG', 'user_id' => $this->comercio->id]);

        $r = $this->ejecutar_como($this->comercio, 'consultar_clientes', ['busqueda' => 'cuenta corriente de TRASCARTON']);

        $this->assertArrayHasKey('coincidencias_parciales', $r);

        $candidatos = MencionesIaHelper::candidatos_de_tool('consultar_clientes', $r);

        $this->assertIsArray($candidatos);
        $this->assertSame((int) $cliente->id, (int) $r['coincidencias_parciales'][0]['id']);
    }
}
