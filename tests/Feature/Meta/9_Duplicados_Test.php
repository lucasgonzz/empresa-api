<?php

namespace Tests\Feature\Meta;

use App\Models\MetaPublicacion;
use App\Services\Meta\MetaPublicacionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-conexion-clientes, ronda 3: publicaciones duplicadas en Meta (CA-D1..CA-D7 de
 * `.mision/PLAN-DUPLICADOS.md`).
 *
 * Contrato que fija:
 *   - Antes de escribir en un destino que ya tuvo un intento previo (fila con `intentos > 0`, o una `fallida`
 *     que el dueño reconfirma) se LEE en Meta si el posteo ya salió: Facebook con
 *     `GET {página}/published_posts?fields=id,message,created_time&limit=25` (token de la Página), Instagram con
 *     `GET {ig}/media?fields=id,caption,timestamp&limit=25`. Coincide el mismo texto (sin espacios de los bordes)
 *     creado desde 2 minutos antes de la referencia (`programada_para` o, si no hay, `created_at`).
 *   - Si ya salió se guarda su id y NO se escribe. Si no salió, se escribe. Si la lectura falla, NO se escribe y
 *     cuenta como un intento fallido con un aviso claro.
 *   - Una escritura 2xx sin id no se da por buena ni por no publicada: se reintenta pasando por la verificación.
 *
 * Reloj fijo (MetaTestCase): jueves 17/12/2026 12:00, hora de Buenos Aires. Las programadas del test vencieron a
 * las 11:00.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Duplicados_Test extends MetaTestCase
{
    /** Texto de las publicaciones de prueba (el que trae `publicacion_en_la_base`). */
    const TEXTO = 'Llegaron las amoladoras';

    /** URL de imagen de las pruebas de Instagram. */
    const IMAGEN = 'https://ejemplo.com/foto.jpg';

    /**
     * Los tests no duermen esperando el contenedor de Instagram.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.meta.contenedor_espera_ms' => 0, 'services.meta.contenedor_intentos' => 5]);
    }

    /**
     * Una fecha como la devuelve Graph (`2026-12-17T14:01:00+0000`) a partir de una hora de Buenos Aires.
     *
     * @param  string  $hora_local  `AAAA-MM-DD HH:MM:SS` en la hora de la app.
     * @return string
     */
    protected function fecha_de_meta($hora_local)
    {
        return Carbon::parse($hora_local)->setTimezone('UTC')->format('Y-m-d\TH:i:sO');
    }

    /**
     * Una programada de Facebook que vencía a las 11:00.
     *
     * @param  array  $columnas  Columnas a pisar.
     * @return int
     */
    protected function programada_de_facebook(array $columnas = [])
    {
        return $this->publicacion_en_la_base(array_merge([
            'destinos'        => 'facebook',
            'programada_para' => '2026-12-17 11:00:00',
        ], $columnas));
    }

    /**
     * Una programada de Instagram (con imagen) que vencía a las 11:00.
     *
     * @param  array  $columnas
     * @return int
     */
    protected function programada_de_instagram(array $columnas = [])
    {
        return $this->publicacion_en_la_base(array_merge([
            'destinos'        => 'instagram',
            'imagen_url'      => self::IMAGEN,
            'programada_para' => '2026-12-17 11:00:00',
        ], $columnas));
    }

    /**
     * Stub de `published_posts` de la Página 101 con un posteo.
     *
     * @param  string  $mensaje  Texto del posteo.
     * @param  string  $creado  Hora local de creación (`AAAA-MM-DD HH:MM:SS`).
     * @param  string  $id  Id del posteo en Facebook.
     * @return array  Un stub (patrón => respuesta).
     */
    protected function stub_de_posteos_de_facebook($mensaje, $creado, $id = '101_555')
    {
        return [$this->patron_graph('101/published_posts*') => Http::response(['data' => [
            ['id' => $id, 'message' => $mensaje, 'created_time' => $this->fecha_de_meta($creado)],
        ]], 200)];
    }

    /**
     * Stub de `media` de Instagram 201 con un medio.
     *
     * @param  string  $leyenda
     * @param  string  $creado  Hora local de creación.
     * @param  string  $id
     * @return array
     */
    protected function stub_de_medios_de_instagram($leyenda, $creado, $id = 'm555')
    {
        // `201/media?*` con el `?` literal: no pisa a `201/media_publish`.
        return [$this->patron_graph('201/media?*') => Http::response(['data' => [
            ['id' => $id, 'caption' => $leyenda, 'timestamp' => $this->fecha_de_meta($creado)],
        ]], 200)];
    }

    /**
     * Corre el comando de las programadas.
     *
     * @return int
     */
    protected function correr_comando()
    {
        return Artisan::call('meta:publicar-programadas');
    }

    /**
     * Cuántos pedidos de ese método salieron a esa ruta de Graph.
     *
     * @param  string  $metodo  GET o POST.
     * @param  string  $ruta
     * @return int
     */
    protected function pedidos_de($metodo, $ruta)
    {
        $cuenta = 0;

        foreach ($this->pedidos_a_graph() as $pedido) {
            if ($this->es_pedido($pedido, $metodo, $ruta)) {
                $cuenta++;
            }
        }

        return $cuenta;
    }

    /**
     * Stubs de publicación donde `101/feed` falla la primera vez y la segunda sale con el id `101_8`.
     *
     * @param  mixed  $cuerpo  Cuerpo de la primera respuesta (texto vacío o arreglo de error de Graph).
     * @param  int  $estado  Estado HTTP de la primera respuesta.
     * @param  array  $extra  Stubs adicionales (van primero, para pisar a los comunes).
     * @return array
     */
    protected function stubs_con_feed_que_falla_y_luego_sale($cuerpo, $estado, array $extra = [])
    {
        $extra[$this->patron_graph('101/feed')] = Http::sequence()->push($cuerpo, $estado)->push(['id' => '101_8'], 200);

        return $extra + $this->stubs_de_publicacion();
    }

    /* ─────────────────────────────── CA-D1 ─────────────────────────────── */

    /**
     * CA-D1. `feed` responde 500 SIN cuerpo en la 1ra corrida; en la 2da la verificación encuentra el posteo (mismo
     * texto, creado después de la hora programada): queda `publicada` con ese id y hay UNA sola escritura en total.
     *
     * @test
     */
    public function d1_500_sin_cuerpo_y_el_posteo_ya_salio_no_se_escribe_dos_veces()
    {
        $this->conector_meta_conectado();
        $id = $this->programada_de_facebook();
        $this->fake_meta($this->stubs_con_feed_que_falla_y_luego_sale(
            '', 500,
            $this->stub_de_posteos_de_facebook(self::TEXTO, '2026-12-17 11:00:20')
        ));

        $this->correr_comando();

        $this->assertSame(1, (int) $this->publicacion($id)->intentos);
        $this->assertSame('pendiente', $this->publicacion($id)->estado);

        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame('publicada', $fila->estado, 'El posteo ya estaba en la Página: la fila queda publicada.');
        $this->assertSame('101_555', $fila->facebook_post_id, 'Se guarda el id del posteo que Meta ya tenía.');
        $this->assertCount(1, $this->escrituras_a_graph(), 'Una sola escritura en total: el reintento no duplica el posteo.');
        $this->assertSame(1, $this->pedidos_de('GET', '101/published_posts'), 'Antes de reintentar se mira en la Página.');

        // La lectura va con el token de la Página y pide lo que hace falta para comparar.
        $lectura = $this->pedido_a('GET', '101/published_posts');
        $this->assertNotNull($lectura);
        $this->assertSame(self::TOKEN_DE_PAGINA, $this->bearer_de($lectura));
        $query = $this->query_de($lectura);
        $this->assertSame('id,message,created_time', $query['fields']);
        $this->assertSame('25', (string) $query['limit']);
    }

    /**
     * CA-D1 (variante). Lo mismo con un 500 CON cuerpo de Graph (code 2): una sola escritura y publicada.
     *
     * @test
     */
    public function d1_500_con_code_2_y_el_posteo_ya_salio_no_se_escribe_dos_veces()
    {
        $this->conector_meta_conectado();
        $id = $this->programada_de_facebook();
        $this->fake_meta($this->stubs_con_feed_que_falla_y_luego_sale(
            $this->error_de_graph(2, 'An unexpected error has occurred'), 500,
            $this->stub_de_posteos_de_facebook(self::TEXTO, '2026-12-17 11:00:20')
        ));

        $this->correr_comando();
        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame('publicada', $fila->estado);
        $this->assertSame('101_555', $fila->facebook_post_id);
        $this->assertCount(1, $this->escrituras_a_graph(), 'Una sola escritura en total.');
    }

    /* ─────────────────────────────── CA-D2 ─────────────────────────────── */

    /**
     * CA-D2. Igual que D1 pero la verificación NO encuentra el posteo (la Página no tiene nada parecido): la 2da
     * corrida sí escribe (2 escrituras) y queda `publicada`. El reintento legítimo sigue andando.
     *
     * @test
     */
    public function d2_si_el_posteo_no_salio_el_reintento_escribe()
    {
        $this->conector_meta_conectado();
        $id = $this->programada_de_facebook();
        $this->fake_meta($this->stubs_con_feed_que_falla_y_luego_sale(
            '', 500,
            [$this->patron_graph('101/published_posts*') => Http::response(['data' => []], 200)]
        ));

        $this->correr_comando();
        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame('publicada', $fila->estado);
        $this->assertSame('101_8', $fila->facebook_post_id, 'Salió en el reintento: se guarda su id.');
        $this->assertCount(2, $this->escrituras_a_graph(), 'La verificación no lo encontró: se escribe de nuevo.');
        $this->assertSame(1, $this->pedidos_de('GET', '101/published_posts'), 'Se verificó antes de reintentar.');
    }

    /* ─────────────────────────────── CA-D3 ─────────────────────────────── */

    /**
     * CA-D3. `feed` responde 200 `{}` (sin id): la fila NO se da por publicada ni queda con un id vacío "bueno"; la
     * corrida siguiente verifica antes de escribir y, si el posteo está, queda `publicada` con ese id y UNA
     * escritura en total.
     *
     * @test
     */
    public function d3_respuesta_200_sin_id_se_verifica_antes_de_reintentar()
    {
        $this->conector_meta_conectado();
        $id = $this->programada_de_facebook();
        $stubs = $this->stub_de_posteos_de_facebook(self::TEXTO, '2026-12-17 11:00:20');
        $stubs[$this->patron_graph('101/feed')] = Http::sequence()->push([], 200)->push(['id' => '101_8'], 200);
        $this->fake_meta($stubs + $this->stubs_de_publicacion());

        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame('pendiente', $fila->estado, 'Sin id en la respuesta no se da por publicada: queda para la corrida siguiente, que verifica.');
        $this->assertEmpty($fila->facebook_post_id, 'No se guarda un id vacío como si fuera el del posteo.');
        $this->assertSame(1, (int) $fila->intentos);

        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame('publicada', $fila->estado);
        $this->assertSame('101_555', $fila->facebook_post_id);
        $this->assertCount(1, $this->escrituras_a_graph(), 'Una sola escritura en total: se encontró lo que Meta ya había publicado.');
    }

    /* ─────────────────────────────── CA-D4 ─────────────────────────────── */

    /**
     * CA-D4. Instagram: `media_publish` responde 500 en la 1ra corrida; en la 2da `<ig>/media` trae el medio con la
     * misma leyenda: queda `publicada` y hay UN solo `media_publish`.
     *
     * @test
     */
    public function d4_instagram_media_publish_500_y_el_medio_ya_salio()
    {
        $this->conector_meta_conectado();
        $id = $this->programada_de_instagram();
        $stubs = $this->stub_de_medios_de_instagram(self::TEXTO, '2026-12-17 11:00:30');
        $stubs[$this->patron_graph('201/media_publish')] = Http::sequence()
            ->push($this->error_de_graph(2, 'An unexpected error has occurred'), 500)
            ->push(['id' => 'm1'], 200);
        $this->fake_meta($stubs + $this->stubs_de_publicacion());

        $this->correr_comando();

        $this->assertSame(1, (int) $this->publicacion($id)->intentos);
        $this->assertSame('pendiente', $this->publicacion($id)->estado);

        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame('publicada', $fila->estado);
        $this->assertSame('m555', $fila->instagram_media_id, 'Se guarda el id del medio que Instagram ya tenía.');
        $this->assertSame(1, $this->pedidos_de('POST', '201/media_publish'), 'Un solo media_publish en total.');
        $this->assertSame(1, $this->pedidos_de('GET', '201/media'), 'Antes de reintentar se mira en Instagram.');

        $lectura = $this->pedido_a('GET', '201/media');
        $this->assertNotNull($lectura);
        $query = $this->query_de($lectura);
        $this->assertSame('id,caption,timestamp', $query['fields']);
        $this->assertSame('25', (string) $query['limit']);
    }

    /* ─────────────────────────────── CA-D5 ─────────────────────────────── */

    /**
     * CA-D5. La verificación misma falla (500 en el GET): NO se escribe; suma un intento y la fila sigue
     * `pendiente` mientras queden intentos.
     *
     * @test
     */
    public function d5_si_la_verificacion_falla_no_se_escribe_y_suma_intento()
    {
        $this->conector_meta_conectado();
        $id = $this->programada_de_facebook(['intentos' => 1]);
        $stubs = [$this->patron_graph('101/published_posts*') => Http::response($this->error_de_graph(2, 'Error interno'), 500)];
        $this->fake_meta($stubs + $this->stubs_de_publicacion());

        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame([], $this->escrituras_a_graph(), 'Sin poder confirmar si ya salió, no se escribe.');
        $this->assertSame(2, (int) $fila->intentos);
        $this->assertSame('pendiente', $fila->estado);
        $this->assertStringContainsString('confirmar', (string) $fila->error);
    }

    /**
     * CA-D5 (último intento). Con la verificación fallando en el último intento la fila queda `fallida` con el aviso
     * de «no se pudo confirmar» y sin ninguna escritura.
     *
     * @test
     */
    public function d5_verificacion_que_falla_en_el_ultimo_intento_deja_fallida_con_aviso()
    {
        $this->conector_meta_conectado();
        $id = $this->programada_de_facebook(['intentos' => MetaPublicacion::MAX_INTENTOS - 1]);
        $stubs = [$this->patron_graph('101/published_posts*') => Http::response('', 500)];
        $this->fake_meta($stubs + $this->stubs_de_publicacion());

        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame([], $this->escrituras_a_graph());
        $this->assertSame('fallida', $fila->estado);
        $this->assertSame(MetaPublicacion::MAX_INTENTOS, (int) $fila->intentos);
        $this->assertStringContainsString('confirmar', (string) $fila->error);
        $this->assertStringContainsString('Página', (string) $fila->error, 'El aviso manda a revisar la Página antes de pedir otra.');
    }

    /* ─────────────────────────────── CA-D6 ─────────────────────────────── */

    /**
     * CA-D6. Una publicación inmediata terminó `fallida` (p. ej. por timeout) y el dueño reconfirma la misma
     * tarjeta; el posteo sí había salido: queda `publicada` con su id y SIN una nueva escritura.
     *
     * @test
     */
    public function d6_reconfirmar_una_fallida_que_si_salio_no_la_publica_de_nuevo()
    {
        $this->conector_meta_conectado();
        $this->publicacion_en_la_base([
            'estado'               => 'fallida',
            'programada_para'      => null,
            'intentos'             => MetaPublicacion::MAX_INTENTOS,
            'ai_message_action_id' => 777,
            'created_at'           => '2026-12-17 11:59:00',
            'error'                => 'Facebook: Meta no respondió',
        ]);
        $this->fake_meta(array_merge(
            $this->stub_de_posteos_de_facebook(self::TEXTO, '2026-12-17 11:59:30'),
            $this->stubs_de_publicacion()
        ));

        $fila = (new MetaPublicacionService())->registrar_y_publicar($this->dueno->id, 777, [
            'destinos'        => ['facebook'],
            'texto'           => self::TEXTO,
            'imagen_url'      => null,
            'programada_para' => null,
        ]);

        $this->assertSame('publicada', $fila->estado);
        $this->assertSame('101_555', $fila->facebook_post_id);
        $this->assertSame([], $this->escrituras_a_graph(), 'El posteo ya estaba: reconfirmar la tarjeta no lo duplica.');
    }

    /* ─────────────────────────────── CA-D7 ─────────────────────────────── */

    /**
     * CA-D7. Un posteo con el mismo texto pero creado ANTES de la referencia menos 2 minutos (uno viejo, de otra
     * vez) no cuenta como coincidencia: se escribe.
     *
     * @test
     */
    public function d7_un_posteo_igual_pero_viejo_no_cuenta()
    {
        $this->conector_meta_conectado();
        $id = $this->programada_de_facebook();
        $this->fake_meta($this->stubs_con_feed_que_falla_y_luego_sale(
            '', 500,
            $this->stub_de_posteos_de_facebook(self::TEXTO, '2026-12-17 10:50:00', '101_viejo')
        ));

        $this->correr_comando();
        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame(1, $this->pedidos_de('GET', '101/published_posts'), 'Se verificó antes de reintentar.');
        $this->assertSame('publicada', $fila->estado);
        $this->assertSame('101_8', $fila->facebook_post_id, 'El posteo viejo no se confunde con el de ahora.');
        $this->assertCount(2, $this->escrituras_a_graph());
    }

    /**
     * CA-D7 (borde). Un posteo creado 1 minuto antes de la hora programada (dentro de la tolerancia de 2 minutos) y
     * con espacios de más en los bordes del texto SÍ cuenta como coincidencia.
     *
     * @test
     */
    public function d7_dentro_de_la_tolerancia_y_con_espacios_en_los_bordes_coincide()
    {
        $this->conector_meta_conectado();
        $id = $this->programada_de_facebook();
        $this->fake_meta($this->stubs_con_feed_que_falla_y_luego_sale(
            '', 500,
            $this->stub_de_posteos_de_facebook('  ' . self::TEXTO . '  ', '2026-12-17 10:59:00')
        ));

        $this->correr_comando();
        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame('publicada', $fila->estado);
        $this->assertSame('101_555', $fila->facebook_post_id, '1 minuto antes de la hora, con espacios en los bordes: coincide.');
        $this->assertCount(1, $this->escrituras_a_graph());
    }
}
