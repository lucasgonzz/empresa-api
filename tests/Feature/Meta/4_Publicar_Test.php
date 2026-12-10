<?php

namespace Tests\Feature\Meta;

use App\Models\AiMessageAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Misión meta-conexion-clientes (10/12/2026) — CA13 del plan: publicar en Facebook e Instagram desde el agente.
 *
 * Contrato que fija:
 *   - El agente propone con `proponer_publicacion_en_redes` (`destinos`, `texto`, `imagen_url`, `programar_para`):
 *     deja una TARJETA `publicacion_meta` y no sale NADA a Meta hasta que el dueño confirma.
 *   - Al confirmar sin fecha publica ya (C7): `GET {page}?fields=access_token` → token de Página; Facebook con
 *     imagen `POST {page}/photos` (`url`, `message`) y sólo texto `POST {page}/feed` (`message`), ambos con
 *     `Authorization: Bearer <token de Página>`; Instagram `POST {ig}/media` (`image_url`, `caption`) y después
 *     `POST {ig}/media_publish` (`creation_id`).
 *   - Queda un historial en `meta_publicaciones`: `publicada` / `parcial` (Facebook sí, Instagram no) / `fallida`.
 *   - Lo inválido (Instagram sin imagen, imagen no `https://`, texto de más de 2200 caracteres) se rechaza al
 *     proponer, sin dejar tarjeta ni tocar Graph.
 *
 * Supuesto de forma de la herramienta (el plan da los nombres de los campos pero no el tipo): `destinos` es un
 * array de strings (`['facebook','instagram']`); en la tabla queda `facebook,instagram` (plan §12, Esquema).
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Publicar_Test extends MetaTestCase
{
    /** Imagen pública de la escena. */
    const IMAGEN = 'https://cdn.ejemplo.test/a.jpg';

    /** Texto de la escena. */
    const TEXTO = 'Llegaron las amoladoras';

    /**
     * Todas las filas de `meta_publicaciones` del dueño, de la más vieja a la más nueva.
     *
     * @return array<int,object>
     */
    protected function publicaciones_del_dueno()
    {
        return DB::table('meta_publicaciones')->where('user_id', $this->dueno->id)->orderBy('id')->get()->all();
    }

    /**
     * 🔴 CA13. Facebook + Instagram con imagen: proponer deja la tarjeta y NO sale nada; al confirmar sale la
     * secuencia de Graph completa y la fila queda `publicada` con los dos ids.
     *
     * @group meta
     * @test
     */
    public function publica_en_facebook_e_instagram()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $propuesta = $this->proponer_publicacion([
            'destinos'   => ['facebook', 'instagram'],
            'texto'      => self::TEXTO,
            'imagen_url' => self::IMAGEN,
        ]);

        $this->assertFalse($propuesta['rechazada'], 'La propuesta válida no se rechaza: ' . $propuesta['texto']);
        $this->assertNotNull($propuesta['tarjeta'], 'Tiene que dejar una tarjeta `publicacion_meta`.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $propuesta['tarjeta']->estado);
        $this->assertSame([], $this->pedidos_a_graph(), 'Hasta que el dueño confirma no sale NADA a Meta.');

        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno'])->assertStatus(200);

        // Token de Página con el token del comercio.
        $token_de_pagina = $this->pedido_a('GET', '101');
        $this->assertNotNull($token_de_pagina, 'Tiene que pedir el token de la Página (GET 101?fields=access_token).');
        $this->assertSame('access_token', $this->query_de($token_de_pagina)['fields']);
        $this->assertSame(self::TOKEN, $this->bearer_de($token_de_pagina));

        // Facebook con foto: Bearer del token de Página.
        $foto = $this->pedido_a('POST', '101/photos');
        $this->assertNotNull($foto, 'Con imagen, Facebook va por 101/photos.');
        $this->assertSame(self::TOKEN_DE_PAGINA, $this->bearer_de($foto));
        $this->assertSame(self::IMAGEN, $foto->data()['url']);
        $this->assertSame(self::TEXTO, $foto->data()['message']);

        // Instagram: contenedor y publicación.
        $contenedor = $this->pedido_a('POST', '201/media');
        $this->assertNotNull($contenedor, 'Instagram arma primero el contenedor (201/media).');
        $this->assertSame(self::IMAGEN, $contenedor->data()['image_url']);
        $this->assertSame(self::TEXTO, $contenedor->data()['caption']);

        $publicacion = $this->pedido_a('POST', '201/media_publish');
        $this->assertNotNull($publicacion, 'Después publica el contenedor (201/media_publish).');
        $this->assertSame('c1', $publicacion->data()['creation_id']);

        // Sólo se escribió por la lista blanca.
        foreach ($this->escrituras_a_graph() as $escritura) {
            $ruta = str_replace(self::GRAPH . '/', '', explode('?', $escritura->url())[0]);
            $this->assertContains($ruta, ['101/photos', '101/feed', '201/media', '201/media_publish'], 'Escritura fuera de la lista blanca: ' . $ruta);
        }

        $filas = $this->publicaciones_del_dueno();
        $this->assertCount(1, $filas);
        $this->assertSame('publicada', $filas[0]->estado);
        $this->assertSame('facebook,instagram', $filas[0]->destinos);
        $this->assertSame('101_9', $filas[0]->facebook_post_id);
        $this->assertSame('m1', $filas[0]->instagram_media_id);
        $this->assertNotNull($filas[0]->publicada_at);
        $this->assertNull($filas[0]->programada_para);
        $this->assertSame((int) $propuesta['tarjeta']->id, (int) $filas[0]->ai_message_action_id, 'La fila queda atada a su tarjeta.');
    }

    /**
     * 🔴 CA13. Sólo texto a Facebook va al feed (`POST 101/feed` con `message`), sin foto ni Instagram.
     *
     * @group meta
     * @test
     */
    public function solo_texto_va_al_feed()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $propuesta = $this->proponer_publicacion(['destinos' => ['facebook'], 'texto' => self::TEXTO]);

        $this->assertFalse($propuesta['rechazada'], $propuesta['texto']);
        $this->assertNotNull($propuesta['tarjeta']);

        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno'])->assertStatus(200);

        $feed = $this->pedido_a('POST', '101/feed');
        $this->assertNotNull($feed, 'Sólo texto va por 101/feed.');
        $this->assertSame(self::TEXTO, $feed->data()['message']);
        $this->assertSame(self::TOKEN_DE_PAGINA, $this->bearer_de($feed));

        $this->assertNull($this->pedido_a('POST', '101/photos'));
        $this->assertNull($this->pedido_a('POST', '201/media'));

        $filas = $this->publicaciones_del_dueno();
        $this->assertCount(1, $filas);
        $this->assertSame('publicada', $filas[0]->estado);
        $this->assertSame('101_7', $filas[0]->facebook_post_id);
        $this->assertNull($filas[0]->instagram_media_id);
    }

    /**
     * 🔴 CA13. Facebook sale bien e Instagram falla (500): la fila queda `parcial` con el error de Instagram y el
     * id de Facebook guardado (no se vuelve a publicar en Facebook).
     *
     * @group meta
     * @test
     */
    public function parcial_si_falla_instagram()
    {
        $this->conector_meta_conectado();
        $stubs = $this->stubs_de_publicacion();
        $stubs[$this->patron_graph('201/media')] = Http::response(['error' => ['message' => 'Error interno', 'code' => 2]], 500);
        $this->fake_meta($stubs);

        $propuesta = $this->proponer_publicacion([
            'destinos'   => ['facebook', 'instagram'],
            'texto'      => self::TEXTO,
            'imagen_url' => self::IMAGEN,
        ]);

        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno']);

        $filas = $this->publicaciones_del_dueno();
        $this->assertCount(1, $filas);
        $this->assertSame('parcial', $filas[0]->estado);
        $this->assertSame('101_9', $filas[0]->facebook_post_id, 'Lo que sí salió en Facebook queda registrado.');
        $this->assertNull($filas[0]->instagram_media_id);
        $this->assertStringContainsString('Instagram', (string) $filas[0]->error);
        $this->assertNull($this->pedido_a('POST', '201/media_publish'), 'Sin contenedor no se publica.');
    }

    /**
     * 🔴 CA13. Instagram sin imagen no se puede: el agente recibe el motivo («Instagram necesita una imagen»), no
     * queda tarjeta y no sale ningún pedido.
     *
     * @group meta
     * @test
     */
    public function instagram_sin_imagen_no_deja_tarjeta()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $propuesta = $this->proponer_publicacion(['destinos' => ['instagram'], 'texto' => self::TEXTO]);

        $this->assertRechazada($propuesta, 'Instagram sin imagen se rechaza');
        $this->assertStringContainsString('Instagram necesita una imagen', $propuesta['texto']);
        $this->assertNull($propuesta['tarjeta'], 'No se deja tarjeta de algo que no se puede publicar.');
        $this->assertSame([], $this->pedidos_a_graph());
        $this->assertSame([], $this->publicaciones_del_dueno());
    }

    /**
     * 🔴 CA13. Una imagen que no es `https://` y un texto de más de 2200 caracteres se rechazan al proponer: sin
     * tarjeta, sin fila y sin pedidos a Graph.
     *
     * @group meta
     * @test
     */
    public function imagen_no_https_y_texto_largo()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $sin_https = $this->proponer_publicacion([
            'destinos'   => ['facebook', 'instagram'],
            'texto'      => self::TEXTO,
            'imagen_url' => 'http://cdn.ejemplo.test/a.jpg',
        ]);

        $this->assertRechazada($sin_https, 'Una imagen http:// se rechaza');
        $this->assertNull($sin_https['tarjeta']);

        $largo = $this->proponer_publicacion([
            'destinos'   => ['facebook', 'instagram'],
            'texto'      => str_repeat('a', 2201),
            'imagen_url' => self::IMAGEN,
        ]);

        $this->assertRechazada($largo, 'Un texto de 2201 caracteres se rechaza');
        $this->assertNull($largo['tarjeta']);

        $this->assertSame([], $this->pedidos_a_graph());
        $this->assertSame([], $this->publicaciones_del_dueno());
    }

    /**
     * Esquema de `meta_publicaciones` (plan §12): las columnas del contrato, los índices con nombre corto
     * (`mpu_owner_estado_idx`, `mpu_accion_uq`) y SIN foreign keys.
     *
     * @group meta
     * @test
     */
    public function esquema_de_meta_publicaciones()
    {
        $this->assertTrue(Schema::hasTable('meta_publicaciones'), 'Falta la tabla meta_publicaciones (migración 2026_12_17_100000).');

        foreach ([
            'id', 'user_id', 'ai_message_action_id', 'destinos', 'texto', 'imagen_url', 'programada_para', 'estado',
            'facebook_post_id', 'instagram_media_id', 'intentos', 'error', 'publicada_at', 'created_at', 'updated_at',
        ] as $columna) {
            $this->assertTrue(Schema::hasColumn('meta_publicaciones', $columna), 'Falta la columna ' . $columna . '.');
        }

        $indices = array_unique(array_map(function ($fila) {
            return $fila->Key_name;
        }, DB::select('SHOW INDEX FROM meta_publicaciones')));

        $this->assertContains('mpu_owner_estado_idx', $indices);
        $this->assertContains('mpu_accion_uq', $indices);

        $claves_foraneas = DB::select(
            "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'meta_publicaciones' AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
            [DB::connection()->getDatabaseName()]
        );
        $this->assertCount(0, $claves_foraneas, 'Las migraciones de empresa-api no llevan foreign keys.');

        // El estado nace `pendiente` y los intentos en 0 (defaults del contrato).
        $id = (int) DB::table('meta_publicaciones')->insertGetId([
            'user_id' => $this->dueno->id, 'destinos' => 'facebook', 'texto' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $fila = $this->publicacion($id);
        $this->assertSame('pendiente', $fila->estado);
        $this->assertSame(0, (int) $fila->intentos);
    }
}
