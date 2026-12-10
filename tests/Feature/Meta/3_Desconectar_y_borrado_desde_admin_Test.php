<?php

namespace Tests\Feature\Meta;

use App\Models\PlatformConnector;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-conexion-clientes (10/12/2026) — CA11 y CA12 del plan: desconectar y el borrado ordenado por el admin.
 *
 * Contrato que fija:
 *   - C1 `POST api/integraciones/meta/disconnect` (dueño): revoca los permisos en Meta
 *     (`DELETE me/permissions` con Bearer), deja el conector `sin_conectar` sin token ni selección y cancela las
 *     publicaciones pendientes. Si Graph falla igual desconecta: el dueño no puede quedar atrapado.
 *   - C6 `DELETE api/admin-sync/meta/conexion` (admin → empresa, `admin.api.key:siempre`, header `X-Admin-Api-Key`
 *     = `ADMIN_API_INBOUND_KEY`), body `{"meta_user_id","motivo"}`. Es lo que dispara el callback de borrado de
 *     datos de Meta: borra el token del conector cuyo `platform_user_id` coincide. Responde
 *     `{"ok":true,"borrada":bool,"publicaciones_canceladas":int}`; 401 sin clave; 422 `falta_meta_user_id`.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Desconectar_y_borrado_desde_admin_Test extends MetaTestCase
{
    /** Ruta del borrado ordenado por el admin (C6). */
    const RUTA_BORRADO = 'api/admin-sync/meta/conexion';

    /**
     * Headers del admin con la clave entrante correcta.
     *
     * @return array
     */
    protected function headers_del_admin()
    {
        return ['X-Admin-Api-Key' => self::CLAVE_ENTRANTE];
    }

    /**
     * 🔴 CA11. Desconectar revoca en Meta (`DELETE me/permissions` con el token del comercio en `Authorization:
     * Bearer`), deja el conector `sin_conectar` sin token ni selección y cancela lo pendiente sin tocar lo ya
     * publicado.
     *
     * @group meta
     * @test
     */
    public function desconectar_revoca_y_cancela()
    {
        $conector = $this->conector_meta_conectado();
        $pendiente = $this->publicacion_en_la_base(['estado' => 'pendiente']);
        $publicada = $this->publicacion_en_la_base(['estado' => 'publicada', 'programada_para' => null]);

        $this->fake_meta([
            $this->patron_graph('me/permissions*') => Http::response(['success' => true], 200),
        ]);

        $respuesta = $this->postJson('api/integraciones/meta/disconnect');

        $respuesta->assertStatus(200);
        $this->assertSame('sin_conectar', $respuesta->json('conexion.estado'));
        $this->assertStringNotContainsString(self::TOKEN, $respuesta->getContent());

        $conector = $conector->fresh();
        $this->assertSame(PlatformConnector::STATUS_SIN_CONECTAR, $conector->status);
        $this->assertNull($conector->access_token);
        $this->assertNull($this->fila_cruda_del_conector($conector->id)->access_token, 'No queda el token cifrado en la base.');

        $extra = $conector->extra_config ?: [];
        foreach (['pagina_id', 'instagram_id', 'cuenta_publicitaria_id'] as $llave) {
            $this->assertEmpty($extra[$llave] ?? null, 'Desconectar borra la selección (' . $llave . ').');
        }

        $revocacion = $this->pedido_a('DELETE', 'me/permissions');
        $this->assertNotNull($revocacion, 'Tiene que revocar los permisos en Meta (DELETE me/permissions).');
        $this->assertSame(self::TOKEN, $this->bearer_de($revocacion));

        $this->assertSame('cancelada', $this->publicacion($pendiente)->estado);
        $this->assertSame('publicada', $this->publicacion($publicada)->estado, 'Lo ya publicado no se toca.');
    }

    /**
     * 🔴 CA11. Aunque Graph rechace la revocación (token ya vencido, Meta caído) el comercio queda desconectado.
     *
     * @group meta
     * @test
     */
    public function desconectar_aunque_graph_falle()
    {
        $conector = $this->conector_meta_conectado();
        $pendiente = $this->publicacion_en_la_base(['estado' => 'pendiente']);

        $this->fake_meta([
            $this->patron_graph('me/permissions*') => Http::response($this->error_de_graph(190, 'token vencido'), 400),
        ]);

        $respuesta = $this->postJson('api/integraciones/meta/disconnect');

        $respuesta->assertStatus(200);
        $this->assertSame('sin_conectar', $respuesta->json('conexion.estado'));
        $this->assertSame(PlatformConnector::STATUS_SIN_CONECTAR, $conector->fresh()->status);
        $this->assertNull($conector->fresh()->access_token);
        $this->assertSame('cancelada', $this->publicacion($pendiente)->estado);
    }

    /**
     * 🔴 CA12. El admin ordena borrar la conexión del `meta_user_id` 777: el conector queda sin token, las
     * publicaciones pendientes se cancelan y la respuesta cuenta qué pasó.
     *
     * @group meta
     * @test
     */
    public function admin_borra_por_meta_user_id()
    {
        $conector = $this->conector_meta_conectado();
        $this->publicacion_en_la_base(['estado' => 'pendiente']);
        $this->fake_meta();

        $respuesta = $this->deleteJson(
            self::RUTA_BORRADO,
            ['meta_user_id' => self::META_USER_ID, 'motivo' => 'borrado_de_datos'],
            $this->headers_del_admin()
        );

        $respuesta->assertStatus(200);
        $this->assertSame(['ok' => true, 'borrada' => true, 'publicaciones_canceladas' => 1], $respuesta->json());

        $conector = $conector->fresh();
        $this->assertNull($conector->access_token);
        $this->assertNull($this->fila_cruda_del_conector($conector->id)->access_token);
        $this->assertNotSame(PlatformConnector::STATUS_CONECTADO, $conector->status);
    }

    /**
     * 🔴 CA12. Un `meta_user_id` que no es de este comercio no borra nada: `borrada:false`, token intacto.
     *
     * @group meta
     * @test
     */
    public function admin_otro_meta_user_id_no_borra()
    {
        $conector = $this->conector_meta_conectado();
        $pendiente = $this->publicacion_en_la_base(['estado' => 'pendiente']);
        $this->fake_meta();

        $respuesta = $this->deleteJson(
            self::RUTA_BORRADO,
            ['meta_user_id' => '999', 'motivo' => 'desautorizacion'],
            $this->headers_del_admin()
        );

        $respuesta->assertStatus(200);
        $this->assertFalse($respuesta->json('borrada'));
        $this->assertTrue($respuesta->json('ok'));

        $this->assertSame(self::TOKEN, $conector->fresh()->access_token, 'El token de otro usuario de Meta no se toca.');
        $this->assertSame(PlatformConnector::STATUS_CONECTADO, $conector->fresh()->status);
        $this->assertSame('pendiente', $this->publicacion($pendiente)->estado);
    }

    /**
     * 🔴 CA12. Sin la clave del admin, 401 (la puerta es `admin.api.key:siempre`: no depende del tri-estado); con
     * la clave pero sin `meta_user_id`, 422 `falta_meta_user_id`. En ningún caso se borra nada.
     *
     * @group meta
     * @test
     */
    public function admin_sin_clave_401()
    {
        $conector = $this->conector_meta_conectado();
        $this->fake_meta();

        $this->deleteJson(self::RUTA_BORRADO, ['meta_user_id' => self::META_USER_ID, 'motivo' => 'borrado_de_datos'])
            ->assertStatus(401);

        $this->deleteJson(
            self::RUTA_BORRADO,
            ['meta_user_id' => self::META_USER_ID, 'motivo' => 'borrado_de_datos'],
            ['X-Admin-Api-Key' => 'clave-equivocada']
        )->assertStatus(401);

        $sin_id = $this->deleteJson(self::RUTA_BORRADO, ['motivo' => 'borrado_de_datos'], $this->headers_del_admin());
        $sin_id->assertStatus(422);
        $sin_id->assertJsonPath('error', 'falta_meta_user_id');

        $this->assertSame(self::TOKEN, $conector->fresh()->access_token, 'Ninguno de los tres pedidos borra nada.');
    }
}
