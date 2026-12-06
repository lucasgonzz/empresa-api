<?php

namespace Tests\Feature\ChatIa;

use App\Models\SupportMessage;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261206, unidad U5 (G7, baja) — el pedido a soporte lleva «avisame cuando esté».
 *
 * 🔴 EL CASO REAL (Ferre Total, conv. 126, msj 1034-1035): el dueño escribió «AVISAME CUANDO ESTE ARREGLADO» y el asistente
 * prometió «que te avisen por WhatsApp», un canal que la herramienta no ofrece: `pedir_ayuda_a_soporte` sólo viaja con `detalle` y
 * las últimas vueltas, y no tiene ningún campo para ese pedido.
 *
 * Contrato: propiedad opcional nueva `avisar_cuando_este_resuelto` (bool). Con `true`, el cuerpo del mensaje de soporte trae la
 * línea «La persona pide que le avisen cuando esté resuelto.» antes de «Últimas vueltas…». La descripción manda a decir que soporte
 * le contesta por el chat de Ayuda del sistema y nunca prometer otro canal.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de constructor, readonly,
 * enum ni #[...].
 *
 * @group chat-ia
 */
class U252_Pedido_a_soporte_con_aviso_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** La línea que viaja a soporte cuando la persona pide el aviso. */
    const LINEA_DE_AVISO = 'La persona pide que le avisen cuando esté resuelto.';

    /** Un detalle de ejemplo. */
    const DETALLE = 'La generación de descripciones con IA no reconoce ningún producto; el dueño pide que lo revisen.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        // El admin contesta el inbound de soporte (nada sale a la red).
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
    }

    /**
     * Corre `pedir_ayuda_a_soporte` por el despacho real de las cargas y devuelve el último mensaje de soporte del ticket.
     *
     * @param  array  $extra  Campos extra del input (por ejemplo `avisar_cuando_este_resuelto`).
     * @return SupportMessage
     */
    protected function pedir_y_leer_el_mensaje(array $extra)
    {
        list($conversation, $assistant) = $this->vuelta('Avisame cuando esté arreglado');

        $respuesta = $this->herramienta($conversation, $assistant, 'pedir_ayuda_a_soporte', array_merge(['detalle' => self::DETALLE], $extra));

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $mensaje = SupportMessage::where('support_ticket_id', $respuesta['ticket']['id'])->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje);

        return $mensaje;
    }

    /**
     * 🔴 CA16: con `avisar_cuando_este_resuelto: true` el mensaje de soporte trae la línea de aviso (antes de «Últimas vueltas…»);
     * sin el campo, el cuerpo NO la trae (como hoy).
     *
     * @test
     */
    public function test_el_pedido_lleva_el_aviso()
    {
        $con_aviso = $this->pedir_y_leer_el_mensaje(['avisar_cuando_este_resuelto' => true]);

        $this->assertStringContainsString(self::LINEA_DE_AVISO, $con_aviso->body, 'El aviso viaja a soporte: ' . $con_aviso->body);
        $this->assertStringStartsWith('[Pedido desde el agente personal por', $con_aviso->body);
        $this->assertStringContainsString(self::DETALLE, $con_aviso->body);

        $posicion_del_aviso   = strpos($con_aviso->body, self::LINEA_DE_AVISO);
        $posicion_de_vueltas  = strpos($con_aviso->body, 'Últimas vueltas de la conversación con el agente');

        $this->assertNotFalse($posicion_de_vueltas, 'Las últimas vueltas siguen yendo.');
        $this->assertLessThan($posicion_de_vueltas, $posicion_del_aviso, 'El aviso va antes de «Últimas vueltas…».');

        // Sin el campo, o con false: como hoy.
        $sin_campo = $this->pedir_y_leer_el_mensaje([]);

        $this->assertStringNotContainsString(self::LINEA_DE_AVISO, $sin_campo->body);

        $con_false = $this->pedir_y_leer_el_mensaje(['avisar_cuando_este_resuelto' => false]);

        $this->assertStringNotContainsString(self::LINEA_DE_AVISO, $con_false->body);
    }

    /**
     * CA17: la descripción de la herramienta (la que lee el modelo) nombra `avisar_cuando_este_resuelto` y manda a «nunca prometas
     * otro canal»; el esquema trae la propiedad booleana opcional (no obligatoria).
     *
     * @test
     */
    public function test_descripcion_sin_prometer_otro_canal()
    {
        $definicion = null;

        foreach (HerramientasDeCarga::definiciones() as $candidata) {
            if ($candidata['name'] === 'pedir_ayuda_a_soporte') {
                $definicion = $candidata;
            }
        }

        $this->assertNotNull($definicion, 'Precondición: la herramienta existe.');
        $this->assertStringContainsString('avisar_cuando_este_resuelto', $definicion['description']);
        $this->assertStringContainsString('nunca prometas otro canal', $definicion['description']);

        $propiedades = $definicion['input_schema']['properties'];

        $this->assertArrayHasKey('avisar_cuando_este_resuelto', $propiedades, 'La propiedad nueva está en el esquema.');
        $this->assertSame('boolean', $propiedades['avisar_cuando_este_resuelto']['type']);
        $this->assertNotContains('avisar_cuando_este_resuelto', $definicion['input_schema']['required'], 'Es opcional.');
        $this->assertContains('detalle', $definicion['input_schema']['required']);
    }
}
