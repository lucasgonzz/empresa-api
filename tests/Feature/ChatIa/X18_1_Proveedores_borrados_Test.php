<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PermisosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\CurrentAcount;
use App\Models\PermissionEmpresa;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;

/**
 * Misión asistente-diario-20261218, unidad X1 — TESTS DE ACEPTACIÓN (CA1 a CA5): el asistente encuentra los proveedores
 * BORRADOS, dice cuándo y quién los borró y arma una tarjeta para restaurarlos.
 *
 * EL CASO REAL (Ferre Total, conversación 198): el dueño dijo «se borró el proveedor Ferre Total». El asistente buscó en
 * sus proveedores activos, no lo encontró y no pudo ayudar: los borrados (soft delete) no existían para él. Había
 * otro proveedor activo con casi el mismo nombre.
 *
 * Contrato (PLAN §2 X1 y §6 CA1 a CA5):
 *  - `consultar_proveedores_borrados`: cuándo (`deleted_at`), quién (auditoría) y si ya hay otro activo con el mismo nombre.
 *  - `proponer_restaurar_proveedor`: tarjeta `restaurar_proveedor` que SIEMPRE espera el sí; pide el permiso `provider.delete`.
 *  - Al confirmar se restaura el mismo proveedor (mismo id, misma cuenta corriente).
 *
 * Nombres inventados. Sin red. PHP 7.4.
 *
 * @group chat-ia
 */
class X18_1_Proveedores_borrados_Test extends EmpresaTestCase
{
    use OtorgaAgentesIa;

    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba-x18']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $this->otorgar_agentes_ia($this->dueno);
        $this->poner_confianza(ConfianzaDelAgenteIaHelper::CAUTELOSO);

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Cambia el modo de confianza del dueño y recarga la instancia.
     *
     * @param  string  $modo
     * @return void
     */
    protected function poner_confianza($modo)
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $modo]);

        $this->dueno = User::find($this->dueno->id);
    }

    /**
     * Un proveedor del dueño (o del dueño dado).
     *
     * @param  string  $nombre
     * @param  int|null  $user_id
     * @return \App\Models\Provider
     */
    protected function crear_proveedor($nombre, $user_id = null)
    {
        return Provider::create(['name' => $nombre, 'user_id' => is_null($user_id) ? $this->dueno->id : $user_id]);
    }

    /**
     * Borra un proveedor por el endpoint real, como lo hace la pantalla (queda la fila de auditoría).
     *
     * @param  \App\Models\Provider  $proveedor
     * @return void
     */
    protected function borrar_por_endpoint(Provider $proveedor)
    {
        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');

        $this->deleteJson('api/provider/' . $proveedor->id)->assertStatus(200);

        $this->assertNotNull(Provider::withTrashed()->find($proveedor->id)->deleted_at, 'El endpoint tiene que haber borrado al proveedor.');
    }

    /**
     * Una conversación del panel con el pedido y el assistant pendiente.
     *
     * @param  string  $pedido
     * @param  \App\Models\User|null  $persona  Quien charla (el dueño si no se da).
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function conversacion($pedido, $persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Llama a una herramienta por el despacho real del bucle y devuelve lo que ve el modelo.
     *
     * @param  string  $herramienta
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant
     * @param  array  $input
     * @return array
     */
    protected function llamar($herramienta, $conversation, $assistant, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar($herramienta, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        $cuerpo = json_decode($resultado['content'], true);

        return is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultado['content']];
    }

    /**
     * Confirma una tarjeta por el endpoint real, como el botón de la pantalla.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant
     * @param  int  $tarjeta_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        Auth::forgetGuards();
        $this->actingAs(User::find($this->dueno->id), 'web');

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * La tarjeta como texto (título, renglones y aviso), para buscar lo que ve la persona.
     *
     * @param  int  $tarjeta_id
     * @return string
     */
    protected function tarjeta_como_texto($tarjeta_id)
    {
        return json_encode(AiMessageAction::find($tarjeta_id)->presentacion, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Cuántas tarjetas hay en la conversación.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @return int
     */
    protected function tarjetas_en($conversation)
    {
        return AiMessageAction::where('ai_conversation_id', $conversation->id)->count();
    }

    /**
     * Un empleado del dueño con los permisos dados (crea el permiso si la base no lo tiene).
     *
     * @param  array<int,string>  $slugs
     * @return \App\Models\User
     */
    protected function empleado(array $slugs)
    {
        $empleado = User::create([
            'name'             => 'zz-x18 empleado ' . uniqid(),
            'email'            => 'empleado-x18-' . uniqid() . '@test.local',
            'doc_number'       => 'DOC-X18-' . uniqid(),
            'password'         => Hash::make('clave-x18'),
            'visible_password' => 'clave-x18',
            'owner_id'         => $this->dueno->id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {

            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {

                $permiso = PermissionEmpresa::forceCreate(['name' => 'zz-x18 ' . $slug, 'slug' => $slug, 'model_name' => explode('.', $slug)[0]]);
            }

            $ids[] = (int) $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }

    // ---------------------------------------------------------------------
    // CA1 a CA5
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA1: un proveedor borrado por el endpoint aparece con su id, cuándo se borró (`d/m/Y H:i`) y quién (el `actor_name`
     * de la auditoría). Uno activo con otro nombre y uno borrado de otro dueño no aparecen.
     *
     * @test
     */
    public function test_ca1_el_borrado_dice_cuando_y_quien()
    {
        $borrado = $this->crear_proveedor('Ferreteria Patagonia X18');
        $activo  = $this->crear_proveedor('Ferreteria Cuyo X18');

        $otro_dueno = User::create(['name' => 'zz-x18 otro dueno', 'email' => 'otro-dueno-x18-' . uniqid() . '@test.local', 'password' => Hash::make('x')]);
        $ajeno      = $this->crear_proveedor('Ferreteria Patagonia Ajena X18', $otro_dueno->id);
        $ajeno->delete();

        $this->borrar_por_endpoint($borrado);

        $fila = DB::table('audit_logs')
            ->where('auditable_type', Provider::class)
            ->where('auditable_id', $borrado->id)
            ->where('event', 'deleted')
            ->orderBy('id', 'desc')
            ->first();

        $this->assertNotNull($fila, 'La auditoría registró el borrado.');
        $this->assertNotEmpty($fila->actor_name);

        list($conversation, $assistant) = $this->conversacion('Se borró el proveedor Patagonia, ¿cuándo?');

        $respuesta = $this->llamar('consultar_proveedores_borrados', $conversation, $assistant, ['busqueda' => 'Patagonia']);

        $this->assertArrayHasKey('proveedores_borrados', $respuesta, json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $respuesta['proveedores_borrados'], 'El activo y el ajeno no aparecen.');

        $uno = $respuesta['proveedores_borrados'][0];

        $this->assertSame((int) $borrado->id, (int) $uno['id']);
        $this->assertSame('Ferreteria Patagonia X18', $uno['proveedor']);
        $this->assertSame(Provider::withTrashed()->find($borrado->id)->deleted_at->format('d/m/Y H:i'), $uno['borrado_el']);
        $this->assertSame($fila->actor_name, $uno['borrado_por']);
        $this->assertNull($uno['activo_con_el_mismo_nombre']);

        $todos = json_encode($this->llamar('consultar_proveedores_borrados', $conversation, $assistant, ['busqueda' => '']), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString($activo->name, $todos, 'Un proveedor activo no aparece en los borrados.');
        $this->assertStringNotContainsString('Patagonia Ajena', $todos, 'Un proveedor borrado de otro dueño no aparece.');
    }

    /**
     * 🔴 CA2: un proveedor borrado sin fila de auditoría dice «no quedó registrado»; una búsqueda sin coincidencias devuelve
     * la lista vacía y la nota con lo buscado.
     *
     * @test
     */
    public function test_ca2_sin_registro_de_auditoria_y_sin_coincidencias()
    {
        $proveedor = $this->crear_proveedor('Distribuidora Litoral X18');

        // Borrado «por abajo»: sin pasar por los eventos del modelo, no queda fila de auditoría.
        DB::table('providers')->where('id', $proveedor->id)->update(['deleted_at' => '2026-12-10 09:15:00']);

        list($conversation, $assistant) = $this->conversacion('Se borró Litoral');

        $respuesta = $this->llamar('consultar_proveedores_borrados', $conversation, $assistant, ['busqueda' => 'Litoral']);

        $this->assertCount(1, $respuesta['proveedores_borrados']);
        $this->assertSame('no quedó registrado', $respuesta['proveedores_borrados'][0]['borrado_por']);
        $this->assertSame('10/12/2026 09:15', $respuesta['proveedores_borrados'][0]['borrado_el']);

        $nada = $this->llamar('consultar_proveedores_borrados', $conversation, $assistant, ['busqueda' => 'Inexistente Zzz']);

        $this->assertSame([], $nada['proveedores_borrados']);
        $this->assertSame('No hay proveedores borrados que se llamen «Inexistente Zzz».', $nada['nota']);
    }

    /**
     * 🔴 CA3 — EL CASO REAL: «FERRETOTAL X18» borrado y otro «Ferretotal x18 » activo creado después. La consulta avisa del activo y la
     * tarjeta de restaurar dice que ya hay otro con ese nombre.
     *
     * @test
     */
    public function test_ca3_avisa_que_ya_hay_otro_activo_con_el_mismo_nombre()
    {
        $borrado = $this->crear_proveedor('FERRETOTAL X18');
        $this->borrar_por_endpoint($borrado);

        $activo = $this->crear_proveedor('Ferretotal x18 ');

        list($conversation, $assistant) = $this->conversacion('Se borró Ferretotal, recuperalo');

        $consulta = $this->llamar('consultar_proveedores_borrados', $conversation, $assistant, ['busqueda' => 'ferretotal']);

        $this->assertCount(1, $consulta['proveedores_borrados']);
        $this->assertSame((int) $activo->id, (int) $consulta['proveedores_borrados'][0]['activo_con_el_mismo_nombre']['id']);

        $respuesta = $this->llamar('proponer_restaurar_proveedor', $conversation, $assistant, ['proveedor_id' => $borrado->id]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertTrue(!empty($respuesta['ya_hay_otro_activo']));
        $this->assertSame(1, $this->tarjetas_en($conversation), 'Una sola tarjeta.');

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame('restaurar_proveedor', $tarjeta->tipo);
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->estado_guardado());

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']);

        $this->assertStringContainsString('Ya tenés otro proveedor activo llamado', $texto);
        $this->assertStringContainsString((string) $activo->id, $texto, 'La tarjeta dice el N° del activo.');
    }

    /**
     * 🔴 CA4: con el sí (endpoint de confirmar) el proveedor vuelve con su id y su cuenta corriente. Antes del sí sigue borrado.
     *
     * @test
     */
    public function test_ca4_con_el_si_se_restaura_con_su_cuenta_corriente()
    {
        $proveedor = $this->crear_proveedor('Maderera del Sur X18');

        $cuenta = CurrentAcount::forceCreate(['provider_id' => $proveedor->id, 'user_id' => $this->dueno->id, 'debe' => 1500, 'status' => 'pago_from_client']);

        $this->borrar_por_endpoint($proveedor);

        list($conversation, $assistant) = $this->conversacion('Recuperá el proveedor Maderera del Sur');

        $respuesta = $this->llamar('proponer_restaurar_proveedor', $conversation, $assistant, ['proveedor_id' => $proveedor->id]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertFalse(!empty($respuesta['ya_hay_otro_activo']));
        $this->assertNotNull(Provider::withTrashed()->find($proveedor->id)->deleted_at, 'Proponer no restaura.');

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $restaurado = Provider::find($proveedor->id);

        $this->assertNotNull($restaurado, 'El proveedor volvió, con su mismo id.');
        $this->assertNull($restaurado->deleted_at);
        $this->assertSame(1, CurrentAcount::where('provider_id', $proveedor->id)->where('id', $cuenta->id)->count(), 'Su cuenta corriente sigue siendo la misma fila.');

        $consulta = $this->llamar('consultar_proveedores', $conversation, $assistant, ['busqueda' => 'Maderera del Sur']);

        $this->assertStringContainsString('Maderera del Sur X18', json_encode($consulta, JSON_UNESCAPED_UNICODE), 'consultar_proveedores lo vuelve a encontrar.');
    }

    /**
     * 🔴 CA5 (a, b, c): en «directo» la tarjeta igual espera el sí; un empleado sin `provider.delete` recibe el error de permiso y no hay
     * tarjeta; un proveedor activo y uno inexistente dan error claro.
     *
     * @test
     */
    public function test_ca5_nunca_directo_sin_permiso_activo_o_ya_restaurado()
    {
        $borrado = $this->crear_proveedor('Pinturas del Valle X18');
        $this->borrar_por_endpoint($borrado);

        // a) «directo»: espera el sí y el proveedor sigue borrado.
        $this->poner_confianza(ConfianzaDelAgenteIaHelper::DIRECTO);

        list($conversation, $assistant) = $this->conversacion('Restaurá Pinturas del Valle');

        $directo = $this->llamar('proponer_restaurar_proveedor', $conversation, $assistant, ['proveedor_id' => $borrado->id]);

        $this->assertTrue(!empty($directo['ok']), json_encode($directo, JSON_UNESCAPED_UNICODE));
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($directo['tarjeta_id'])->estado_guardado(), 'En directo también espera el sí.');
        $this->assertNotNull(Provider::withTrashed()->find($borrado->id)->deleted_at);

        $this->poner_confianza(ConfianzaDelAgenteIaHelper::CAUTELOSO);

        // b) Un empleado sin `provider.delete`.
        $sin_permiso = $this->empleado(['provider.index', 'provider.update']);

        list($conversation_b, $assistant_b) = $this->conversacion('Restaurá Pinturas del Valle', $sin_permiso);

        $sin = $this->llamar('proponer_restaurar_proveedor', $conversation_b, $assistant_b, ['proveedor_id' => $borrado->id]);

        $this->assertFalse(!empty($sin['ok']));
        $this->assertSame(PermisosIaHelper::mensaje_sin_permiso('restaurar proveedores'), $sin['error']);
        $this->assertSame(0, $this->tarjetas_en($conversation_b));

        // c) Un proveedor activo y uno que no existe.
        $activo = $this->crear_proveedor('Proveedor activo X18');

        list($conversation_c, $assistant_c) = $this->conversacion('Restaurá el activo');

        $no_borrado = $this->llamar('proponer_restaurar_proveedor', $conversation_c, $assistant_c, ['proveedor_id' => $activo->id]);

        $this->assertFalse(!empty($no_borrado['ok']));
        $this->assertSame('Ese proveedor no está borrado.', $no_borrado['error']);

        $inexistente = $this->llamar('proponer_restaurar_proveedor', $conversation_c, $assistant_c, ['proveedor_id' => 99999999]);

        $this->assertFalse(!empty($inexistente['ok']));
        $this->assertSame('No encontré ese proveedor entre los borrados.', $inexistente['error']);
        $this->assertSame(0, $this->tarjetas_en($conversation_c));
    }

    /**
     * 🔴 CA5 (d): si entre proponer y confirmar el proveedor se restauró por otro lado, confirmar da 422 y nada cambia.
     *
     * @test
     */
    public function test_ca5_si_ya_se_restauro_por_otro_lado_confirmar_da_422()
    {
        $proveedor = $this->crear_proveedor('Electricidad Norte X18');
        $this->borrar_por_endpoint($proveedor);

        list($conversation, $assistant) = $this->conversacion('Restaurá Electricidad Norte');

        $respuesta = $this->llamar('proponer_restaurar_proveedor', $conversation, $assistant, ['proveedor_id' => $proveedor->id]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        // Alguien lo restauró desde la Papelera.
        Provider::withTrashed()->find($proveedor->id)->restore();

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(422);

        $this->assertNull(Provider::find($proveedor->id)->deleted_at);
        $this->assertNotSame(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::find($respuesta['tarjeta_id'])->estado_guardado());
    }
}
