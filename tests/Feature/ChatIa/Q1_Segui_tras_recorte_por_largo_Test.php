<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\SeguiTrasUnCorteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TextoFinalIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261214-b, Q1-C — el «seguí» después de una respuesta recortada por LARGO.
 *
 * 🔴 EL CASO REAL (Servian, conv 4, msgs 26, 32 y 34): el modelo llegó al máximo de salida armando el pedido a proveedores, la respuesta
 * se recortó con «La respuesta era más larga y la recorté… Escribime «seguí» y continúo desde acá.» y el «seguí» del dueño no recibió
 * ninguna ayuda: SeguiTrasUnCorteIaHelper sólo reconocía el corte por falla de conexión («No llegué a terminar esta respuesta»), así que
 * el modelo volvía a intentar lo mismo (mandar las filas a mano) y se recortaba otra vez. Lo que el modelo había consultado en ese turno
 * tampoco viaja en el historial: sólo viaja el texto.
 *
 * Lo que se fija (CA9 del PLAN):
 *  - recortada por largo + «seguí» → nota que dice «por LARGO», nombra `exportar_pedido_de_reposicion`, cita el pedido y NO habla de una
 *    «falla de conexión»;
 *  - cortada por falla de conexión («No llegué a terminar…») → la nota de siempre, sin tocar (sin «por LARGO»);
 *  - un assistant normal → sin nota (null).
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class Q1_Segui_tras_recorte_por_largo_Test extends TestCase
{
    use DatabaseTransactions;

    /** El pedido del caso real (el que se cita en la nota). */
    const PEDIDO = 'armame el pedido para comprar a cada proveedor en base a lo vendido en noviembre';

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->comercio = User::create([
            'name'     => 'Comercio seguí Q1',
            'email'    => 'segui-q1-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);
    }

    /**
     * Un mensaje de la conversación.
     *
     * @param  AiConversation  $conversation
     * @param  string  $rol
     * @param  string|null  $contenido
     * @param  string  $estado
     * @param  array  $extra
     * @return AiMessage
     */
    protected function mensaje(AiConversation $conversation, $rol, $contenido, $estado = 'listo', array $extra = [])
    {
        return AiMessage::create(array_merge([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => $rol,
            'contenido'            => $contenido,
            'estado'               => $estado,
            'acciones_habilitadas' => false,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ], $extra));
    }

    /**
     * La escena: el pedido, la respuesta del asistente con el contenido dado, el «seguí» y el assistant que se está generando.
     *
     * @param  string  $respuesta_anterior  Lo que quedó guardado como respuesta del asistente.
     * @param  array  $extra  Columnas de más del assistant anterior (p. ej. `error_mensaje`).
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function escena($respuesta_anterior, array $extra = [])
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
            'origen'       => AiConversation::ORIGEN_WHATSAPP,
        ]);

        $this->mensaje($conversation, 'user', self::PEDIDO);
        $this->mensaje($conversation, 'assistant', $respuesta_anterior, 'listo', $extra);
        $this->mensaje($conversation, 'user', 'segui');

        return [$conversation, $this->mensaje($conversation, 'assistant', null, 'pendiente')];
    }

    /**
     * 🔴 CA9: la respuesta recortada por largo + «seguí» lleva la nota del corte por LARGO.
     *
     * @test
     */
    public function el_segui_despues_de_un_recorte_por_largo_lleva_la_nota_del_largo()
    {
        $recortada = "Taranto: BUJIA NGK PALIO x 4\nExpoyer: CORREA 6PK-1824 x 2\n\n" . TextoFinalIaHelper::AVISO_DE_RESPUESTA_RECORTADA;

        list($conversation, $contestando) = $this->escena($recortada);

        $nota = SeguiTrasUnCorteIaHelper::nota($conversation, $contestando);

        $this->assertNotNull($nota, 'El recorte por largo es un corte: el «seguí» tiene que recibir la nota.');
        $this->assertStringContainsString('por LARGO', $nota);
        $this->assertStringContainsString('exportar_pedido_de_reposicion', $nota, 'Le dice con qué herramienta armar lo largo.');
        $this->assertStringContainsString('armame el pedido', $nota, 'Cita el pedido que se estaba resolviendo.');
        $this->assertStringNotContainsString('falla de conexión', $nota, 'No fue una falla de conexión.');
    }

    /**
     * 🔴 CA9: el corte por falla de conexión («No llegué a terminar esta respuesta») recibe la nota de siempre, sin el motivo del largo.
     *
     * @test
     */
    public function el_corte_por_falla_de_conexion_conserva_su_nota()
    {
        $cortada = "Quedó hecho: lo que alcancé.\n\nNo llegué a terminar esta respuesta. Escribime «seguí» y sigo con lo que falta.";

        list($conversation, $contestando) = $this->escena($cortada, ['error_mensaje' => 'turno sin terminar, se contestó con lo hecho: cURL error 28']);

        $nota = SeguiTrasUnCorteIaHelper::nota($conversation, $contestando);

        $this->assertNotNull($nota);
        $this->assertStringContainsString('una falla de conexión con el proveedor de IA', $nota, 'La nota de hoy, intacta.');
        $this->assertStringNotContainsString('por LARGO', $nota);
        $this->assertStringContainsString('armame el pedido', $nota);
    }

    /**
     * CA9: con un assistant normal (sin ninguna de las dos marcas) el «seguí» es un «seguí» común: sin nota.
     *
     * @test
     */
    public function sin_marca_de_corte_no_hay_nota()
    {
        list($conversation, $contestando) = $this->escena('Taranto necesita 4 bujías y Expoyer 3 artículos. ¿Querés el Excel?');

        $this->assertNull(SeguiTrasUnCorteIaHelper::nota($conversation, $contestando));
    }
}
