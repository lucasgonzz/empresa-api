<?php

namespace Tests\Feature\Meta;

use App\Models\PlatformConnector;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-conexion-clientes (10/12/2026) — CA10 del plan: estado de la conexión, activos de Meta y selección.
 *
 * Contrato que fija (plan §12, C1, todo bajo `api/integraciones/meta`, sólo el dueño con `agentes_ia`):
 *   - `GET integraciones/meta` → `{"conexion":{disponible, estado, mensaje, tipo_token, vence_at, conectada_at,
 *     cuenta_meta, pagina, instagram, cuenta_publicitaria, permisos_faltantes}}` con `estado` en
 *     `sin_conectar|conectada|reconectar`. Se arma con lo guardado: no consulta a Graph. NUNCA trae el token.
 *   - `GET integraciones/meta/activos` → páginas (con Instagram y seguidores) y cuentas publicitarias, leídos de
 *     Graph (`me/accounts`, `me/adaccounts`).
 *   - `PUT integraciones/meta/seleccion` → elige página y cuenta; un id que no está en los activos da 422.
 *   - Un token vencido (Graph `code:190`, o un token de usuario con `expires_at` pasado) pasa a «Reconectar».
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Estado_activos_y_seleccion_Test extends MetaTestCase
{
    /**
     * Las llaves de `conexion` que el contrato C1 promete, siempre presentes.
     *
     * @return array<int,string>
     */
    protected function llaves_de_la_conexion()
    {
        return [
            'disponible', 'estado', 'mensaje', 'tipo_token', 'vence_at', 'conectada_at',
            'cuenta_meta', 'pagina', 'instagram', 'cuenta_publicitaria', 'permisos_faltantes',
        ];
    }

    /**
     * 🔴 CA10. El estado de un comercio conectado trae todo lo del contrato, calcula los permisos que faltan de los
     * pedidos y NO contiene el token (ni la palabra `access_token`). No consulta a Graph.
     *
     * @group meta
     * @test
     */
    public function estado_sin_token_en_el_json()
    {
        $this->fake_meta();
        $this->conector_meta_conectado();

        $respuesta = $this->getJson('api/integraciones/meta');

        $respuesta->assertStatus(200);

        $conexion = $respuesta->json('conexion');

        foreach ($this->llaves_de_la_conexion() as $llave) {
            $this->assertArrayHasKey($llave, $conexion, 'Falta `conexion.' . $llave . '` del contrato C1.');
        }

        $this->assertTrue($conexion['disponible']);
        $this->assertSame('conectada', $conexion['estado']);
        $this->assertNull($conexion['mensaje']);
        $this->assertSame('SYSTEM_USER', $conexion['tipo_token']);
        $this->assertNull($conexion['vence_at']);
        $this->assertNotNull($conexion['conectada_at']);
        $this->assertSame(['id' => '777', 'nombre' => 'Usuario de sistema'], $conexion['cuenta_meta']);
        $this->assertSame(['id' => '101', 'nombre' => 'Ferretería Prueba'], $conexion['pagina']);
        $this->assertSame(['id' => '201', 'usuario' => 'ferreteria.prueba'], $conexion['instagram']);
        $this->assertSame(['id' => 'act_301', 'nombre' => 'Cuenta Principal', 'moneda' => 'ARS'], $conexion['cuenta_publicitaria']);

        // El conector de la escena tiene 6 de los 8 permisos: faltan business_management y ads_management. Con el
        // interruptor de anuncios apagado (el default) ads_management no se le reclama al dueño.
        $this->assertSame(['business_management'], $conexion['permisos_faltantes']);

        // Ni el token ni su nombre de columna viajan a la SPA.
        $crudo = $respuesta->getContent();
        $this->assertStringNotContainsString(self::TOKEN, $crudo);
        $this->assertStringNotContainsString('access_token', $crudo);

        $this->assertSame([], $this->pedidos_a_graph(), 'El estado se arma con lo guardado: no consulta a Graph.');
    }

    /**
     * `ads_management` sólo se reclama con el interruptor de anuncios prendido (misión meta-app-review,
     * 23/12/2026): Meta lo aprueba en una segunda presentación, así que un comercio que conectó sin ese permiso no
     * tiene que ver «Faltan permisos» mientras las campañas estén apagadas.
     *
     * @group meta
     * @test
     */
    public function ads_management_falta_solo_con_los_anuncios_prendidos()
    {
        $this->fake_meta();
        $this->conector_meta_conectado(['scopes' => array_values(array_diff(self::PERMISOS, ['ads_management']))]);

        config(['services.meta.anuncios_disponibles' => false]);
        $this->assertSame([], $this->getJson('api/integraciones/meta')->assertStatus(200)->json('conexion.permisos_faltantes'));

        config(['services.meta.anuncios_disponibles' => true]);
        $this->assertSame(['ads_management'], $this->getJson('api/integraciones/meta')->assertStatus(200)->json('conexion.permisos_faltantes'));
    }

    /**
     * 🔴 CA10 (estados de borde). Sin conector el estado es `sin_conectar`; con el interruptor apagado
     * `disponible:false` (la SPA muestra «Disponible muy pronto»). En los dos la forma del JSON es la misma.
     *
     * @group meta
     * @test
     */
    public function estado_sin_conectar_y_no_disponible()
    {
        $this->fake_meta();

        $sin_conectar = $this->getJson('api/integraciones/meta');
        $sin_conectar->assertStatus(200);
        $this->assertSame('sin_conectar', $sin_conectar->json('conexion.estado'));
        $this->assertTrue($sin_conectar->json('conexion.disponible'));

        foreach ($this->llaves_de_la_conexion() as $llave) {
            $this->assertArrayHasKey($llave, $sin_conectar->json('conexion'), 'Falta `conexion.' . $llave . '` sin conectar.');
        }

        config(['services.meta.disponible' => false]);

        $apagado = $this->getJson('api/integraciones/meta');
        $apagado->assertStatus(200);
        $this->assertFalse($apagado->json('conexion.disponible'));
    }

    /**
     * 🔴 CA10. Los activos listan las dos páginas (la 101 con su Instagram y 1500 seguidores, la 102 sin Instagram)
     * y las dos cuentas publicitarias. El pedido a Graph lleva el token por `Authorization: Bearer` y pide los
     * campos del contrato C7.
     *
     * @group meta
     * @test
     */
    public function activos_lista_paginas_ig_y_cuentas()
    {
        $this->conector_meta_conectado();
        $this->fake_meta([
            $this->patron_graph('me/accounts*')   => Http::response($this->paginas_varias(), 200),
            $this->patron_graph('me/adaccounts*') => Http::response($this->cuentas_varias(), 200),
        ]);

        $respuesta = $this->getJson('api/integraciones/meta/activos');

        $respuesta->assertStatus(200);

        $this->assertSame([
            [
                'id' => '101', 'nombre' => 'Ferretería Prueba', 'seguidores' => 1500,
                'instagram' => ['id' => '201', 'usuario' => 'ferreteria.prueba'],
            ],
            ['id' => '102', 'nombre' => 'Otra Página', 'seguidores' => 0, 'instagram' => null],
        ], $respuesta->json('paginas'));

        $cuentas = $respuesta->json('cuentas_publicitarias');
        $this->assertCount(2, $cuentas);
        $this->assertSame('act_301', $cuentas[0]['id']);
        $this->assertSame('Cuenta Principal', $cuentas[0]['nombre']);
        $this->assertSame('ARS', $cuentas[0]['moneda']);
        $this->assertArrayHasKey('estado', $cuentas[0], 'C1: cada cuenta publicitaria trae su `estado`.');
        $this->assertSame('act_302', $cuentas[1]['id']);

        // C7: lecturas con Bearer y los campos acordados.
        $paginas = $this->pedido_a('GET', 'me/accounts');
        $this->assertNotNull($paginas);
        $this->assertSame(self::TOKEN, $this->bearer_de($paginas));
        $this->assertStringContainsString('instagram_business_account', $this->query_de($paginas)['fields']);
        $this->assertStringContainsString('followers_count', $this->query_de($paginas)['fields']);

        $cuentas_pedido = $this->pedido_a('GET', 'me/adaccounts');
        $this->assertNotNull($cuentas_pedido);
        $this->assertSame(self::TOKEN, $this->bearer_de($cuentas_pedido));
        $this->assertStringNotContainsString(self::TOKEN, $cuentas_pedido->url());

        $this->assertSame([], $this->escrituras_a_graph(), 'Listar activos no escribe nada en Meta.');
    }

    /**
     * 🔴 CA10. Sin conexión, los activos responden 409 `sin_conexion`.
     *
     * @group meta
     * @test
     */
    public function activos_sin_conexion_409()
    {
        $this->fake_meta();

        $respuesta = $this->getJson('api/integraciones/meta/activos');

        $respuesta->assertStatus(409);
        $respuesta->assertJsonPath('error', 'sin_conexion');
        $this->assertSame([], $this->pedidos_a_graph());
    }

    /**
     * 🔴 CA10. La selección válida cambia la página y la cuenta publicitaria (la 102 no tiene Instagram: queda
     * `instagram:null`); un id que no está en los activos da 422 `pagina_no_disponible` / `cuenta_no_disponible` y
     * deja la selección anterior intacta.
     *
     * @group meta
     * @test
     */
    public function seleccion_valida_e_invalida()
    {
        $conector = $this->conector_meta_conectado();
        $this->fake_meta([
            $this->patron_graph('me/accounts*')   => Http::response($this->paginas_varias(), 200),
            $this->patron_graph('me/adaccounts*') => Http::response($this->cuentas_varias(), 200),
        ]);

        // Inválidas: nada cambia.
        $this->putJson('api/integraciones/meta/seleccion', ['pagina_id' => '999', 'cuenta_publicitaria_id' => 'act_302'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'pagina_no_disponible');

        $this->putJson('api/integraciones/meta/seleccion', ['pagina_id' => '102', 'cuenta_publicitaria_id' => 'act_999'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'cuenta_no_disponible');

        $extra = $conector->fresh()->extra_config;
        $this->assertSame('101', (string) $extra['pagina_id'], 'Una selección inválida no cambia nada.');
        $this->assertSame('act_301', (string) $extra['cuenta_publicitaria_id']);

        // Válida.
        $respuesta = $this->putJson('api/integraciones/meta/seleccion', ['pagina_id' => '102', 'cuenta_publicitaria_id' => 'act_302']);

        $respuesta->assertStatus(200);
        $this->assertSame('102', (string) $respuesta->json('conexion.pagina.id'));
        $this->assertSame('Otra Página', $respuesta->json('conexion.pagina.nombre'));
        $this->assertNull($respuesta->json('conexion.instagram'), 'La página 102 no tiene Instagram vinculado.');
        $this->assertSame('act_302', $respuesta->json('conexion.cuenta_publicitaria.id'));

        $extra = $conector->fresh()->extra_config;
        $this->assertSame('102', (string) $extra['pagina_id']);
        $this->assertEmpty($extra['instagram_id'] ?? null, 'Sin Instagram vinculado no queda un instagram_id viejo.');
        $this->assertSame('act_302', (string) $extra['cuenta_publicitaria_id']);

        $this->assertStringNotContainsString(self::TOKEN, $respuesta->getContent());
    }

    /**
     * 🔴 CA10. Graph contesta `code:190` (token inválido o vencido): los activos responden 409 `reconectar`, y desde
     * ahí el estado es `reconectar` y el conector queda en `status='error'`.
     *
     * @group meta
     * @test
     */
    public function token_invalido_190_pasa_a_reconectar()
    {
        $conector = $this->conector_meta_conectado();
        $this->fake_meta([
            $this->patron_graph('me/accounts*') => Http::response($this->error_de_graph(190, 'Error validating access token'), 400),
        ]);

        $this->getJson('api/integraciones/meta/activos')
            ->assertStatus(409)
            ->assertJsonPath('error', 'reconectar');

        $estado = $this->getJson('api/integraciones/meta');

        $estado->assertStatus(200);
        $this->assertSame('reconectar', $estado->json('conexion.estado'));
        $this->assertNotEmpty($estado->json('conexion.mensaje'), 'El estado `reconectar` trae el motivo para el dueño.');
        $this->assertSame(PlatformConnector::STATUS_ERROR, $conector->fresh()->status);
    }

    /**
     * 🔴 CA10. Un token de usuario (el que dura 60 días) con `expires_at` vencido es `reconectar` sin tener que
     * preguntarle a Graph.
     *
     * @group meta
     * @test
     */
    public function token_usuario_vencido_reconectar()
    {
        $this->fake_meta();
        $this->conector_meta_conectado(['tipo_token' => 'USER'], ['expires_at' => '2026-12-16 12:00:00']);

        $estado = $this->getJson('api/integraciones/meta');

        $estado->assertStatus(200);
        $this->assertSame('reconectar', $estado->json('conexion.estado'));
        $this->assertSame('USER', $estado->json('conexion.tipo_token'));
        $this->assertNotNull($estado->json('conexion.vence_at'));
        $this->assertSame([], $this->pedidos_a_graph());
    }
}
