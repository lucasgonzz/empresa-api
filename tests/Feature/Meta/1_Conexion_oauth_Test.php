<?php

namespace Tests\Feature\Meta;

use App\Models\OauthState;
use App\Models\Platform;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-conexion-clientes (10/12/2026) — CA8 y CA9 del plan: la conexión OAuth desde el sistema.
 *
 * Contrato que fija (plan §12, C1, C3 y C4):
 *   1. `GET api/integraciones/meta/connect` (sólo el dueño con `agentes_ia`) arma el `state` `<64>_<host>`, lo
 *      deja atado al conector `meta` en `oauth_states` y devuelve la URL del admin (`<relay>/conectar?state=…`).
 *      empresa-api NO conoce app_id, config_id ni secret: eso lo arma el admin.
 *   2. `GET /platform-connector/meta/callback?state&ticket` (web, pública) consume el state (un solo uso), canjea
 *      el ticket server-to-server contra el admin (`POST <admin>/api/inbound/meta/canje`, header
 *      `X-Admin-Api-Key`, body `{"ticket":T}`), guarda el token CIFRADO y auto-elige página, Instagram y cuenta
 *      publicitaria cuando son únicas. Responde HTML y nunca imprime el token.
 *   3. Con el interruptor `META_CONEXION_DISPONIBLE` apagado, la función no se ofrece (409 `no_disponible`).
 *
 * 🔴 Ningún test sale a Meta ni al admin: todo pasa por `fake_meta()` (Http::fake con comodín 599).
 *
 * @group meta
 */
class Conexion_oauth_Test extends MetaTestCase
{
    /** Ruta pública del callback del ERP (C3). */
    const RUTA_CALLBACK = '/platform-connector/meta/callback';

    /** Ticket de 64 alfanuméricos como el que entrega el admin (C2). */
    const TICKET = 'Tk0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUV012345';

    /**
     * Pide el `connect` como si lo hiciera la SPA contra la API del cliente (con su host).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_connect()
    {
        return $this->getJson('http://' . self::HOST . '/api/integraciones/meta/connect');
    }

    /**
     * Deja un conector sin conectar con un `state` vigente y devuelve el state.
     *
     * @return string
     */
    protected function state_vigente()
    {
        return OauthState::create_for_connector($this->conector_meta_sin_conectar());
    }

    /**
     * Fakea el camino feliz del callback: el admin entrega el token y Graph lista una sola página y una sola
     * cuenta publicitaria (para que se auto-elijan).
     *
     * @return void
     */
    protected function fakear_callback_feliz()
    {
        $this->fake_meta([
            self::ADMIN_URL . '/api/inbound/meta/canje' => Http::response($this->respuesta_de_canje(), 200),
            $this->patron_graph('me/accounts*')         => Http::response($this->pagina_unica(), 200),
            $this->patron_graph('me/adaccounts*')       => Http::response($this->cuenta_unica(), 200),
        ]);
    }

    /**
     * 🔴 CA8. El connect devuelve la URL del admin con el state `<64>_<host del request>`, y deja el state atado al
     * conector `meta` del dueño (creado con `Platform::firstOrCreate`). No sale ningún pedido: armar la URL es local.
     *
     * @group meta
     * @test
     */
    public function connect_arma_la_url_del_admin_con_state_y_host()
    {
        $this->fake_meta();

        $respuesta = $this->pedir_connect();

        $respuesta->assertStatus(200);

        $url = $respuesta->json('url');

        $this->assertMatchesRegularExpression(
            '#^' . preg_quote(self::RELAY_URL, '#') . '/conectar\?state=([A-Za-z0-9]{64})_' . preg_quote(self::HOST, '#') . '$#',
            (string) $url,
            'La URL tiene que ser <relay>/conectar?state=<64>_<host>. Vino: ' . $url
        );

        preg_match('#state=([A-Za-z0-9]{64})_#', $url, $coincidencia);
        $state = $coincidencia[1];

        $plataforma = Platform::where('slug', 'meta')->first();
        $this->assertNotNull($plataforma, 'El connect tiene que crear la plataforma `meta` si falta.');

        $conector = $this->conector_meta();
        $this->assertNotNull($conector, 'El connect tiene que dejar el conector `meta` del dueño.');

        $fila = OauthState::where('state', $state)->first();
        $this->assertNotNull($fila, 'El state tiene que quedar guardado SIN el sufijo del host.');
        $this->assertSame((int) $this->dueno->id, (int) $fila->user_id);
        $this->assertSame((int) $conector->id, (int) $fila->platform_connector_id);
        $this->assertNull($fila->used_at);

        // empresa-api no habla con Meta ni con el admin para armar la URL.
        Http::assertNothingSent();
    }

    /**
     * 🔴 CA8. Sin la clave que esta empresa le manda al admin no se puede canjear nada: 409 `sin_credencial_admin`.
     *
     * @group meta
     * @test
     */
    public function connect_sin_credencial_409()
    {
        $this->fake_meta();
        config(['services.admin_api.inbound_key' => null]);

        $respuesta = $this->pedir_connect();

        $respuesta->assertStatus(409);
        $respuesta->assertJsonPath('error', 'sin_credencial_admin');
        $this->assertNotEmpty($respuesta->json('message'), 'El 409 lleva un mensaje para el dueño ("Avisá a soporte").');
        $this->assertSame(0, OauthState::where('user_id', $this->dueno->id)->count(), 'No se deja un state sin poder canjear.');
    }

    /**
     * 🔴 CA8. Con el interruptor apagado (hasta que Meta apruebe la app) el connect responde 409 `no_disponible`.
     *
     * @group meta
     * @test
     */
    public function connect_no_disponible_409()
    {
        $this->fake_meta();
        config(['services.meta.disponible' => false]);

        $respuesta = $this->pedir_connect();

        $respuesta->assertStatus(409);
        $respuesta->assertJsonPath('error', 'no_disponible');
        $this->assertSame(0, OauthState::where('user_id', $this->dueno->id)->count());
    }

    /**
     * 🔴 CA8. Un empleado y un comercio sin `agentes_ia` no pueden conectar: 403 en las dos rutas del grupo.
     *
     * @group meta
     * @test
     */
    public function empleado_y_sin_extension_403()
    {
        $this->fake_meta();

        // Sin Agentes de IA: lo corta `check_extencion_empresa:agentes_ia`.
        $this->quitar_agentes_ia();
        $this->pedir_connect()->assertStatus(403);
        $this->getJson('api/integraciones/meta')->assertStatus(403);

        // Con la extensión pero un empleado: lo corta `solo_el_dueno_ia`.
        $this->otorgar_agentes_ia($this->dueno);
        $this->actuar_como_empleado();
        $this->pedir_connect()->assertStatus(403);
        $this->postJson('api/integraciones/meta/disconnect')->assertStatus(403);
    }

    /**
     * 🔴 CA9. El callback consume el state, canjea el ticket contra el admin con la clave saliente, guarda el token
     * CIFRADO y deja elegidos la página, el Instagram y la cuenta publicitaria (eran únicos). Responde HTML con
     * «Conexión exitosa» y sin el token.
     *
     * @group meta
     * @test
     */
    public function callback_canjea_el_ticket_y_guarda_el_token_cifrado()
    {
        $state = $this->state_vigente();
        $this->fakear_callback_feliz();

        $respuesta = $this->get(self::RUTA_CALLBACK . '?state=' . $state . '&ticket=' . self::TICKET);

        $respuesta->assertStatus(200);
        $respuesta->assertSee('Conexión exitosa', false);
        $this->assertStringNotContainsString(self::TOKEN, $respuesta->getContent(), 'La página nunca imprime el token.');

        // C4: el canje sale al admin con la clave saliente y el ticket, exactamente.
        Http::assertSent(function ($pedido) {
            return $pedido->method() === 'POST'
                && $pedido->url() === self::ADMIN_URL . '/api/inbound/meta/canje'
                && $pedido->header('X-Admin-Api-Key') === [self::CLAVE_SALIENTE]
                && $pedido->data() === ['ticket' => self::TICKET];
        });

        // Graph se consulta con el token en `Authorization: Bearer`, nunca en la URL.
        $pedido_paginas = $this->pedido_a('GET', 'me/accounts');
        $this->assertNotNull($pedido_paginas, 'Tiene que listar las páginas del negocio.');
        $this->assertSame(self::TOKEN, $this->bearer_de($pedido_paginas));
        $this->assertStringNotContainsString(self::TOKEN, $pedido_paginas->url());
        $this->assertNotNull($this->pedido_a('GET', 'me/adaccounts'), 'Tiene que listar las cuentas publicitarias.');

        $conector = $this->conector_meta();

        $this->assertSame('conectado', $conector->status);
        $this->assertSame(self::TOKEN, $conector->access_token);
        $this->assertSame(self::META_USER_ID, (string) $conector->platform_user_id);

        // El token está cifrado en la columna cruda.
        $cruda = $this->fila_cruda_del_conector($conector->id);
        $this->assertNotSame(self::TOKEN, $cruda->access_token);
        $this->assertStringNotContainsString(self::TOKEN, (string) $cruda->access_token);

        $extra = $conector->extra_config;
        $this->assertSame('SYSTEM_USER', $extra['tipo_token']);
        $this->assertSame('101', (string) $extra['pagina_id']);
        $this->assertSame('201', (string) $extra['instagram_id']);
        $this->assertSame('act_301', (string) $extra['cuenta_publicitaria_id']);

        $this->assertNotNull(OauthState::where('state', $state)->first()->used_at, 'El state se consume.');
    }

    /**
     * 🔴 CA9. Un state ya usado, o vencido, no canjea nada: 400 HTML y ni un pedido al admin.
     *
     * @group meta
     * @test
     */
    public function state_reusado_no_canjea()
    {
        $this->fakear_callback_feliz();

        // El mismo state dos veces: la segunda es un replay.
        $state = $this->state_vigente();
        $this->get(self::RUTA_CALLBACK . '?state=' . $state . '&ticket=' . self::TICKET)->assertStatus(200);

        // De acá en más no puede salir ni un pedido más: se cuentan los que ya salieron en la primera vuelta.
        $salidos = count(Http::recorded()->all());

        $this->get(self::RUTA_CALLBACK . '?state=' . $state . '&ticket=' . self::TICKET)->assertStatus(400);
        $this->assertCount($salidos, Http::recorded()->all(), 'Un state reusado no canjea ni consulta nada.');

        // Un state vencido (más de 15 minutos).
        $vencido = OauthState::create_for_connector($this->conector_meta());
        OauthState::where('state', $vencido)->update(['expires_at' => now()->subMinute()]);

        $this->get(self::RUTA_CALLBACK . '?state=' . $vencido . '&ticket=' . self::TICKET)->assertStatus(400);
        $this->assertCount($salidos, Http::recorded()->all(), 'Un state vencido no canjea ni consulta nada.');

        // Un state inventado.
        $this->get(self::RUTA_CALLBACK . '?state=' . str_repeat('x', 64) . '&ticket=' . self::TICKET)->assertStatus(400);
        $this->assertCount($salidos, Http::recorded()->all(), 'Un state inventado no canjea ni consulta nada.');
    }

    /**
     * 🔴 CA9. Si el dueño cancela en Meta (`error=access_denied`) la página dice «Cancelaste la conexión», el state
     * se consume y el conector queda como estaba, sin pedidos.
     *
     * @group meta
     * @test
     */
    public function access_denied_no_cambia_nada()
    {
        $state = $this->state_vigente();
        $this->fake_meta();

        $respuesta = $this->get(self::RUTA_CALLBACK . '?state=' . $state . '&error=access_denied');

        $respuesta->assertStatus(200);
        $respuesta->assertSee('Cancelaste la conexión', false);

        $conector = $this->conector_meta();
        $this->assertSame('sin_conectar', $conector->status);
        $this->assertNull($conector->access_token);
        $this->assertNotNull(OauthState::where('state', $state)->first()->used_at, 'El state se consume igual.');
        Http::assertNothingSent();
    }

    /**
     * 🔴 CA9. Si el admin ya no tiene el ticket (404 `ticket_invalido_o_vencido`: venció o ya se canjeó), el dueño
     * ve «El enlace venció, volvé a conectar» (400) y el conector no cambia.
     *
     * @group meta
     * @test
     */
    public function ticket_vencido_en_admin()
    {
        $state = $this->state_vigente();
        $this->fake_meta([
            self::ADMIN_URL . '/api/inbound/meta/canje' => Http::response(['error' => 'ticket_invalido_o_vencido'], 404),
        ]);

        $respuesta = $this->get(self::RUTA_CALLBACK . '?state=' . $state . '&ticket=' . self::TICKET);

        $respuesta->assertStatus(400);
        $respuesta->assertSee('El enlace venció, volvé a conectar', false);

        $conector = $this->conector_meta();
        $this->assertSame('sin_conectar', $conector->status);
        $this->assertNull($conector->access_token);
        $this->assertSame([], $this->pedidos_a_graph(), 'Sin token no se le pregunta nada a Graph.');
    }

    /**
     * Configuración nueva (plan §12): los valores por defecto del bloque `meta` de `config/services.php`, leídos
     * del archivo (no del config del test, que los pisa). La función arranca APAGADA y apuntando al admin real.
     *
     * @group meta
     * @test
     */
    public function configuracion_por_defecto()
    {
        $servicios = include base_path('config/services.php');

        $this->assertArrayHasKey('meta', $servicios, 'Falta el bloque `meta` en config/services.php.');

        $meta = $servicios['meta'];

        $this->assertFalse($meta['disponible'], 'META_CONEXION_DISPONIBLE arranca apagado hasta que Meta apruebe la app.');
        $this->assertSame('https://api-admin.comerciocity.com/api/meta', $meta['relay_url']);
        $this->assertSame('https://api-admin.comerciocity.com', $meta['admin_url']);
        $this->assertSame('v24.0', $meta['graph_version']);
        $this->assertSame(20, $meta['timeout']);

        // .env.example documenta las variables nuevas (sin valores reales).
        $ejemplo = (string) file_get_contents(base_path('.env.example'));
        foreach (['META_CONEXION_DISPONIBLE', 'META_OAUTH_RELAY_URL', 'META_ADMIN_URL', 'META_GRAPH_VERSION'] as $variable) {
            $this->assertStringContainsString($variable, $ejemplo, $variable . ' tiene que figurar en .env.example.');
        }
    }
}
