<?php

namespace Tests\Feature\Meta;

use App\Models\AiMessageAction;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeMeta;
use App\Services\Meta\AutorizacionDeGastoMeta;
use App\Services\Meta\MetaGraphClient;
use App\Services\Meta\MetaOperacionNoPermitidaException;
use App\Services\Meta\MetaReglasDeEscritura;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E1 — CA1, CA2 y CA3 del plan: la lista blanca PRECISA de
 * escrituras de `MetaGraphClient` y la autorización de gasto.
 *
 * Contrato que fija (plan E1.2 D1-D3, con las enmiendas del 14/12):
 *   - Interruptor propio `services.meta.anuncios_disponibles` (env `META_ANUNCIOS_DISPONIBLE`), APAGADO (`false`)
 *     por defecto. Apagado: el agente tiene sólo las 4 herramientas de hoy y el cliente rechaza TODA ruta de
 *     anuncios aunque calce con la regla (los tests 1 a 9 siguen verdes sin prenderlo).
 *   - Clase pura `App\Services\Meta\MetaReglasDeEscritura` (decide si una escritura puede salir) y value object
 *     `App\Services\Meta\AutorizacionDeGastoMeta`.
 *   - Reglas (prendido, sin autorización), todas con rechazo SIN pedido (`MetaOperacionNoPermitidaException`):
 *       act_N/campaigns      status=PAUSED; spend_cap entero > 0; objective OUTCOME_SALES|OUTCOME_ENGAGEMENT;
 *                            special_ad_categories presente; is_adset_budget_sharing_enabled presente (enmienda 2);
 *                            sin daily_budget ni lifetime_budget; sólo las claves name, objective, status,
 *                            special_ad_categories, spend_cap, buying_type, is_adset_budget_sharing_enabled,
 *                            start_time, stop_time.
 *       act_N/adsets         status=PAUSED y daily_budget entero > 0 (o lifetime_budget + end_time).
 *       act_N/ads            status=PAUSED y creative con creative_id.
 *       act_N/adcreatives    sin status.
 *       act_N/advideos       sólo file_url (https) y name.
 *       act_N/customaudiences subtype ausente (interacción, enmienda 8) o CUSTOM|ENGAGEMENT.
 *       N/users              schema ⊆ {EMAIL, PHONE} y cada valor de data es hex de 64 (SHA-256).
 *       N (editar objeto)    name, targeting, creative libres y status sólo PAUSED; el resto exige autorización.
 *     DELETE sigue siendo sólo `me/permissions`. Cualquier otra ruta: rechazo.
 *   - `AutorizacionDeGastoMeta` NO se construye con `new` (constructor privado): su único camino público es
 *     `AutorizacionDeGastoMeta::desde_tarjeta($accion)`, que exige tipo `gasto_meta`, estado guardado `en_curso`
 *     y que la tarjeta sea del dueño; lleva la lista cerrada `datos['operaciones'] = [{objeto_id, campo, valor}]`.
 *     `MetaGraphClient::con_autorizacion($autorizacion)` devuelve un CLON que deja pasar en `<id>` exactamente
 *     esas claves con esos valores para ese id, y nada más; el cliente original no cambia.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Lista_blanca_de_anuncios_Test extends MetaTestCase
{
    /**
     * Una campaña válida (en pausa, con tope y sin presupuesto): la base de los casos que rompen UNA regla.
     *
     * @param  array  $cambios  Claves a pisar (un valor `null` saca la clave).
     * @return array
     */
    protected function campana_valida(array $cambios = [])
    {
        $datos = array_merge([
            'name'                            => 'Ferretería X | Embudo',
            'objective'                       => 'OUTCOME_ENGAGEMENT',
            'status'                          => 'PAUSED',
            'special_ad_categories'           => [],
            'spend_cap'                       => 30000000,
            'buying_type'                     => 'AUCTION',
            'is_adset_budget_sharing_enabled' => false,
        ], $cambios);

        return array_filter($datos, function ($valor) {
            return !is_null($valor);
        });
    }

    /**
     * Un conjunto válido (en pausa, con presupuesto diario).
     *
     * @param  array  $cambios  Claves a pisar (un valor `null` saca la clave).
     * @return array
     */
    protected function conjunto_valido(array $cambios = [])
    {
        $datos = array_merge([
            'name'              => 'Ferretería X | Embudo | 1 Frío',
            'campaign_id'       => '5101',
            'status'            => 'PAUSED',
            'daily_budget'      => 800000,
            'billing_event'     => 'IMPRESSIONS',
            'optimization_goal' => 'CONVERSATIONS',
            'destination_type'  => 'WHATSAPP',
            'promoted_object'   => ['page_id' => '101'],
            'targeting'         => ['geo_locations' => ['countries' => ['AR']]],
        ], $cambios);

        return array_filter($datos, function ($valor) {
            return !is_null($valor);
        });
    }

    /**
     * Las 64 letras hex de un SHA-256 de mentira (la regla sólo mira la forma).
     *
     * @param  string  $semilla
     * @return string
     */
    protected function hash_de_prueba($semilla)
    {
        return hash('sha256', $semilla);
    }

    /**
     * Intenta una escritura y afirma que el cliente la CORTA antes de mandar nada.
     *
     * @param  \App\Services\Meta\MetaGraphClient  $cliente
     * @param  string  $metodo  post | delete.
     * @param  string  $ruta
     * @param  array  $datos
     * @param  string  $porque  Qué regla tiene que cortarla (va en el mensaje del fallo).
     * @return void
     */
    protected function assertCortada($cliente, $metodo, $ruta, array $datos, $porque)
    {
        try {

            $cliente->{$metodo}($ruta, $datos);

        } catch (MetaOperacionNoPermitidaException $e) {

            $this->assertTrue(true);

            return;
        }

        $this->fail('Tenía que lanzar MetaOperacionNoPermitidaException (' . $porque . '): ' . strtoupper($metodo) . ' ' . $ruta . ' ' . json_encode($datos));
    }

    /**
     * 🔴 CA1. El interruptor nace APAGADO; apagado, el agente tiene exactamente las 4 herramientas de hoy, las
     * clases nuevas existen y el cliente rechaza una campaña perfectamente válida sin mandar nada.
     *
     * @group meta
     * @test
     */
    public function apagado_igual_que_hoy()
    {
        $this->assertSame(
            false,
            config('services.meta.anuncios_disponibles'),
            'services.meta.anuncios_disponibles (env META_ANUNCIOS_DISPONIBLE) tiene que existir y valer false por defecto.'
        );

        $this->assertTrue(class_exists(MetaReglasDeEscritura::class), 'Falta la clase pura MetaReglasDeEscritura.');
        $this->assertTrue(class_exists(AutorizacionDeGastoMeta::class), 'Falta el value object AutorizacionDeGastoMeta.');

        // Las herramientas: sólo las 4 de hoy.
        $this->assertSame(self::HERRAMIENTAS, HerramientasDeMeta::nombres());

        $this->conector_meta_conectado();
        $this->fake_meta();

        $ofrecidas = $this->nombres_de_herramientas($this->turno_del_agente());

        $this->assertSame(self::HERRAMIENTAS, array_slice($ofrecidas, -4));

        foreach ($this->herramientas_de_anuncios() as $nombre) {
            $this->assertNotContains($nombre, $ofrecidas, $nombre . ' no se ofrece con el interruptor de anuncios apagado.');
        }

        // El cliente: ni siquiera una campaña impecable sale.
        $cliente = new MetaGraphClient(self::TOKEN);

        $this->assertCortada($cliente, 'post', 'act_301/campaigns', $this->campana_valida(), 'interruptor apagado');
        $this->assertCortada($cliente, 'post', 'act_301/adsets', $this->conjunto_valido(), 'interruptor apagado');
        $this->assertCortada($cliente, 'post', '123456', ['status' => 'PAUSED'], 'interruptor apagado');

        Http::assertNothingSent();
    }

    /**
     * 🔴 CA2. Con el interruptor prendido y SIN autorización, cada una de estas escrituras se corta sin que salga
     * ningún pedido: una por regla del plan (y de las enmiendas).
     *
     * @group meta
     * @test
     */
    public function rechazos_sin_pedido()
    {
        $this->prender_anuncios();
        $this->fake_meta();

        $cliente = new MetaGraphClient(self::TOKEN);

        $casos = [
            // Campañas.
            ['act_301/campaigns', $this->campana_valida(['status' => null]), 'campaña sin status'],
            ['act_301/campaigns', $this->campana_valida(['status' => 'ACTIVE']), 'campaña ACTIVE'],
            ['act_301/campaigns', $this->campana_valida(['spend_cap' => null]), 'campaña sin spend_cap'],
            ['act_301/campaigns', $this->campana_valida(['spend_cap' => 0]), 'campaña con spend_cap 0'],
            ['act_301/campaigns', $this->campana_valida(['spend_cap' => -5]), 'campaña con spend_cap negativo'],
            ['act_301/campaigns', $this->campana_valida(['daily_budget' => 1000000]), 'campaña con daily_budget'],
            ['act_301/campaigns', $this->campana_valida(['lifetime_budget' => 1000000]), 'campaña con lifetime_budget'],
            ['act_301/campaigns', $this->campana_valida(['objective' => 'OUTCOME_LEADS']), 'objetivo OUTCOME_LEADS'],
            ['act_301/campaigns', $this->campana_valida(['special_ad_categories' => null]), 'campaña sin special_ad_categories'],
            ['act_301/campaigns', $this->campana_valida(['is_adset_budget_sharing_enabled' => null]), 'campaña sin is_adset_budget_sharing_enabled (enmienda 2)'],
            ['act_301/campaigns', $this->campana_valida(['bid_strategy' => 'LOWEST_COST_WITHOUT_CAP']), 'clave fuera de la lista de la campaña'],
            ['act_301/campaigns/extra', $this->campana_valida(), 'ruta con un tramo de más'],
            ['/act_301/campaigns/../act_302/campaigns', $this->campana_valida(), 'ruta con ..'],

            // Conjuntos.
            ['act_301/adsets', $this->conjunto_valido(['status' => null]), 'conjunto sin status'],
            ['act_301/adsets', $this->conjunto_valido(['status' => 'ACTIVE']), 'conjunto ACTIVE'],
            ['act_301/adsets', $this->conjunto_valido(['daily_budget' => null]), 'conjunto sin presupuesto'],
            ['act_301/adsets', $this->conjunto_valido(['daily_budget' => 0]), 'conjunto con presupuesto 0'],
            ['act_301/adsets', $this->conjunto_valido(['daily_budget' => null, 'lifetime_budget' => 5000000]), 'lifetime_budget sin end_time'],

            // Anuncios y creativos.
            ['act_301/ads', ['name' => 'Anuncio', 'adset_id' => '5201', 'creative' => ['creative_id' => '5401']], 'anuncio sin status'],
            ['act_301/ads', ['name' => 'Anuncio', 'adset_id' => '5201', 'creative' => ['creative_id' => '5401'], 'status' => 'ACTIVE'], 'anuncio ACTIVE'],
            ['act_301/ads', ['name' => 'Anuncio', 'adset_id' => '5201', 'status' => 'PAUSED'], 'anuncio sin creative'],
            ['act_301/ads', ['name' => 'Anuncio', 'adset_id' => '5201', 'status' => 'PAUSED', 'creative' => ['name' => 'inline']], 'anuncio con creative sin creative_id'],
            ['act_301/adcreatives', ['name' => 'Creativo', 'status' => 'ACTIVE', 'object_story_id' => '101_9'], 'creativo con status'],

            // Videos.
            ['act_301/advideos', ['file_url' => 'http://cdn.ejemplo.test/v.mp4', 'name' => 'Video'], 'file_url sin https'],
            ['act_301/advideos', ['file_url' => 'https://cdn.ejemplo.test/v.mp4', 'name' => 'Video', 'source' => 'x'], 'clave de más en advideos'],
            ['act_301/advideos', ['name' => 'Video'], 'advideos sin file_url'],

            // Públicos.
            ['act_301/customaudiences', ['name' => 'Web', 'subtype' => 'WEBSITE', 'rule' => []], 'subtype WEBSITE (llega con E2)'],
            ['act_301/customaudiences', ['name' => 'Parecido', 'subtype' => 'LOOKALIKE'], 'subtype LOOKALIKE'],

            // Editar un objeto por id.
            ['123456', ['status' => 'ACTIVE'], 'activar por id'],
            ['123456', ['daily_budget' => 99999], 'presupuesto por id'],
            ['123456', ['lifetime_budget' => 99999], 'presupuesto de por vida por id'],
            ['123456', ['spend_cap' => 99999], 'tope por id'],
            ['123456', ['end_time' => '2027-01-31T23:59:59-0300'], 'fecha de fin por id'],
            ['123456', ['bid_amount' => 500], 'puja por id'],
            ['123456', ['name' => 'Nombre', 'status' => 'ACTIVE'], 'un nombre permitido NO tapa un status ACTIVE'],
            ['123456/adsets', ['name' => 'x'], 'subruta de un id'],

            // Rutas que no existen en la lista.
            ['act_301/foo', ['name' => 'x'], 'ruta desconocida'],
            ['act_301/adrules_library', ['name' => 'x'], 'reglas automáticas de Meta'],
            ['act_301/adimages', ['name' => 'x'], 'imágenes (no está en la lista de E1)'],

            // Datos de clientes: sólo cifrados.
            ['999/users', ['payload' => ['schema' => ['EMAIL'], 'data' => [['juan@mail.com']]]], 'email en claro'],
            ['999/users', ['payload' => ['schema' => ['EMAIL', 'PHONE'], 'data' => [[$this->hash_de_prueba('a'), '5493444123456']]]], 'teléfono en claro'],
            ['999/users', ['payload' => ['schema' => ['FN'], 'data' => [[$this->hash_de_prueba('a')]]]], 'schema FN (fuera de EMAIL y PHONE)'],
            ['999/users', ['payload' => ['schema' => ['EMAIL'], 'data' => [[strtoupper($this->hash_de_prueba('a')) . 'ab']]]], 'hash de largo incorrecto'],
        ];

        foreach ($casos as $caso) {
            $this->assertCortada($cliente, 'post', $caso[0], $caso[1], $caso[2]);
        }

        // DELETE: sólo me/permissions.
        $this->assertCortada($cliente, 'delete', '123456', [], 'DELETE de un objeto');
        $this->assertCortada($cliente, 'delete', 'act_301/campaigns', [], 'DELETE de campañas');

        Http::assertNothingSent();
    }

    /**
     * 🔴 CA2. Y lo que sí se puede (siempre en pausa) sale y queda en `escrituras_a_graph()`: la lista blanca no es
     * un «no» a todo. Incluye el público de interacción SIN `subtype` (enmienda 8) y el DELETE de desconectar.
     *
     * @group meta
     * @test
     */
    public function permitidas_en_pausa()
    {
        $this->prender_anuncios();
        $this->fake_meta([
            $this->patron_graph('act_301/campaigns')       => Http::response(['id' => '5101'], 200),
            $this->patron_graph('act_301/adsets')          => Http::response(['id' => '5201'], 200),
            $this->patron_graph('act_301/ads')             => Http::response(['id' => '5301'], 200),
            $this->patron_graph('act_301/adcreatives')     => Http::response(['id' => '5401'], 200),
            $this->patron_graph('act_301/advideos')        => Http::response(['id' => '5601'], 200),
            $this->patron_graph('act_301/customaudiences') => Http::response(['id' => '5501'], 200),
            $this->patron_graph('123456')                  => Http::response(['success' => true], 200),
            $this->patron_graph('999/users')               => Http::response(['num_received' => 1], 200),
            $this->patron_graph('me/permissions*')         => Http::response(['success' => true], 200),
        ]);

        $cliente = new MetaGraphClient(self::TOKEN);

        $cliente->post('act_301/campaigns', $this->campana_valida());
        $cliente->post('act_301/campaigns', $this->campana_valida(['start_time' => '2026-12-20T00:00:00-0300', 'stop_time' => '2027-01-20T00:00:00-0300']));
        $cliente->post('act_301/adsets', $this->conjunto_valido());
        $cliente->post('act_301/adsets', $this->conjunto_valido(['daily_budget' => null, 'lifetime_budget' => 5000000, 'end_time' => '2027-01-20T00:00:00-0300']));
        $cliente->post('act_301/ads', ['name' => 'Anuncio', 'adset_id' => '5201', 'creative' => ['creative_id' => '5401'], 'status' => 'PAUSED']);
        $cliente->post('act_301/adcreatives', ['name' => 'Creativo', 'object_story_id' => '101_9']);
        $cliente->post('act_301/advideos', ['file_url' => 'https://cdn.ejemplo.test/v.mp4', 'name' => 'Video']);
        $cliente->post('act_301/customaudiences', ['name' => 'Interacción', 'rule' => ['inclusions' => ['operator' => 'or', 'rules' => []]]]);
        $cliente->post('act_301/customaudiences', ['name' => 'Video', 'subtype' => 'ENGAGEMENT', 'rule' => [['object_id' => '7001', 'event_name' => 'video_view_50_percent']]]);
        $cliente->post('act_301/customaudiences', ['name' => 'Clientes', 'subtype' => 'CUSTOM', 'customer_file_source' => 'USER_PROVIDED_ONLY']);
        $cliente->post('123456', ['status' => 'PAUSED']);
        $cliente->post('123456', ['name' => 'Nombre nuevo']);
        $cliente->post('123456', ['name' => 'Nombre', 'targeting' => ['geo_locations' => ['countries' => ['AR']]], 'status' => 'PAUSED']);
        $cliente->post('123456', ['creative' => ['creative_id' => '5402']]);
        $cliente->post('999/users', [
            'payload' => ['schema' => ['EMAIL', 'PHONE'], 'data' => [[$this->hash_de_prueba('juan@mail.com'), $this->hash_de_prueba('5493444123456')]]],
            'session' => ['session_id' => 123456789, 'batch_seq' => 1, 'last_batch_flag' => true],
        ]);
        $cliente->delete('me/permissions', []);

        $this->assertCount(16, $this->escrituras_a_graph(), 'Las dieciséis escrituras permitidas tienen que salir.');

        // Lo que salió, tal cual (nada se reescribe en el camino).
        $this->assertSame('PAUSED', $this->cuerpos_de('POST', 'act_301/campaigns')[0]['status']);
        $this->assertSame(30000000, $this->cuerpos_de('POST', 'act_301/campaigns')[0]['spend_cap']);
        $interaccion = $this->cuerpos_de('POST', 'act_301/customaudiences')[0];
        $this->assertArrayNotHasKey('subtype', $interaccion, 'El público de interacción no lleva subtype (enmienda 8).');
    }

    /**
     * 🔴 CA3. `AutorizacionDeGastoMeta` no se puede construir con `new` (constructor privado) y su único camino
     * público es `desde_tarjeta()`; ese camino lanza con una tarjeta `propuesta`, `confirmada`, de otro tipo o de
     * otro dueño. Con una tarjeta `en_curso` de `{123456, status, ACTIVE}` el cliente deja salir EXACTAMENTE ese
     * POST: ni otro campo de ese id ni ese campo de otro id, y el cliente original sigue sin poder.
     *
     * @group meta
     * @test
     */
    public function autorizacion_solo_desde_tarjeta_en_curso()
    {
        $this->prender_anuncios();
        $this->fake_meta([
            $this->patron_graph('123456') => Http::response(['success' => true], 200),
        ]);

        // Por reflexión: sin constructor público y con un único método estático público.
        $clase = new \ReflectionClass(AutorizacionDeGastoMeta::class);
        $constructor = $clase->getConstructor();

        $this->assertNotNull($constructor, 'El constructor tiene que existir y ser privado.');
        $this->assertTrue($constructor->isPrivate(), 'No hay otro constructor público: la autorización sólo sale de una tarjeta.');

        $fabricas = [];
        foreach ($clase->getMethods(\ReflectionMethod::IS_PUBLIC) as $metodo) {
            if ($metodo->isStatic()) {
                $fabricas[] = $metodo->getName();
            }
        }
        $this->assertSame(['desde_tarjeta'], $fabricas, 'El único constructor estático público es desde_tarjeta().');

        $turno = $this->turno_del_agente();
        $operaciones = [['objeto_id' => '123456', 'campo' => 'status', 'valor' => 'ACTIVE']];
        $otro_dueno = User::create([
            'name' => 'Otro comercio', 'email' => 'meta-otro-' . uniqid() . '@test.local', 'password' => Hash::make('secret'),
        ]);

        // Las tarjetas que NO sirven.
        $invalidas = [
            'propuesta (todavía no la confirmó nadie)' => $this->tarjeta_de_gasto_reservada($turno, $operaciones, ['estado' => AiMessageAction::ESTADO_PROPUESTA]),
            'confirmada (ya se ejecutó)'              => $this->tarjeta_de_gasto_reservada($turno, $operaciones, ['estado' => AiMessageAction::ESTADO_CONFIRMADA]),
            'cancelada'                               => $this->tarjeta_de_gasto_reservada($turno, $operaciones, ['estado' => AiMessageAction::ESTADO_CANCELADA]),
            'de otro tipo (publicacion_meta)'         => $this->tarjeta_de_gasto_reservada($turno, $operaciones, ['tipo' => AiMessageAction::TIPO_PUBLICACION_META]),
            'de otro dueño'                           => $this->tarjeta_de_gasto_reservada($turno, $operaciones, ['user_id' => $otro_dueno->id]),
        ];

        foreach ($invalidas as $motivo => $tarjeta) {
            try {

                AutorizacionDeGastoMeta::desde_tarjeta($tarjeta);

            } catch (\Exception $e) {

                $this->assertTrue(true);

                continue;
            }

            $this->fail('desde_tarjeta() tenía que lanzar con una tarjeta ' . $motivo . '.');
        }

        // La tarjeta buena: en_curso, tipo gasto_meta, del dueño.
        $buena = $this->tarjeta_de_gasto_reservada($turno, $operaciones);
        $autorizacion = AutorizacionDeGastoMeta::desde_tarjeta($buena);

        $original = new MetaGraphClient(self::TOKEN);
        $autorizado = $original->con_autorizacion($autorizacion);

        $this->assertNotSame($original, $autorizado, 'con_autorizacion() devuelve un clon: el cliente original no cambia.');

        // Lo autorizado sale...
        $autorizado->post('123456', ['status' => 'ACTIVE']);
        $this->assertSame(['status' => 'ACTIVE'], $this->cuerpos_de('POST', '123456')[0]);

        // ...y nada más.
        $this->assertCortada($autorizado, 'post', '123456', ['daily_budget' => 5000], 'otro campo del mismo id');
        $this->assertCortada($autorizado, 'post', '123456', ['spend_cap' => 5000], 'otro campo del mismo id');
        $this->assertCortada($autorizado, 'post', '789', ['status' => 'ACTIVE'], 'el mismo campo en otro id');
        $this->assertCortada($autorizado, 'post', '123456', ['status' => 'ACTIVE', 'daily_budget' => 5000], 'lo autorizado más un campo extra');
        $this->assertCortada($autorizado, 'post', 'act_301/campaigns', $this->campana_valida(['status' => 'ACTIVE']), 'crear ACTIVE no está autorizado por una activación');

        // El cliente sin autorización sigue sin poder activar.
        $this->assertCortada($original, 'post', '123456', ['status' => 'ACTIVE'], 'el original no se contagia de la autorización');

        $this->assertCount(1, $this->escrituras_a_graph(), 'Sólo salió la escritura autorizada.');
    }

    /**
     * 🔴 CA3. Una autorización con un valor de presupuesto autoriza ESE valor y no otro (subir el presupuesto a
     * 1.000.000 no deja mandar 9.000.000).
     *
     * @group meta
     * @test
     */
    public function la_autorizacion_fija_el_valor()
    {
        $this->prender_anuncios();
        $this->fake_meta([
            $this->patron_graph('5201') => Http::response(['success' => true], 200),
        ]);

        $turno = $this->turno_del_agente();
        $tarjeta = $this->tarjeta_de_gasto_reservada($turno, [['objeto_id' => '5201', 'campo' => 'daily_budget', 'valor' => 1000000]]);

        $cliente = (new MetaGraphClient(self::TOKEN))->con_autorizacion(AutorizacionDeGastoMeta::desde_tarjeta($tarjeta));

        $this->assertCortada($cliente, 'post', '5201', ['daily_budget' => 9000000], 'otro valor del mismo campo');

        $cliente->post('5201', ['daily_budget' => 1000000]);

        $this->assertSame(1000000, $this->cuerpos_de('POST', '5201')[0]['daily_budget']);
        $this->assertCount(1, $this->escrituras_a_graph());
    }
}
