<?php

namespace Tests\Feature\Meta;

use App\Models\AiMessageAction;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\Hash;

/**
 * Misión meta-conexion-clientes (10/12/2026) — CA15 del plan: las herramientas de Meta del agente.
 *
 * Contrato que fija (plan §2, decisión 5), con el motor real `AsistenteIaService` y sin depender de sus líneas:
 *   - `build_tools()` ofrece cuatro herramientas NUEVAS al FINAL (no mueve el prefijo del caché), en este orden:
 *     `proponer_publicacion_en_redes`, `consultar_publicaciones_en_redes`, `cancelar_publicacion_programada`,
 *     `consultar_rendimiento_de_anuncios`. Sólo si: el comercio tiene `agentes_ia`, habla el dueño, el
 *     interruptor `services.meta.disponible` está prendido y hay un conector `meta` con token.
 *   - En un turno DESATENDIDO (lo despertó una tarea programada) sólo se ofrecen las dos lecturas; si el modelo
 *     igual pide proponer o cancelar, vuelve «En un turno programado no podés hacer esto…» con `is_error`.
 *   - Publicar NUNCA se auto-confirma: con el dueño en modo «directo» la tarjeta queda `propuesta` y el tipo
 *     `publicacion_meta` figura en `HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES`.
 *   - Cancelar una programada de otro dueño falla sin cambiar nada.
 *
 * Supuesto de forma: `cancelar_publicacion_programada` recibe `publicacion_id`.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Herramientas_del_agente_Test extends MetaTestCase
{
    /**
     * Otro comercio (otro dueño) para los casos de tenencia.
     *
     * @return \App\Models\User
     */
    protected function otro_dueno()
    {
        return User::create([
            'name'     => 'Otro comercio',
            'email'    => 'meta-otro-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);
    }

    /**
     * 🔴 CA15. Con el dueño conectado y el interruptor prendido, `build_tools()` termina con las 4 herramientas de
     * Meta, en orden, y todo lo anterior queda igual y en el mismo orden que sin Meta.
     *
     * @group meta
     * @test
     */
    public function se_ofrecen_al_final_solo_al_dueno_conectado()
    {
        $this->fake_meta();
        $turno = $this->turno_del_agente();

        $sin_meta = $this->nombres_de_herramientas($turno);

        $this->conector_meta_conectado();

        $con_meta = $this->nombres_de_herramientas($turno);

        $this->assertSame(
            self::HERRAMIENTAS,
            array_slice($con_meta, -4),
            'Las 4 herramientas de Meta van al final de build_tools(), en el orden del plan.'
        );

        $this->assertSame(
            $sin_meta,
            array_slice($con_meta, 0, count($con_meta) - 4),
            'Meta no mueve nada de lo que ya se ofrecía (el prefijo del caché).'
        );

        foreach (self::HERRAMIENTAS as $nombre) {
            $this->assertNotContains($nombre, $sin_meta, $nombre . ' no se ofrece sin conexión.');
        }

        // Una conexión en `error` (reconectar) sigue ofreciendo las herramientas: fallan con un mensaje claro.
        $this->conector_meta()->update(['status' => 'error']);
        $this->assertSame(self::HERRAMIENTAS, array_slice($this->nombres_de_herramientas($turno), -4));
    }

    /**
     * 🔴 CA15. Ninguna de las cuatro se ofrece: sin conector, con el conector sin token, con el interruptor
     * apagado, sin `agentes_ia` o cuando habla un empleado.
     *
     * @group meta
     * @test
     */
    public function no_se_ofrecen_sin_conexion_empleado_o_apagado()
    {
        $this->fake_meta();

        // Control: con todo en orden SÍ se ofrecen (si no, «no se ofrece» pasaría con la función sin construir).
        $conector_de_control = $this->conector_meta_conectado();
        $this->assertSame(
            self::HERRAMIENTAS,
            array_slice($this->nombres_de_herramientas($this->turno_del_agente()), -4),
            'Con el dueño conectado las cuatro herramientas se ofrecen.'
        );
        $conector_de_control->delete();

        $ninguna = function (array $nombres, $motivo) {
            foreach (self::HERRAMIENTAS as $herramienta) {
                $this->assertNotContains($herramienta, $nombres, $herramienta . ' no se ofrece ' . $motivo . '.');
            }
        };

        // Sin conector.
        $ninguna($this->nombres_de_herramientas($this->turno_del_agente()), 'sin conector');

        // Conector sin conectar (sin token).
        $conector = $this->conector_meta_sin_conectar();
        $ninguna($this->nombres_de_herramientas($this->turno_del_agente()), 'con el conector sin conectar');
        $conector->delete();

        $this->conector_meta_conectado();

        // Habla un empleado.
        $empleado = User::create([
            'name' => 'Empleado', 'email' => 'meta-emp-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'), 'owner_id' => $this->dueno->id,
        ]);
        $ninguna($this->nombres_de_herramientas($this->turno_del_agente($empleado)), 'cuando habla un empleado');

        // Interruptor apagado.
        config(['services.meta.disponible' => false]);
        $ninguna($this->nombres_de_herramientas($this->turno_del_agente()), 'con el interruptor apagado');
        config(['services.meta.disponible' => true]);

        // Sin Agentes de IA.
        $this->quitar_agentes_ia();
        $ninguna($this->nombres_de_herramientas($this->turno_del_agente()), 'sin Agentes de IA');
    }

    /**
     * 🔴 CA15. En un turno desatendido sólo se ofrecen las dos lecturas; si el modelo pide proponer o cancelar igual,
     * vuelve el rechazo con `is_error` y no cambia nada. Las lecturas siguen andando.
     *
     * @group meta
     * @test
     */
    public function desatendido_solo_lecturas_y_rechaza_proponer()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());
        $pendiente = $this->publicacion_en_la_base(['estado' => 'pendiente']);

        $turno = $this->turno_del_agente(null, true);
        $ofrecidas = $this->nombres_de_herramientas($turno);

        $this->assertContains('consultar_publicaciones_en_redes', $ofrecidas);
        $this->assertContains('consultar_rendimiento_de_anuncios', $ofrecidas);
        $this->assertNotContains('proponer_publicacion_en_redes', $ofrecidas, 'En un turno programado no se ofrece proponer.');
        $this->assertNotContains('cancelar_publicacion_programada', $ofrecidas, 'En un turno programado no se ofrece cancelar.');

        // Si el modelo las inventa, se rechazan antes de ejecutar.
        $proponer = $this->proponer_publicacion(['destinos' => ['facebook'], 'texto' => 'Ofertas'], $turno);

        $this->assertTrue($proponer['is_error'], 'Tiene que volver con is_error: ' . $proponer['texto']);
        $this->assertStringContainsString('En un turno programado no podés hacer esto', $proponer['texto']);
        $this->assertNull($proponer['tarjeta']);

        $cancelar = $this->herramienta('cancelar_publicacion_programada', ['publicacion_id' => $pendiente], $turno);

        $this->assertTrue($cancelar['is_error'], 'Tiene que volver con is_error: ' . $cancelar['texto']);
        $this->assertStringContainsString('En un turno programado no podés hacer esto', $cancelar['texto']);
        $this->assertSame('pendiente', $this->publicacion($pendiente)->estado);

        // La lectura del historial sí funciona desatendida.
        $lectura = $this->herramienta('consultar_publicaciones_en_redes', [], $turno);
        $this->assertFalse($lectura['is_error'], $lectura['texto']);

        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA15. Con el dueño en modo «directo» (las tarjetas comunes se ejecutan solas) la publicación queda
     * `propuesta`: espera el sí. El tipo está declarado como nunca auto-confirmable.
     *
     * @group meta
     * @test
     */
    public function modo_directo_no_auto_confirma()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $this->dueno->agente_confianza = 'directo';
        $this->dueno->save();

        $this->assertSame('publicacion_meta', AiMessageAction::TIPO_PUBLICACION_META);
        $this->assertContains(
            AiMessageAction::TIPO_PUBLICACION_META,
            HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES,
            'Publicar en redes es contenido público con la marca del cliente: nunca se auto-confirma.'
        );
        $this->assertNotContains(AiMessageAction::TIPO_PUBLICACION_META, HerramientasDeCarga::AUTO_CONFIRMABLES_DIRECTO);

        $propuesta = $this->proponer_publicacion([
            'destinos'   => ['facebook', 'instagram'],
            'texto'      => 'Llegaron las amoladoras',
            'imagen_url' => 'https://cdn.ejemplo.test/a.jpg',
        ]);

        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $propuesta['tarjeta']->fresh()->estado);
        $this->assertSame([], $this->pedidos_a_graph(), 'En modo directo tampoco sale nada hasta el sí.');
    }

    /**
     * 🔴 CA15. Cancelar una programada de OTRO dueño falla y no cambia nada; cancelar una propia, pendiente, la
     * pasa a `cancelada` sin tocar Graph.
     *
     * @group meta
     * @test
     */
    public function cancelar_ajena_falla()
    {
        $this->conector_meta_conectado();
        $this->fake_meta();

        $ajeno = $this->otro_dueno();
        $ajena = $this->publicacion_en_la_base(['user_id' => $ajeno->id, 'estado' => 'pendiente']);
        $propia = $this->publicacion_en_la_base(['estado' => 'pendiente']);

        $intento = $this->herramienta('cancelar_publicacion_programada', ['publicacion_id' => $ajena]);

        $this->assertRechazada($intento, 'Cancelar la de otro dueño tiene que fallar');
        $this->assertSame('pendiente', $this->publicacion($ajena)->estado, 'La del otro dueño no cambia.');

        $propia_cancelada = $this->herramienta('cancelar_publicacion_programada', ['publicacion_id' => $propia]);

        $this->assertFalse($propia_cancelada['rechazada'], $propia_cancelada['texto']);
        $this->assertSame('cancelada', $this->publicacion($propia)->estado);
        $this->assertSame('pendiente', $this->publicacion($ajena)->estado);
        $this->assertSame([], $this->pedidos_a_graph(), 'Cancelar es local: no sale nada a Meta.');
    }

    /**
     * 🔴 CA15. El historial que lee el agente trae sólo las publicaciones del dueño (con estado y destino).
     *
     * @group meta
     * @test
     */
    public function el_historial_es_solo_del_dueno()
    {
        $this->conector_meta_conectado();
        $this->fake_meta();

        $this->publicacion_en_la_base(['texto' => 'Texto propio de la ferretería']);
        $this->publicacion_en_la_base(['user_id' => $this->otro_dueno()->id, 'texto' => 'Texto del vecino']);

        $lectura = $this->herramienta('consultar_publicaciones_en_redes');

        $this->assertFalse($lectura['rechazada'], $lectura['texto']);
        $this->assertStringContainsString('Texto propio de la ferretería', $lectura['texto']);
        $this->assertStringNotContainsString('Texto del vecino', $lectura['texto']);
        $this->assertStringContainsString('pendiente', $lectura['texto']);
        $this->assertSame([], $this->pedidos_a_graph());
    }
}
