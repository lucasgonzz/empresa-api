<?php

namespace Tests\Feature\Meta;

use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\MetaGuion;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E4 — CA5 y CA6 del plan: el ERP es un RELÉ del video crudo hacia el admin
 * (no lo guarda) y recibe el aviso de que Lucas lo editó o lo rechazó.
 *
 * Contrato ERP ↔ SPA (`.mision/CONTRATO-SPA-E4.md`), todo sólo para el dueño (un empleado, 403):
 *   GET  api/meta-videos                      → {videos: [...]} (refresca al admin los que esperan)
 *   POST api/meta-videos                      → V1 del admin; 201/200 {video, parte_bytes, partes_totales, partes_recibidas}
 *   POST api/meta-videos/{uuid}/partes        → V2: multipart indice, sha256, parte; se reenvía en el acto, sin dejar archivo
 *   POST api/meta-videos/{uuid}/completar     → V3: {video, estado, sha256}
 *   GET  api/meta-videos/{uuid}               → V4: {video, parte_bytes, partes_totales, partes_recibidas, editado, nota}
 *   POST api/meta-videos/{uuid}/enlace        → V5: {url, vence_at}
 * Errores del admin: 5xx o sin conexión → 502 {error, retomable:true}; 404 en V1 → 503 {error:'La subida de videos todavía no
 * está disponible'}; los 4xx (404, 409 con `faltan`, 413, 422 con `campo`) pasan con su status.
 *
 * Admin → ERP (V6): `POST api/admin-sync/meta-videos/{uuid}/estado` con `X-Admin-Api-Key` (admin.api.key:siempre), cuerpo
 * `{estado: editado|rechazado, nota?, bytes?, duracion_segundos?}` → 200 {ok:true}; 404 si el uuid no es de este ERP; 401 sin
 * clave; 422 con otro estado.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale al admin ni a Meta.
 *
 * @group meta
 */
class Videos_relevo_al_admin_Test extends MetaTestCase
{
    /** El uuid de la escena. */
    const UUID = '3f0c7d52-8a3e-4c1e-9d2b-1b7e5c0a6f11';

    /** Un uuid que nadie conoce. */
    const UUID_AJENO = '9a1b2c3d-4e5f-4a6b-8c7d-0e1f2a3b4c5d';

    /** Una parte de 5 MiB menos uno: lo que importa es que el contenido llegue idéntico al admin. */
    const SHA = 'a3f1c2d4e5b60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    /**
     * La URL del admin para una ruta de videos (`''` = el alta).
     *
     * @param  string  $ruta  Lo que va después de `meta-videos`.
     * @return string
     */
    protected function url_del_admin($ruta = '')
    {
        return self::ADMIN_URL . '/api/inbound/meta-videos' . $ruta;
    }

    /**
     * El patrón de `Http::fake` para una ruta del admin (sin esquema).
     *
     * @param  string  $ruta
     * @return string
     */
    protected function patron_del_admin($ruta = '')
    {
        return 'api-admin.comerciocity.com/api/inbound/meta-videos' . $ruta;
    }

    /**
     * Los pedidos que salieron hacia el admin, en orden.
     *
     * @return array<int,\Illuminate\Http\Client\Request>
     */
    protected function pedidos_al_admin()
    {
        $pedidos = [];

        foreach (Http::recorded()->all() as $par) {
            if (strpos($par[0]->url(), 'api-admin.comerciocity.com') !== false) {
                $pedidos[] = $par[0];
            }
        }

        return $pedidos;
    }

    /**
     * El último pedido al admin de ese método y ruta (`''`, `'/{uuid}/partes'`…), o null.
     *
     * @param  string  $metodo
     * @param  string  $ruta
     * @return \Illuminate\Http\Client\Request|null
     */
    protected function pedido_al_admin($metodo, $ruta = '')
    {
        $encontrado = null;

        foreach ($this->pedidos_al_admin() as $pedido) {
            if (strtoupper($pedido->method()) === strtoupper($metodo) && explode('?', $pedido->url())[0] === $this->url_del_admin($ruta)) {
                $encontrado = $pedido;
            }
        }

        return $encontrado;
    }

    /**
     * Una fila `meta_videos` insertada directo (sin pasar por el alta).
     *
     * @param  array  $columnas  Columnas a pisar.
     * @return int  El id.
     */
    protected function video_local(array $columnas = [])
    {
        return (int) DB::table('meta_videos')->insertGetId(array_merge([
            'owner_id'       => $this->dueno->id,
            'uuid'           => self::UUID,
            'nombre_archivo' => 'crudo-frio.mp4',
            'mime'           => 'video/mp4',
            'bytes'          => 12582912,
            'parte_bytes'    => 5242880,
            'partes_totales' => 3,
            'estado'         => 'subiendo',
            'etapa'          => 'frio',
            'created_at'     => '2026-12-17 11:00:00',
            'updated_at'     => '2026-12-17 11:00:00',
        ], $columnas));
    }

    /**
     * La fila cruda de un video por su uuid.
     *
     * @param  string  $uuid
     * @return object|null
     */
    protected function fila_de_video($uuid = self::UUID)
    {
        return DB::table('meta_videos')->where('uuid', $uuid)->first();
    }

    /**
     * El cuerpo del alta (lo que manda la SPA).
     *
     * @param  array  $cambios  Campos a pisar (`null` saca el campo).
     * @return array
     */
    protected function cuerpo_del_alta(array $cambios = [])
    {
        return array_filter(array_merge([
            'uuid'           => self::UUID,
            'nombre_archivo' => 'crudo-frio.mp4',
            'bytes'          => 12582912,
            'mime'           => 'video/mp4',
            'etapa'          => 'frio',
            'guion'          => 'Hola, soy Juan de la Ferretería X.',
        ], $cambios), function ($valor) {
            return !is_null($valor);
        });
    }

    /**
     * La respuesta de V1 del admin.
     *
     * @param  array  $cambios
     * @return array
     */
    protected function plan_del_admin(array $cambios = [])
    {
        return array_merge([
            'uuid'             => self::UUID,
            'estado'           => 'subiendo',
            'parte_bytes'      => 5242880,
            'partes_totales'   => 3,
            'partes_recibidas' => [],
        ], $cambios);
    }

    /**
     * Los archivos que hay hoy bajo `storage/app` (para probar que el relé no guarda nada).
     *
     * @return array<int,string>
     */
    protected function archivos_en_storage()
    {
        $archivos = [];

        if (!is_dir(storage_path('app'))) {
            return $archivos;
        }

        $iterador = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(storage_path('app'), \FilesystemIterator::SKIP_DOTS));

        foreach ($iterador as $archivo) {
            if ($archivo->isFile()) {
                $archivos[] = $archivo->getPathname();
            }
        }

        sort($archivos);

        return $archivos;
    }

    /**
     * Manda una parte por la ruta de la SPA (multipart).
     *
     * @param  string  $uuid
     * @param  array  $campos  `indice`, `sha256` y `parte` (el archivo); lo que falte se arma con valores válidos.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function mandar_parte($uuid, array $campos = [])
    {
        $campos = array_merge([
            'indice' => 1,
            'sha256' => self::SHA,
            'parte'  => UploadedFile::fake()->createWithContent('parte.bin', str_repeat('A', 5242880)),
        ], $campos);

        return $this->post('api/meta-videos/' . $uuid . '/partes', $campos, ['Accept' => 'application/json']);
    }

    /**
     * 🔴 Lista: sólo las filas del dueño, las más nuevas primero; y las que esperan se refrescan contra el admin (V4), sin
     * romper si el admin no contesta.
     *
     * @group meta
     * @test
     */
    public function lista_las_filas_del_dueno_y_refresca_las_que_esperan()
    {
        $otro = User::create(['name' => 'Otro', 'email' => 'otro-video-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);

        $this->video_local(['uuid' => '11111111-1111-4111-8111-111111111111', 'estado' => 'rechazado', 'created_at' => '2026-12-16 10:00:00']);
        $this->video_local(['uuid' => self::UUID, 'estado' => 'en_cola', 'created_at' => '2026-12-17 10:00:00']);
        $this->video_local(['uuid' => '22222222-2222-4222-8222-222222222222', 'owner_id' => $otro->id, 'estado' => 'editado']);

        $this->fake_meta([
            $this->patron_del_admin('/' . self::UUID) => Http::response([
                'uuid' => self::UUID, 'estado' => 'editado', 'partes_recibidas' => [0, 1, 2],
                'editado' => ['bytes' => 9000000, 'duracion_segundos' => 42], 'nota' => null,
            ], 200),
        ]);

        $respuesta = $this->getJson('api/meta-videos');

        $respuesta->assertStatus(200);

        $videos = $respuesta->json('videos');

        $this->assertCount(2, $videos, 'Sólo las del dueño.');
        $this->assertSame(self::UUID, $videos[0]['uuid'], 'La más nueva primero.');
        $this->assertSame('editado', $videos[0]['estado'], 'El aviso no había llegado: se consultó al admin.');
        $this->assertEquals(9000000, $videos[0]['editado_bytes']);
        $this->assertEquals(42, $videos[0]['editado_duracion_segundos']);
        $this->assertSame('editado', $this->fila_de_video()->estado, 'Y quedó guardado.');

        $consultas = array_filter($this->pedidos_al_admin(), function ($pedido) {
            return strtoupper($pedido->method()) === 'GET';
        });
        $this->assertCount(1, $consultas, 'Sólo se consulta lo que espera (en_cola, editando, subiendo), nunca lo ya resuelto ni lo de otro dueño.');

        // Si el admin no contesta, la lista sale igual con lo que había.
        $this->fake_meta_de_nuevo([
            $this->patron_del_admin('/' . self::UUID) => Http::response(['error' => 'caído'], 500),
        ]);
        $this->video_local(['uuid' => '33333333-3333-4333-8333-333333333333', 'estado' => 'en_cola']);

        $this->getJson('api/meta-videos')->assertStatus(200);
    }

    /**
     * Vuelve a registrar los stubs HTTP (para un segundo tramo del mismo test).
     *
     * @param  array  $stubs
     * @return void
     */
    protected function fake_meta_de_nuevo(array $stubs)
    {
        Http::swap(new \Tests\Fakes\HttpFactorySinSalida(app('events')));

        $this->fake_meta($stubs);
    }

    /**
     * 🔴 Alta (V1): llama al admin con la clave saliente y el cuerpo del contrato, deja la fila y devuelve el plan de partes;
     * repetirla con el mismo uuid es idempotente (200).
     *
     * @group meta
     * @test
     */
    public function el_alta_llama_a_v1_y_es_idempotente()
    {
        $this->fake_meta([
            $this->patron_del_admin() => Http::sequence()
                ->push($this->plan_del_admin(), 201)
                ->push($this->plan_del_admin(['partes_recibidas' => [0, 1]]), 200),
        ]);

        $primera = $this->postJson('api/meta-videos', $this->cuerpo_del_alta());

        $primera->assertStatus(201);
        $this->assertSame(5242880, $primera->json('parte_bytes'));
        $this->assertSame(3, $primera->json('partes_totales'));
        $this->assertSame([], $primera->json('partes_recibidas'));
        $this->assertSame(self::UUID, $primera->json('video.uuid'));
        $this->assertSame('subiendo', $primera->json('video.estado'));
        $this->assertSame('crudo-frio.mp4', $primera->json('video.nombre_archivo'));

        $pedido = $this->pedido_al_admin('POST');
        $this->assertNotNull($pedido, 'Tiene que llamar a V1 (POST api/inbound/meta-videos).');
        $this->assertSame([self::CLAVE_SALIENTE], $pedido->header('X-Admin-Api-Key'), 'Va con la clave saliente (ADMIN_API_OUTBOUND_KEY).');
        $this->assertSame(self::UUID, $pedido->data()['uuid']);
        $this->assertSame('crudo-frio.mp4', $pedido->data()['nombre_archivo']);
        $this->assertSame(12582912, $pedido->data()['bytes']);
        $this->assertSame('video/mp4', $pedido->data()['mime']);
        $this->assertSame('frio', $pedido->data()['etapa']);
        $this->assertSame('Hola, soy Juan de la Ferretería X.', $pedido->data()['guion']);

        $fila = $this->fila_de_video();
        $this->assertNotNull($fila);
        $this->assertSame($this->dueno->id, (int) $fila->owner_id);
        $this->assertSame('subiendo', $fila->estado);
        $this->assertSame(12582912, (int) $fila->bytes);
        $this->assertSame(5242880, (int) $fila->parte_bytes);
        $this->assertSame(3, (int) $fila->partes_totales);

        $segunda = $this->postJson('api/meta-videos', $this->cuerpo_del_alta());

        $segunda->assertStatus(200);
        $this->assertSame([0, 1], $segunda->json('partes_recibidas'));
        $this->assertSame(1, DB::table('meta_videos')->where('uuid', self::UUID)->count(), 'No duplica la fila.');
    }

    /**
     * Con un guion del dueño, el etapa y el texto salen del guion y el guion queda `grabado`; un guion ajeno no se acepta.
     *
     * @group meta
     * @test
     */
    public function el_alta_con_un_guion_lo_usa_y_lo_marca_grabado()
    {
        $this->fake_meta([$this->patron_del_admin() => Http::response($this->plan_del_admin(), 201)]);

        $guion = MetaGuion::create(['owner_id' => $this->dueno->id, 'etapa' => 'remarketing', 'titulo' => 'Opiniones', 'texto' => 'Mirá lo que dicen mis clientes.']);

        $respuesta = $this->postJson('api/meta-videos', $this->cuerpo_del_alta(['etapa' => null, 'guion' => null, 'meta_guion_id' => $guion->id]));

        $respuesta->assertStatus(201);
        $this->assertSame($guion->id, $respuesta->json('video.meta_guion_id'));
        $this->assertSame('remarketing', $respuesta->json('video.etapa'));
        $this->assertSame('Mirá lo que dicen mis clientes.', $respuesta->json('video.guion.texto'));

        $pedido = $this->pedido_al_admin('POST');
        $this->assertSame('remarketing', $pedido->data()['etapa']);
        $this->assertSame('Mirá lo que dicen mis clientes.', $pedido->data()['guion']);

        $this->assertSame('grabado', $guion->fresh()->estado);

        // Un guion de otro negocio: 422 y el admin ni se entera.
        $otro = User::create(['name' => 'Otro', 'email' => 'otro-guion-v-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);
        $ajeno = MetaGuion::create(['owner_id' => $otro->id, 'etapa' => 'frio', 'titulo' => 'Ajeno', 'texto' => 'No es tuyo']);
        $antes = count($this->pedidos_al_admin());

        $rechazada = $this->postJson('api/meta-videos', $this->cuerpo_del_alta(['uuid' => self::UUID_AJENO, 'meta_guion_id' => $ajeno->id]));

        $rechazada->assertStatus(422);
        $this->assertSame('meta_guion_id', $rechazada->json('campo'));
        $this->assertCount($antes, $this->pedidos_al_admin());
        $this->assertSame('pendiente_de_grabar', $ajeno->fresh()->estado);
    }

    /**
     * Lo inválido se corta acá, sin llamar al admin: uuid, mime, tamaño (0 es 422, más de 1,5 GB es 413).
     *
     * @group meta
     * @test
     */
    public function el_alta_valida_antes_de_llamar_al_admin()
    {
        $this->fake_meta([$this->patron_del_admin() => Http::response($this->plan_del_admin(), 201)]);

        $casos = [
            'uuid'           => [$this->cuerpo_del_alta(['uuid' => 'no-es-un-uuid']), 422],
            'sin nombre'     => [$this->cuerpo_del_alta(['nombre_archivo' => null]), 422],
            'mime'           => [$this->cuerpo_del_alta(['mime' => 'application/pdf']), 422],
            'bytes en cero'  => [$this->cuerpo_del_alta(['bytes' => 0]), 422],
            'etapa'          => [$this->cuerpo_del_alta(['etapa' => 'viral']), 422],
            'más de 1,5 GB'  => [$this->cuerpo_del_alta(['bytes' => 1610612737]), 413],
        ];

        foreach ($casos as $nombre => $caso) {

            $respuesta = $this->postJson('api/meta-videos', $caso[0]);

            $respuesta->assertStatus($caso[1]);
            $this->assertNotEmpty($respuesta->json('error'), $nombre . ': tiene que explicar el motivo.');
        }

        $this->assertSame([], $this->pedidos_al_admin(), 'Nada de eso llega al admin.');
        $this->assertSame(0, DB::table('meta_videos')->count());
    }

    /**
     * Un admin que dice `abandonado` (siete días sin completar): la fila queda abandonada y la SPA arranca con otro uuid.
     *
     * @group meta
     * @test
     */
    public function un_uuid_abandonado_se_marca_para_empezar_de_nuevo()
    {
        $this->fake_meta([$this->patron_del_admin() => Http::response($this->plan_del_admin(['estado' => 'abandonado']), 200)]);

        $respuesta = $this->postJson('api/meta-videos', $this->cuerpo_del_alta());

        $respuesta->assertStatus(200);
        $this->assertSame('abandonado', $respuesta->json('video.estado'));
        $this->assertSame('abandonado', $this->fila_de_video()->estado);

        // Con otro uuid se arranca de cero.
        $this->fake_meta_de_nuevo([$this->patron_del_admin() => Http::response($this->plan_del_admin(['uuid' => self::UUID_AJENO]), 201)]);

        $nueva = $this->postJson('api/meta-videos', $this->cuerpo_del_alta(['uuid' => self::UUID_AJENO]));

        $nueva->assertStatus(201);
        $this->assertSame('subiendo', $nueva->json('video.estado'));
    }

    /**
     * 🔴 Los errores del admin: 5xx o sin conexión → 502 retomable; 404 en el alta (admin viejo) → 503 con el texto del contrato;
     * 4xx pasan con su status y su motivo; sin credencial no se llama.
     *
     * @group meta
     * @test
     */
    public function los_errores_del_admin_vuelven_con_la_forma_del_contrato()
    {
        $llamar = function ($stub) {
            $this->fake_meta_de_nuevo([$this->patron_del_admin() => $stub]);

            return $this->postJson('api/meta-videos', $this->cuerpo_del_alta());
        };

        $caido = $llamar(Http::response(['error' => 'boom'], 500));
        $caido->assertStatus(502);
        $this->assertTrue($caido->json('retomable'));
        $this->assertNotEmpty($caido->json('error'));

        $sin_conexion = $llamar(function () {
            throw new ConnectionException('cURL error 28: timeout');
        });
        $sin_conexion->assertStatus(502);
        $this->assertTrue($sin_conexion->json('retomable'));

        $viejo = $llamar(Http::response('', 404));
        $viejo->assertStatus(503);
        $this->assertSame('La subida de videos todavía no está disponible', $viejo->json('error'));

        $grande = $llamar(Http::response(['code' => 'demasiado_grande', 'error' => 'El video supera el tamaño máximo permitido.'], 413));
        $grande->assertStatus(413);
        $this->assertSame('El video supera el tamaño máximo permitido.', $grande->json('error'));

        $invalido = $llamar(Http::response(['code' => 'validacion', 'error' => 'El nombre del archivo es obligatorio.', 'campo' => 'nombre_archivo'], 422));
        $invalido->assertStatus(422);
        $this->assertSame('nombre_archivo', $invalido->json('campo'));

        $rechazada = $llamar(Http::response(['message' => 'La credencial del negocio no es válida.'], 401));
        $rechazada->assertStatus(502);
        $this->assertFalse($rechazada->json('retomable'), 'Insistir no arregla una credencial rechazada.');

        // Sin la clave saliente cargada no se llama al admin.
        config(['services.admin_api.inbound_key' => '']);
        $this->fake_meta_de_nuevo([$this->patron_del_admin() => Http::response($this->plan_del_admin(), 201)]);

        $this->postJson('api/meta-videos', $this->cuerpo_del_alta())->assertStatus(409);
        $this->assertSame([], $this->pedidos_al_admin());
    }

    /**
     * 🔴 CA5. Cada parte se reenvía al admin en el acto con el mismo índice, el mismo sha y los mismos bytes, con la clave saliente,
     * y NO queda ningún archivo en `storage/` del ERP.
     *
     * @group meta
     * @test
     */
    public function la_parte_se_reenvia_al_admin_y_no_deja_archivo()
    {
        $this->video_local();
        $this->fake_meta([$this->patron_del_admin('/' . self::UUID . '/partes') => Http::response(['indice' => 1, 'recibidas' => 2], 200)]);

        $antes = $this->archivos_en_storage();

        $respuesta = $this->mandar_parte(self::UUID);

        $respuesta->assertStatus(200);
        $this->assertEquals(1, $respuesta->json('indice'));
        $this->assertEquals(2, $respuesta->json('recibidas'));

        $pedido = $this->pedido_al_admin('POST', '/' . self::UUID . '/partes');
        $this->assertNotNull($pedido, 'Tiene que reenviar la parte a V2.');
        $this->assertSame([self::CLAVE_SALIENTE], $pedido->header('X-Admin-Api-Key'));
        $this->assertTrue($pedido->isMultipart(), 'V2 es multipart.');

        $campos = [];
        foreach ($pedido->data() as $parte) {
            $campos[$parte['name']] = $parte['contents'];
        }

        $this->assertSame('1', (string) $campos['indice']);
        $this->assertSame(self::SHA, $campos['sha256']);
        $this->assertSame(str_repeat('A', 5242880), is_resource($campos['parte']) ? stream_get_contents($campos['parte']) : (string) $campos['parte'], 'Los bytes llegan idénticos.');

        $this->assertSame($antes, $this->archivos_en_storage(), 'El relé no guarda nada en storage/ del ERP.');
    }

    /**
     * Errores de la parte: 5xx o sin conexión → 502 retomable; 4xx del admin pasan; lo inválido ni sale; uuid desconocido o de otro, 404.
     *
     * @group meta
     * @test
     */
    public function los_errores_de_la_parte()
    {
        $this->video_local();

        $ruta = $this->patron_del_admin('/' . self::UUID . '/partes');

        $this->fake_meta([$ruta => Http::response(['error' => 'boom'], 503)]);
        $caida = $this->mandar_parte(self::UUID);
        $caida->assertStatus(502);
        $this->assertTrue($caida->json('retomable'));

        $this->fake_meta_de_nuevo([$ruta => function () {
            throw new ConnectionException('timeout');
        }]);
        $cortada = $this->mandar_parte(self::UUID);
        $cortada->assertStatus(502);
        $this->assertTrue($cortada->json('retomable'));

        $this->fake_meta_de_nuevo([$ruta => Http::response(['code' => 'validacion', 'error' => 'La parte llegó dañada: el sha256 no coincide.', 'campo' => 'sha256'], 422)]);
        $danada = $this->mandar_parte(self::UUID);
        $danada->assertStatus(422);
        $this->assertSame('sha256', $danada->json('campo'));

        $this->fake_meta_de_nuevo([$ruta => Http::response(['code' => 'ya_completo', 'error' => 'El video ya está completo.'], 409)]);
        $completo = $this->mandar_parte(self::UUID);
        $completo->assertStatus(409);
        $this->assertSame('ya_completo', $completo->json('code'));

        // Lo inválido no sale al admin.
        $this->fake_meta_de_nuevo([$ruta => Http::response(['indice' => 0, 'recibidas' => 1], 200)]);
        $this->mandar_parte(self::UUID, ['sha256' => 'xyz'])->assertStatus(422);
        $this->mandar_parte(self::UUID, ['indice' => -1])->assertStatus(422);
        $this->mandar_parte(self::UUID, ['indice' => 3])->assertStatus(422);
        $this->post('api/meta-videos/' . self::UUID . '/partes', ['indice' => 0, 'sha256' => self::SHA], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame([], $this->pedidos_al_admin());

        // Un uuid que no es de este negocio (o no existe) es 404 y no se llama al admin.
        $otro = User::create(['name' => 'Otro', 'email' => 'otro-parte-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);
        $this->video_local(['uuid' => self::UUID_AJENO, 'owner_id' => $otro->id]);

        $this->mandar_parte(self::UUID_AJENO)->assertStatus(404);
        $this->mandar_parte('00000000-0000-4000-8000-000000000000')->assertStatus(404);
        $this->assertSame([], $this->pedidos_al_admin());
    }

    /**
     * Completar (V3): el admin une las partes; la fila pasa a `en_cola` con el sha; si faltan partes el 409 trae cuáles.
     *
     * @group meta
     * @test
     */
    public function completar_pasa_a_en_cola_o_dice_que_partes_faltan()
    {
        $this->video_local();
        $ruta = $this->patron_del_admin('/' . self::UUID . '/completar');

        $this->fake_meta([$ruta => Http::response([
            'code' => 'faltan_partes', 'message' => 'Faltan 1 partes del video.', 'error' => 'Faltan 1 partes del video.', 'faltan' => [2],
        ], 409)]);

        $faltan = $this->postJson('api/meta-videos/' . self::UUID . '/completar');
        $faltan->assertStatus(409);
        $this->assertSame([2], $faltan->json('faltan'));
        $this->assertSame('subiendo', $this->fila_de_video()->estado);

        $this->fake_meta_de_nuevo([$ruta => Http::response(['estado' => 'en_cola', 'sha256' => self::SHA], 200)]);

        $listo = $this->postJson('api/meta-videos/' . self::UUID . '/completar');
        $listo->assertStatus(200);
        $this->assertSame('en_cola', $listo->json('estado'));
        $this->assertSame(self::SHA, $listo->json('sha256'));
        $this->assertSame('en_cola', $listo->json('video.estado'));
        $this->assertSame('en_cola', $this->fila_de_video()->estado);

        $pedido = $this->pedido_al_admin('POST', '/' . self::UUID . '/completar');
        $this->assertSame([self::CLAVE_SALIENTE], $pedido->header('X-Admin-Api-Key'));

        $this->fake_meta_de_nuevo([$ruta => Http::response('', 502)]);
        $caida = $this->postJson('api/meta-videos/' . self::UUID . '/completar');
        $caida->assertStatus(502);
        $this->assertTrue($caida->json('retomable'));
    }

    /**
     * Estado (V4): la fila más lo que dice el admin (qué partes ya tiene) para retomar; si Lucas ya lo editó, la fila se actualiza.
     *
     * @group meta
     * @test
     */
    public function el_detalle_trae_las_partes_recibidas_y_actualiza_la_fila()
    {
        $this->video_local();
        $ruta = $this->patron_del_admin('/' . self::UUID);

        $this->fake_meta([$ruta => Http::response([
            'uuid' => self::UUID, 'estado' => 'subiendo', 'partes_recibidas' => [0, 1], 'editado' => null, 'nota' => null,
        ], 200)]);

        $retomar = $this->getJson('api/meta-videos/' . self::UUID);

        $retomar->assertStatus(200);
        $this->assertSame([0, 1], $retomar->json('partes_recibidas'));
        $this->assertSame(5242880, $retomar->json('parte_bytes'));
        $this->assertSame(3, $retomar->json('partes_totales'));
        $this->assertSame('subiendo', $retomar->json('video.estado'));
        $this->assertNull($retomar->json('editado'));
        $this->assertSame([self::CLAVE_SALIENTE], $this->pedido_al_admin('GET', '/' . self::UUID)->header('X-Admin-Api-Key'));

        $this->fake_meta_de_nuevo([$ruta => Http::response([
            'uuid' => self::UUID, 'estado' => 'rechazado', 'partes_recibidas' => [0, 1, 2], 'editado' => null, 'nota' => 'Se escucha mucho ruido.',
        ], 200)]);

        $rechazado = $this->getJson('api/meta-videos/' . self::UUID);

        $rechazado->assertStatus(200);
        $this->assertSame('rechazado', $rechazado->json('video.estado'));
        $this->assertSame('Se escucha mucho ruido.', $rechazado->json('nota'));
        $this->assertSame('Se escucha mucho ruido.', $rechazado->json('video.nota'));
        $this->assertSame('rechazado', $this->fila_de_video()->estado);

        $this->fake_meta_de_nuevo([$ruta => Http::response(['code' => 'no_existe', 'error' => 'No existe ese video.'], 404)]);
        $this->getJson('api/meta-videos/' . self::UUID)->assertStatus(404);

        $this->fake_meta_de_nuevo([$ruta => Http::response('', 500)]);
        $caido = $this->getJson('api/meta-videos/' . self::UUID);
        $caido->assertStatus(502);
        $this->assertTrue($caido->json('retomable'));

        // Uno que no es de este negocio.
        $this->getJson('api/meta-videos/' . self::UUID_AJENO)->assertStatus(404);
    }

    /**
     * Enlace (V5): la URL firmada del editado para la vista previa; 409 mientras no esté editado.
     *
     * @group meta
     * @test
     */
    public function el_enlace_del_editado_pasa_tal_cual()
    {
        $this->video_local(['estado' => 'editado']);
        $ruta = $this->patron_del_admin('/' . self::UUID . '/enlace');

        $this->fake_meta([$ruta => Http::response(['url' => 'https://api-admin.comerciocity.com/meta-videos/7/editado?signature=abc', 'vence_at' => '2026-12-17T18:00:00-03:00'], 200)]);

        $respuesta = $this->postJson('api/meta-videos/' . self::UUID . '/enlace');

        $respuesta->assertStatus(200);
        $this->assertSame('https://api-admin.comerciocity.com/meta-videos/7/editado?signature=abc', $respuesta->json('url'));
        $this->assertSame('2026-12-17T18:00:00-03:00', $respuesta->json('vence_at'));
        $this->assertSame([self::CLAVE_SALIENTE], $this->pedido_al_admin('POST', '/' . self::UUID . '/enlace')->header('X-Admin-Api-Key'));

        $this->fake_meta_de_nuevo([$ruta => Http::response(['code' => 'no_editado', 'error' => 'El video todavía no está editado.'], 409)]);
        $todavia = $this->postJson('api/meta-videos/' . self::UUID . '/enlace');
        $todavia->assertStatus(409);
        $this->assertSame('El video todavía no está editado.', $todavia->json('error'));

        $this->fake_meta_de_nuevo([$ruta => Http::response('', 500)]);
        $this->postJson('api/meta-videos/' . self::UUID . '/enlace')->assertStatus(502);
    }

    /**
     * 🔴 CA5. Sólo el dueño: un empleado recibe 403 en las seis rutas y el admin no se entera; sin Agentes de IA también 403.
     *
     * @group meta
     * @test
     */
    public function un_empleado_o_un_negocio_sin_agentes_no_puede()
    {
        $this->video_local();
        $this->fake_meta();

        $seis = function () {
            return [
                $this->getJson('api/meta-videos'),
                $this->postJson('api/meta-videos', $this->cuerpo_del_alta()),
                $this->mandar_parte(self::UUID),
                $this->postJson('api/meta-videos/' . self::UUID . '/completar'),
                $this->getJson('api/meta-videos/' . self::UUID),
                $this->postJson('api/meta-videos/' . self::UUID . '/enlace'),
            ];
        };

        $this->quitar_agentes_ia();
        foreach ($seis() as $respuesta) {
            $respuesta->assertStatus(403);
        }

        $this->otorgar_agentes_ia($this->dueno);
        $this->actuar_como_empleado();
        foreach ($seis() as $respuesta) {
            $respuesta->assertStatus(403);
        }

        $this->assertSame([], $this->pedidos_al_admin());
    }

    /**
     * 🔴 CA6. V6: el admin avisa que el video quedó editado (con su tamaño y duración) o rechazado (con la nota). Idempotente;
     * un uuid ajeno es 404; sin clave 401; otro estado, 422.
     *
     * @group meta
     * @test
     */
    public function v6_actualiza_el_estado_y_es_idempotente()
    {
        $this->video_local(['estado' => 'en_cola']);
        $ruta = 'api/admin-sync/meta-videos/' . self::UUID . '/estado';
        $clave = ['X-Admin-Api-Key' => self::CLAVE_ENTRANTE];

        $editado = $this->postJson($ruta, ['estado' => 'editado', 'bytes' => 9000000, 'duracion_segundos' => 42], $clave);

        $editado->assertStatus(200);
        $this->assertTrue($editado->json('ok'));

        $fila = $this->fila_de_video();
        $this->assertSame('editado', $fila->estado);
        $this->assertSame(9000000, (int) $fila->editado_bytes);
        $this->assertSame(42, (int) $fila->editado_duracion_segundos);

        // El mismo aviso otra vez (el reintento del admin) no rompe ni cambia nada.
        $this->postJson($ruta, ['estado' => 'editado', 'bytes' => 9000000, 'duracion_segundos' => 42], $clave)->assertStatus(200);
        $this->assertSame('editado', $this->fila_de_video()->estado);
        $this->assertSame(1, DB::table('meta_videos')->count());

        $rechazado = $this->postJson($ruta, ['estado' => 'rechazado', 'nota' => 'No se escucha bien.'], $clave);

        $rechazado->assertStatus(200);
        $this->assertSame('rechazado', $this->fila_de_video()->estado);
        $this->assertSame('No se escucha bien.', $this->fila_de_video()->nota);

        // Estado inválido.
        $this->postJson($ruta, ['estado' => 'borrado'], $clave)->assertStatus(422);
        $this->assertSame('rechazado', $this->fila_de_video()->estado);

        // Un uuid que no es de este ERP.
        $this->postJson('api/admin-sync/meta-videos/' . self::UUID_AJENO . '/estado', ['estado' => 'editado'], $clave)->assertStatus(404);

        // Sin clave (o con otra): 401, incluso con la verificación global apagada.
        $this->postJson($ruta, ['estado' => 'editado'])->assertStatus(401);
        $this->postJson($ruta, ['estado' => 'editado'], ['X-Admin-Api-Key' => 'otra-clave'])->assertStatus(401);
    }

    /**
     * Las tablas: columnas, índices cortos, sin claves foráneas, defaults y el scope estándar; `meta_publicaciones` suma el
     * tipo de contenido (imagen por defecto) y el uuid del video.
     *
     * @group meta
     * @test
     */
    public function las_tablas_cumplen_las_reglas_de_migracion()
    {
        $this->assertTrue(Schema::hasTable('meta_videos'));

        foreach ([
            'id', 'owner_id', 'uuid', 'meta_guion_id', 'nombre_archivo', 'mime', 'bytes', 'parte_bytes', 'partes_totales', 'estado', 'etapa', 'nota',
            'editado_bytes', 'editado_duracion_segundos', 'meta_ad_video_id', 'created_at', 'updated_at',
        ] as $columna) {
            $this->assertTrue(Schema::hasColumn('meta_videos', $columna), 'Falta meta_videos.' . $columna);
        }

        $indices = array_map(function ($fila) {
            return $fila->Key_name;
        }, DB::select('SHOW INDEX FROM meta_videos'));
        $this->assertContains('mvi_owner_idx', $indices);
        $this->assertContains('mvi_uuid_idx', $indices);

        foreach (['meta_videos', 'meta_publicaciones'] as $tabla) {
            $claves = DB::select(
                'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
                [$tabla]
            );
            $this->assertSame([], $claves, $tabla . ': las migraciones nuevas no llevan claves foráneas.');
        }

        $this->video_local();
        $this->assertSame('subiendo', DB::table('meta_videos')->value('estado'));

        $this->assertTrue(Schema::hasColumn('meta_publicaciones', 'tipo_contenido'));
        $this->assertTrue(Schema::hasColumn('meta_publicaciones', 'meta_video_uuid'));

        // Una publicación de imagen de las de siempre sigue naciendo como `imagen`.
        $id = $this->publicacion_en_la_base();
        $this->assertSame('imagen', $this->publicacion($id)->tipo_contenido);
        $this->assertNull($this->publicacion($id)->meta_video_uuid);

        $modelo = \App\Models\MetaVideo::withAll()->first();
        $this->assertNotNull($modelo, 'Todo modelo nuevo trae scopeWithAll.');
    }

    /**
     * 🔴 La tabla nueva está clasificada en el catálogo del reset (sin eso el reset del cliente se niega). Se conserva: el
     * editado vive en el admin y la fila es el vínculo con la cuenta de Meta del dueño.
     *
     * @group meta
     * @test
     */
    public function la_tabla_esta_clasificada_en_el_catalogo_del_reset()
    {
        $this->assertContains('meta_videos', CatalogoDeTablasDelResetHelper::tablas_clasificadas());
        $this->assertNotContains('meta_videos', CatalogoDeTablasDelResetHelper::tablas_sin_clasificar());
        $this->assertSame([], CatalogoDeTablasDelResetHelper::tablas_duplicadas());
    }
}
