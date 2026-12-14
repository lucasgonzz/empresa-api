<?php

namespace Tests\Feature\Meta;

use App\Http\Controllers\Helpers\asistente_ia\AvisosDelAsistenteHelper;
use App\Models\AiAvisoDelAsistente;
use App\Models\AiMessage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E1 — CA12 y CA13 del plan (D12): la pausa automática con aviso.
 *
 * Contrato que fija:
 *   - Comando `meta:vigilar-campanas`, cada hora (`0 * * * *`), que sólo hace algo si el interruptor de anuncios está
 *     prendido y hay algún objeto ACTIVE en `meta_objetos_publicitarios`; mira SÓLO objetos de ese registro.
 *   - Lecturas: por cada anuncio ACTIVE del registro `GET <ad_id>?fields=effective_status,ad_review_feedback,…`; los
 *     insights con `GET act_301/insights` a `level=adset` con `time_increment=1` (filas diarias con `date_start`; un
 *     solo pedido cubre los 14 días de referencia y los 3 últimos) y a `level=campaign` (el gasto acumulado de la
 *     campaña, en pesos).
 *   - R1: anuncio con `effective_status` DISAPPROVED → `POST <ad> {status: PAUSED}` y aviso con el motivo de
 *     `ad_review_feedback`.
 *   - R2: conjunto con referencia (≥ 5 resultados en los 14 días anteriores a los últimos 3): se pausa si el costo
 *     por resultado de los 3 días es MAYOR a 2,5 veces el de referencia; sin referencia, si el gasto de los 3 días
 *     es ≥ 3 veces el presupuesto diario con 0 resultados.
 *   - R3: campaña con gasto ≥ 90 % de su `spend_cap`: sólo aviso (Meta frena sola en el tope).
 *   - Cada pausa marca `pausado_automaticamente_at` y `motivo_pausa` en el registro, deja un `AiAvisoDelAsistente`
 *     de tipo `AiAvisoDelAsistente::TIPO_META_PAUSA` ('meta_pausa'), UNO por objeto por día, y un mensaje del
 *     asistente en la conversación del dueño. Pausar no necesita autorización; NUNCA se manda ACTIVE.
 *   - El aviso viaja por el canal de siempre: `GET admin-sync/asistente/avisos-pendientes` (con `tipo`, `texto`) y
 *     `POST admin-sync/asistente/avisos/avisado` lo sella, sin cambiar la forma del contrato.
 *
 * Fechas de la escena: hoy es el jueves 17/12/2026; las filas «recientes» van el 15 y el 16 y las de referencia entre
 * el 5 y el 10 de diciembre (adentro de la ventana correcta sea cual sea la forma de contar «los últimos 3 días»).
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Pausa_automatica_Test extends MetaTestCase
{
    /** La base del SPA que anuncia el admin en estos tests. */
    const SPA_URL = 'https://ferreteria-meta.comerciocity.com';

    /**
     * Una fila diaria de insights de un conjunto.
     *
     * @param  string  $conjunto_id
     * @param  string  $fecha  AAAA-MM-DD.
     * @param  float  $gasto  En pesos.
     * @param  int  $resultados  Conversaciones iniciadas.
     * @return array
     */
    protected function dia($conjunto_id, $fecha, $gasto, $resultados)
    {
        return $this->fila_de_insights([
            'adset_id'   => (string) $conjunto_id,
            'adset_name' => 'Conjunto ' . $conjunto_id,
            'date_start' => $fecha,
            'date_stop'  => $fecha,
            'spend'      => number_format($gasto, 2, '.', ''),
            'actions'    => $resultados > 0 ? $this->conversaciones($resultados) : [],
        ]);
    }

    /**
     * La escena: dueño con anuncios, el embudo registrado y ACTIVE, y Meta devolviendo lo que se le pase.
     *
     * @param  array  $filas  `[level => [fila, …]]` de insights (por referencia: el test puede cambiarlas).
     * @param  array  $campos_por_id  Lo que Meta devuelve hoy de cada objeto (`effective_status`…).
     * @return void
     */
    protected function escena_activa(array &$filas, array $campos_por_id = [])
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('ACTIVE');

        $activos = [
            self::CAMPANA_ID              => ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
            self::CONJUNTO_FRIO_ID        => ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
            self::CONJUNTO_REMARKETING_ID => ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
            self::ANUNCIO_FRIO_ID         => ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
            self::ANUNCIO_REMARKETING_ID  => ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
        ];

        foreach ($campos_por_id as $id => $campos) {
            $activos[$id] = array_merge($activos[$id], $campos);
        }

        $this->fake_meta($this->stubs_de_anuncios(array_merge($this->stubs_del_embudo_en_meta($activos), [
            $this->patron_graph('act_301/insights*') => $this->insights_por_nivel($filas),
        ])));
    }

    /**
     * Corre el comando de vigilancia y afirma que termina bien.
     *
     * @return void
     */
    protected function vigilar()
    {
        $this->artisan('meta:vigilar-campanas')->assertExitCode(0);
    }

    /**
     * Afirma que nada de lo que salió a Graph activa ni toca plata: sólo pausas.
     *
     * @return void
     */
    protected function assertSoloPausas()
    {
        foreach ($this->escrituras_con_ruta() as $escritura) {

            $this->assertSame(['status' => 'PAUSED'], $escritura['datos'], 'La vigilancia sólo pausa: ' . $escritura['ruta'] . ' ' . json_encode($escritura['datos']));
            $this->assertSame(self::TOKEN, $this->bearer_de($this->pedido_a('POST', $escritura['ruta'])));
        }
    }

    /**
     * Los avisos de pausa del dueño.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function avisos_de_pausa()
    {
        return AiAvisoDelAsistente::where('owner_id', $this->dueno->id)->where('tipo', 'meta_pausa')->orderBy('id')->get();
    }

    /**
     * El conjunto 1 Frío con un presupuesto diario de ARS 10.000 (la escena de CA12).
     *
     * @return void
     */
    protected function presupuesto_diario_de_10000()
    {
        DB::table('meta_objetos_publicitarios')
            ->where('owner_id', $this->dueno->id)
            ->where('meta_id', self::CONJUNTO_FRIO_ID)
            ->update(['presupuesto_diario' => 1000000]);
    }

    /**
     * 🔴 D12. El comando existe, entra por el Kernel cada hora y su constante de aviso es la del contrato.
     *
     * @group meta
     * @test
     */
    public function programado_cada_hora()
    {
        $this->assertSame('meta_pausa', AiAvisoDelAsistente::TIPO_META_PAUSA);

        $eventos = array_values(array_filter(app(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'meta:vigilar-campanas') !== false;
        }));

        $this->assertCount(1, $eventos, 'meta:vigilar-campanas tiene que estar en el scheduler.');
        $this->assertSame('0 * * * *', $eventos[0]->expression);
    }

    /**
     * 🔴 D12. Sin el interruptor prendido, o sin ningún objeto ACTIVE en el registro, el comando no llama a Meta.
     *
     * @group meta
     * @test
     */
    public function sin_interruptor_o_sin_activos_no_llama_a_meta()
    {
        $filas = ['adset' => [$this->dia(self::CONJUNTO_FRIO_ID, '2026-12-15', 40000, 0)]];

        // Interruptor apagado (aunque haya un conjunto que merecería pausa).
        $this->escena_activa($filas);
        $this->presupuesto_diario_de_10000();
        config(['services.meta.anuncios_disponibles' => false]);

        $this->vigilar();

        $this->assertSame([], $this->pedidos_a_graph(), 'Apagado, la vigilancia no sale a Meta.');

        // Prendido pero sin nada ACTIVE.
        config(['services.meta.anuncios_disponibles' => true]);
        DB::table('meta_objetos_publicitarios')->where('owner_id', $this->dueno->id)->update(['estado_meta' => 'PAUSED']);

        $this->vigilar();

        $this->assertSame([], $this->pedidos_a_graph(), 'Sin objetos ACTIVE en el registro no hay nada que vigilar.');
    }

    /**
     * 🔴 CA12 (R1). Un anuncio DISAPPROVED se pausa solo: `POST <ad> {status: PAUSED}`, el registro lo marca y el
     * aviso trae el motivo que dio Meta. El otro anuncio (aprobado) no se toca.
     *
     * @group meta
     * @test
     */
    public function r1_anuncio_rechazado_se_pausa()
    {
        $filas = [];
        $this->escena_activa($filas, [
            self::ANUNCIO_FRIO_ID => [
                'effective_status'   => 'DISAPPROVED',
                'ad_review_feedback' => ['global' => ['Promesas de resultados garantizados' => 'El texto promete resultados que no se pueden asegurar.']],
            ],
        ]);

        $this->vigilar();

        // Lee el estado real del anuncio, con el motivo.
        $lectura = $this->pedido_a('GET', self::ANUNCIO_FRIO_ID);
        $this->assertNotNull($lectura, 'Tiene que leer el estado de cada anuncio ACTIVE del registro.');
        $this->assertStringContainsString('effective_status', $this->query_de($lectura)['fields']);
        $this->assertStringContainsString('ad_review_feedback', $this->query_de($lectura)['fields']);

        // Pausa sólo al rechazado.
        $this->assertEquals([self::ANUNCIO_FRIO_ID => 1], array_count_values(array_column($this->escrituras_con_ruta(), 'ruta')));
        $this->assertSame([['status' => 'PAUSED']], $this->cuerpos_de('POST', self::ANUNCIO_FRIO_ID));
        $this->assertSoloPausas();

        $fila = $this->objeto_del_registro(self::ANUNCIO_FRIO_ID);
        $this->assertSame('PAUSED', $fila->estado_meta);
        $this->assertNotNull($fila->pausado_automaticamente_at);
        $this->assertStringContainsString('Promesas de resultados garantizados', (string) $fila->motivo_pausa);
        $this->assertSame('ACTIVE', $this->objeto_del_registro(self::ANUNCIO_REMARKETING_ID)->estado_meta);

        // Aviso con el motivo, y mensaje del asistente en la conversación del dueño.
        $avisos = $this->avisos_de_pausa();
        $this->assertCount(1, $avisos);
        $this->assertStringContainsString('Anuncio frío', $avisos[0]->texto);
        $this->assertStringContainsString('Promesas de resultados garantizados', $avisos[0]->texto);

        $mensaje = AiMessage::where('rol', 'assistant')->where('contenido', 'like', '%Anuncio frío%')->first();
        $this->assertNotNull($mensaje, 'El aviso también queda como mensaje del asistente en el sistema (la ventana de WhatsApp puede estar cerrada).');
        $this->assertSame((int) $this->dueno->id, (int) $mensaje->conversation->user_id);
    }

    /**
     * 🔴 CA12 (R2 sin referencia). Presupuesto diario ARS 10.000 y gasto de 3 días de ARS 31.000 sin resultados (≥ 3 ×
     * el presupuesto): se pausa el conjunto. Con ARS 29.000 no. Un conjunto que no está en el registro no se toca.
     *
     * @group meta
     * @test
     */
    public function r2_sin_referencia_pausa_por_gasto_sin_resultados()
    {
        $filas = ['adset' => [
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-15', 15500, 0),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-16', 15500, 0),
            $this->dia(self::CONJUNTO_REMARKETING_ID, '2026-12-15', 100, 1),
            $this->dia('9999', '2026-12-15', 90000, 0),
        ]];
        $this->escena_activa($filas);
        $this->presupuesto_diario_de_10000();

        $this->vigilar();

        $this->assertSame([['status' => 'PAUSED']], $this->cuerpos_de('POST', self::CONJUNTO_FRIO_ID));
        $this->assertSame([], $this->cuerpos_de('POST', self::CONJUNTO_REMARKETING_ID), 'El otro conjunto tiene resultados: no se pausa.');
        $this->assertSame([], $this->cuerpos_de('POST', '9999'), 'Lo que no armó el asistente no se toca.');
        $this->assertSoloPausas();

        $fila = $this->objeto_del_registro(self::CONJUNTO_FRIO_ID);
        $this->assertSame('PAUSED', $fila->estado_meta);
        $this->assertNotNull($fila->pausado_automaticamente_at);
        $this->assertNotSame('', trim((string) $fila->motivo_pausa));

        $avisos = $this->avisos_de_pausa();
        $this->assertCount(1, $avisos);
        $this->assertStringContainsString('1 Frío', $avisos[0]->texto, 'El aviso nombra el conjunto.');

        $this->assertNotNull($this->pedido_a('GET', 'act_301/insights'));
        $query = $this->query_de($this->pedido_a('GET', 'act_301/insights'));
        $this->assertSame('adset', $query['level']);
        $this->assertSame('1', (string) $query['time_increment']);
    }

    /**
     * 🔴 CA12 (R2 sin referencia, borde). Con ARS 29.000 en 3 días (< 3 × 10.000) no se pausa.
     *
     * @group meta
     * @test
     */
    public function r2_sin_referencia_no_pausa_bajo_el_umbral()
    {
        $filas = ['adset' => [
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-15', 14500, 0),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-16', 14500, 0),
        ]];
        $this->escena_activa($filas);
        $this->presupuesto_diario_de_10000();

        $this->vigilar();

        $this->assertSame([], $this->escrituras_a_graph());
        $this->assertSame([], $this->avisos_de_pausa()->all());
        $this->assertSame('ACTIVE', $this->objeto_del_registro(self::CONJUNTO_FRIO_ID)->estado_meta);
    }

    /**
     * 🔴 CA12 (R2 con referencia). Referencia: ARS 20.000 y 20 resultados en los 14 días anteriores (ARS 1.000 cada
     * uno). Últimos 3 días: ARS 9.000 y 3 resultados (ARS 3.000 cada uno, más de 2,5 ×): se pausa.
     *
     * @group meta
     * @test
     */
    public function r2_con_referencia_pausa_si_el_costo_se_dispara()
    {
        $filas = ['adset' => [
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-05', 10000, 10),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-08', 10000, 10),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-15', 4500, 1),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-16', 4500, 2),
        ]];
        $this->escena_activa($filas);
        $this->presupuesto_diario_de_10000();

        $this->vigilar();

        $this->assertSame([['status' => 'PAUSED']], $this->cuerpos_de('POST', self::CONJUNTO_FRIO_ID));
        $this->assertSoloPausas();
        $this->assertCount(1, $this->avisos_de_pausa());
    }

    /**
     * 🔴 CA12 (R2 con referencia, borde). El mismo caso con 4 resultados en los 3 días (ARS 2.250 cada uno, menos de
     * 2,5 × el de referencia): NO se pausa.
     *
     * @group meta
     * @test
     */
    public function r2_con_referencia_no_pausa_si_el_costo_aguanta()
    {
        $filas = ['adset' => [
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-05', 10000, 10),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-08', 10000, 10),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-15', 4500, 2),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-16', 4500, 2),
        ]];
        $this->escena_activa($filas);
        $this->presupuesto_diario_de_10000();

        $this->vigilar();

        $this->assertSame([], $this->escrituras_a_graph());
        $this->assertSame([], $this->avisos_de_pausa()->all());
    }

    /**
     * 🔴 CA12 (R3). Una campaña que gastó ARS 270.000 de su tope de ARS 300.000 (90 %) recibe SÓLO un aviso: no se
     * pausa nada (Meta frena sola en el tope). Con ARS 269.000 no hay aviso.
     *
     * @group meta
     * @test
     */
    public function r3_cerca_del_tope_solo_avisa()
    {
        $filas = ['campaign' => [[
            'campaign_id' => self::CAMPANA_ID, 'campaign_name' => self::COMERCIO . ' | Embudo', 'spend' => '270000.00',
        ]]];
        $this->escena_activa($filas);

        $this->vigilar();

        $this->assertSame([], $this->escrituras_a_graph(), 'R3 es sólo aviso: no pausa nada.');
        $this->assertSame('ACTIVE', $this->objeto_del_registro(self::CAMPANA_ID)->estado_meta);

        $avisos = AiAvisoDelAsistente::where('owner_id', $this->dueno->id)->where('tipo', 'like', 'meta_%')->get();
        $this->assertCount(1, $avisos);
        $this->assertStringContainsString(self::COMERCIO . ' | Embudo', $avisos[0]->texto);
        $this->assertStringContainsString('tope', mb_strtolower($avisos[0]->texto));
    }

    /**
     * 🔴 CA12 (R3, borde). Con ARS 269.000 (89,7 %) no hay aviso.
     *
     * @group meta
     * @test
     */
    public function r3_bajo_el_noventa_por_ciento_no_avisa()
    {
        $filas = ['campaign' => [[
            'campaign_id' => self::CAMPANA_ID, 'campaign_name' => self::COMERCIO . ' | Embudo', 'spend' => '269000.00',
        ]]];
        $this->escena_activa($filas);

        $this->vigilar();

        $this->assertSame([], $this->escrituras_a_graph());
        $this->assertSame(0, AiAvisoDelAsistente::where('owner_id', $this->dueno->id)->where('tipo', 'like', 'meta_%')->count());
    }

    /**
     * 🔴 CA12. Una segunda corrida el MISMO día no duplica el aviso (uno por objeto por día), aunque el dueño haya
     * reactivado el conjunto entre las dos y vuelva a merecer la pausa; al día siguiente sí hay un aviso nuevo.
     *
     * @group meta
     * @test
     */
    public function sin_duplicar_aviso()
    {
        $filas = ['adset' => [
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-15', 15500, 0),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-16', 15500, 0),
        ]];
        $this->escena_activa($filas);
        $this->presupuesto_diario_de_10000();

        $this->vigilar();
        $this->assertCount(1, $this->avisos_de_pausa());

        // El dueño lo reactivó a mano (la vigilancia nunca reactiva sola) y la hora siguiente vuelve a correr.
        DB::table('meta_objetos_publicitarios')->where('meta_id', self::CONJUNTO_FRIO_ID)->update(['estado_meta' => 'ACTIVE']);

        $this->vigilar();
        $this->assertCount(1, $this->avisos_de_pausa(), 'Mismo objeto, mismo día: un solo aviso.');

        // Al día siguiente, otro aviso.
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-18 12:00:00'));
        DB::table('meta_objetos_publicitarios')->where('meta_id', self::CONJUNTO_FRIO_ID)->update(['estado_meta' => 'ACTIVE']);
        $filas['adset'] = [
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-16', 15500, 0),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-17', 15500, 0),
        ];

        $this->vigilar();
        $this->assertCount(2, $this->avisos_de_pausa(), 'Otro día, otro aviso.');

        foreach ($this->escrituras_con_ruta() as $escritura) {
            $this->assertSame(['status' => 'PAUSED'], $escritura['datos'], 'Jamás se manda ACTIVE.');
        }
    }

    /**
     * 🔴 CA13. El aviso `meta_pausa` aparece en `GET admin-sync/asistente/avisos-pendientes` con un `texto` que nombra
     * el conjunto y el motivo, y `POST admin-sync/asistente/avisos/avisado` lo sella: el contrato (forma de la
     * respuesta) no cambia y un tipo nuevo es compatible hacia atrás con el admin.
     *
     * @group meta
     * @test
     */
    public function aviso_en_avisos_pendientes()
    {
        $filas = ['adset' => [
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-15', 15500, 0),
            $this->dia(self::CONJUNTO_FRIO_ID, '2026-12-16', 15500, 0),
        ]];
        $this->escena_activa($filas);
        $this->presupuesto_diario_de_10000();

        AvisosDelAsistenteHelper::anunciar($this->dueno->id, '1', self::SPA_URL);

        $this->vigilar();

        $cabeceras = ['X-Admin-Api-Key' => self::CLAVE_ENTRANTE];

        $pendientes = $this->getJson('api/admin-sync/asistente/avisos-pendientes?spa_url=' . urlencode(self::SPA_URL), $cabeceras);
        $pendientes->assertStatus(200);

        $de_pausa = array_values(array_filter($pendientes->json('avisos'), function ($aviso) {
            return $aviso['tipo'] === 'meta_pausa';
        }));

        $this->assertCount(1, $de_pausa, 'El aviso de pausa tiene que figurar entre los pendientes: ' . json_encode($pendientes->json()));
        $this->assertStringContainsString('1 Frío', $de_pausa[0]['texto']);
        $this->assertStringContainsString('gasto', mb_strtolower($de_pausa[0]['texto']), 'El texto dice el motivo.');
        $this->assertSame(0, strpos($de_pausa[0]['id'], 'meta_pausa:'));
        $this->assertArrayHasKey('ai_conversation_id', $de_pausa[0]);
        $this->assertArrayHasKey('ruta', $de_pausa[0]);
        $this->assertArrayHasKey('url', $de_pausa[0]);

        // Lo sella el admin.
        $this->postJson('api/admin-sync/asistente/avisos/avisado', ['id' => $de_pausa[0]['id'], 'whatsapp_message_id' => 'wamid.META1'], $cabeceras)
            ->assertStatus(200)
            ->assertJson(['ok' => true]);

        $this->assertNotNull($this->avisos_de_pausa()[0]->fresh()->avisado_por_whatsapp_at);

        $despues = $this->getJson('api/admin-sync/asistente/avisos-pendientes?spa_url=' . urlencode(self::SPA_URL), $cabeceras)->json('avisos');

        foreach ($despues as $aviso) {
            $this->assertNotSame('meta_pausa', $aviso['tipo'], 'Ya sellado, no vuelve a ser pendiente.');
        }
    }
}
