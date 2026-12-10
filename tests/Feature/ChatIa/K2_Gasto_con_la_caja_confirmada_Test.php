<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\caja\CajaAperturaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Caja;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\DefaultPaymentMethodCaja;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseConcept;
use App\Models\MovimientoCaja;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261210 (K2) — carga de gastos: una sola fuente de cajas y la caja que la persona confirmó.
 *
 * EL CASO REAL (Ferre Total): el dueño pidió cargar un gasto de $160.812,95 pagado por Mercado Pago. El asistente ofreció
 * cajas con nombres distintos en distintos turnos, dijo que «Mercado Pago no aparece entre los métodos habilitados», el dueño
 * confirmó «MOSTRADOR 1 GALICIA TRANSFERENCIA» y la tarjeta salió «pagado con Mercado Pago, desde la caja MOSTRADOR 1 QR MERCADO
 * PAGO»: el sistema aplicó en silencio la caja por defecto del método.
 *
 * Lo que fija este archivo (sólo criterio de Gastos):
 *  - las listas de cajas que ve el modelo traen qué métodos acepta cada una (`acepta`) y son todas la misma estructura;
 *  - la caja que la persona nombró no se cambia por la de por defecto: si no coincide, el error lo dice antes de armar la tarjeta;
 *  - una caja que no acepta el método se dice antes de la tarjeta;
 *  - si el sistema eligió la caja por defecto habiendo alternativas, la tarjeta lo dice (el renglón Pago no cambia de formato).
 *
 * Ningún test sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class K2_Gasto_con_la_caja_confirmada_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** Nombres de las tres cajas del caso real. */
    const EFECTIVO = 'MOSTRADOR 1 EFECTIVO';
    const GALICIA  = 'MOSTRADOR 1 GALICIA TRANSFERENCIA';
    const QR       = 'MOSTRADOR 1 QR MERCADO PAGO';

    /** @var array<string,\App\Models\Caja> Las cajas del escenario, por nombre. */
    protected $cajas = [];

    /** @var \App\Models\ExpenseConcept */
    protected $concepto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        // En «cauteloso» la tarjeta espera el sí: se ve qué se propone ANTES de crear nada.
        \App\Models\User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);
        $this->dueno = $this->dueno->fresh();
        $this->actuar_como($this->dueno);

        $categoria      = ExpenseCategory::create(['name' => 'Servicios K2', 'user_id' => $this->dueno->id]);
        $this->concepto = ExpenseConcept::create(['name' => 'Internet K2', 'user_id' => $this->dueno->id, 'expense_category_id' => $categoria->id, 'num' => 1]);
    }

    /** Un método de pago del catálogo global, por nombre. */
    protected function metodo($nombre)
    {
        return CurrentAcountPaymentMethod::where('name', $nombre)->first();
    }

    /**
     * Arma el negocio del caso: tres cajas abiertas y la caja por defecto de Mercado Pago = QR.
     *
     * @param  array|null  $galicia_acepta  null = sin filas en el pivote (acepta todos); si no, nombres de métodos que acepta.
     * @return void
     */
    protected function escenario($galicia_acepta = null)
    {
        $efectivo = $this->caja(self::EFECTIVO, ['Efectivo']);
        $galicia  = $this->caja(self::GALICIA, $galicia_acepta);
        $qr       = $this->caja(self::QR, ['Mercado Pago']);

        $this->cajas = [self::EFECTIVO => $efectivo, self::GALICIA => $galicia, self::QR => $qr];

        DefaultPaymentMethodCaja::create([
            'caja_id'                          => $qr->id,
            'current_acount_payment_method_id' => $this->metodo('Mercado Pago')->id,
            'address_id'                       => null,
            'employee_id'                      => null,
            'user_id'                          => $this->dueno->id,
        ]);
    }

    /**
     * Una caja del negocio, abierta, con los métodos que acepta (null = ninguno cargado = acepta todos).
     *
     * @param  string  $nombre
     * @param  array|null  $acepta
     * @param  bool  $abierta
     * @return \App\Models\Caja
     */
    protected function caja($nombre, $acepta, $abierta = true)
    {
        $caja = Caja::create(['name' => $nombre, 'user_id' => $this->dueno->id, 'num' => Caja::where('user_id', $this->dueno->id)->count() + 1]);

        if ($abierta) {
            (new CajaAperturaHelper($caja->id))->abrir_caja();
        }

        if (!is_null($acepta)) {
            $ids = [];
            foreach ($acepta as $nombre_del_metodo) {
                $ids[] = $this->metodo($nombre_del_metodo)->id;
            }
            $caja->current_acount_payment_methods()->sync($ids);
        }

        return $caja->fresh();
    }

    /** Una conversación del dueño con el último mensaje de la persona y su assistant 'pendiente'. */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /** Una herramienta por el despacho real, decodificada. */
    protected function herramienta($nombre, $conversation, $assistant, array $input = [])
    {
        $resultado = HerramientasDeCarga::ejecutar($nombre, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /** proponer_gasto de $160.812,95 por Mercado Pago, con o sin caja. */
    protected function gasto_mercado_pago($conversation, $assistant, $caja_id = null)
    {
        $fila = ['metodo_de_pago_id' => $this->metodo('Mercado Pago')->id];

        if (!is_null($caja_id)) {
            $fila['caja_id'] = $caja_id;
        }

        return $this->herramienta('proponer_gasto', $conversation, $assistant, [
            'subcategoria_id' => $this->concepto->id,
            'monto'           => 160812.95,
            'pagos'           => [$fila],
        ]);
    }

    /** Valor de un renglón de la presentación de la tarjeta. */
    protected function renglon($tarjeta_id, $etiqueta)
    {
        $presentacion = AiMessageAction::find($tarjeta_id)->presentacion;

        foreach ($presentacion['renglones'] as $renglon) {
            if ($renglon['etiqueta'] === $etiqueta) {
                return $renglon['valor'];
            }
        }

        return null;
    }

    /** Busca una caja por nombre dentro de una lista de opciones de caja. */
    protected function opcion_por_nombre(array $cajas, $nombre)
    {
        foreach ($cajas as $caja) {
            if ($caja['nombre'] === $nombre) {
                return $caja;
            }
        }

        return null;
    }

    /** Confirma la tarjeta por el endpoint real. */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta.';
        $assistant->estado    = 'listo';
        $assistant->save();

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * 🔴 CA6 — Una sola fuente: consultar_opciones_de_carga trae cada caja con lo que acepta, Mercado Pago figura usable, la
     * respuesta de error de proponer_gasto trae la MISMA estructura de caja y las descripciones de la herramienta mandan a
     * consultar_opciones_de_carga y nombran `acepta`.
     *
     * @test
     */
    public function ca6_una_sola_forma_de_caja_con_los_metodos_que_acepta()
    {
        $this->escenario(null);
        $cerrada = $this->caja('MOSTRADOR 2 CERRADA K2', null, false);

        list($conversation, $assistant) = $this->conversacion('Cargame un gasto de 160812,95 pagado por Mercado Pago');

        $opciones = $this->herramienta('consultar_opciones_de_carga', $conversation, $assistant);

        $qr      = $this->opcion_por_nombre($opciones['cajas'], self::QR);
        $galicia = $this->opcion_por_nombre($opciones['cajas'], self::GALICIA);
        $this->assertNotNull($qr, 'La caja QR tiene que estar entre las opciones.');
        $this->assertNotNull($galicia, 'Galicia tiene que estar entre las opciones.');
        $this->assertArrayHasKey('acepta', $qr, 'Cada caja tiene que decir qué métodos acepta.');
        $this->assertSame(['Mercado Pago'], $qr['acepta'], 'QR acepta sólo Mercado Pago.');
        $this->assertSame('todos', $galicia['acepta'], 'Una caja sin métodos cargados acepta todos.');

        $mercado_pago = null;
        foreach ($opciones['metodos_de_pago'] as $metodo) {
            if ($metodo['nombre'] === 'Mercado Pago') {
                $mercado_pago = $metodo;
            }
        }
        $this->assertNotNull($mercado_pago);
        $this->assertTrue($mercado_pago['se_puede_usar'], 'Mercado Pago se puede usar: el asistente no puede decir que no está habilitado.');

        // La respuesta de error de proponer_gasto trae las cajas con la misma forma (para la misma caja, el mismo item).
        $error = $this->gasto_mercado_pago($conversation, $assistant, $cerrada->id);
        $this->assertFalse($error['ok']);
        $this->assertArrayHasKey('cajas', $error['opciones']);
        $qr_del_error = $this->opcion_por_nombre($error['opciones']['cajas'], self::QR);
        $this->assertNotNull($qr_del_error);
        $this->assertSame($qr, $qr_del_error, 'La caja tiene el mismo item en las dos fuentes.');

        // Las descripciones de la herramienta mandan a la fuente única y nombran `acepta`.
        $proponer_gasto = null;
        foreach (HerramientasDeCarga::definiciones() as $herramienta) {
            if ($herramienta['name'] === 'proponer_gasto') {
                $proponer_gasto = $herramienta;
            }
        }
        $this->assertNotNull($proponer_gasto);
        $descripcion_de_caja = $proponer_gasto['input_schema']['properties']['pagos']['items']['properties']['caja_id']['description'];
        foreach ([$proponer_gasto['description'], $descripcion_de_caja] as $texto) {
            $this->assertStringContainsString('consultar_opciones_de_carga', $texto);
            $this->assertStringContainsString('acepta', $texto);
        }
    }

    /**
     * 🔴 CA7 — El caso real: la persona escribió «MOSTRADOR 1 GALICIA TRANSFERENCIA» y el modelo propone Mercado Pago SIN caja:
     * hoy la tarjeta sale con la QR de por defecto. Tiene que ser un error que nombre la caja de la persona y su id, sin tarjeta.
     *
     * @test
     */
    public function ca7_la_caja_que_nombro_la_persona_no_se_cambia_por_la_de_defecto()
    {
        $this->escenario(null);

        list($conversation, $assistant) = $this->conversacion(self::GALICIA);

        $respuesta = $this->gasto_mercado_pago($conversation, $assistant);

        $this->assertFalse($respuesta['ok'], 'No se arma la tarjeta con otra caja: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString(self::GALICIA, $respuesta['error']);
        $this->assertStringContainsString('caja_id ' . $this->cajas[self::GALICIA]->id, $respuesta['error']);
        $this->assertSame(0, AiMessageAction::where('ai_message_id', $assistant->id)->count(), 'No se creó ninguna tarjeta.');
    }

    /**
     * 🔴 CA8 — Con la caja confirmada (caja_id = Galicia) la tarjeta la usa y, al confirmar por el endpoint real, el gasto
     * mueve ESA caja y no la QR.
     *
     * @test
     */
    public function ca8_con_la_caja_confirmada_el_gasto_mueve_esa_caja()
    {
        $this->escenario(null);
        $galicia = $this->cajas[self::GALICIA];
        $qr      = $this->cajas[self::QR];

        list($conversation, $assistant) = $this->conversacion(self::GALICIA);

        $respuesta = $this->gasto_mercado_pago($conversation, $assistant, $galicia->id);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $pago = (string) $this->renglon($respuesta['tarjeta_id'], 'Pago');
        $this->assertSame('Mercado Pago · ', substr($pago, 0, strlen('Mercado Pago · ')), 'El renglón Pago conserva el formato <método> · <monto> → <caja>.');
        $this->assertSame('→ ' . self::GALICIA, substr($pago, -strlen('→ ' . self::GALICIA)));

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);
        $this->assertSame((int) $galicia->id, (int) $tarjeta->datos['payment_methods'][0]['caja_id']);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $gasto = Expense::where('user_id', $this->dueno->id)->where('expense_concept_id', $this->concepto->id)->first();
        $this->assertNotNull($gasto, 'Se registró el gasto.');
        $gasto->load('current_acount_payment_methods');
        $this->assertSame((int) $galicia->id, (int) $gasto->current_acount_payment_methods[0]->pivot->caja_id);

        $en_galicia = MovimientoCaja::where('expense_id', $gasto->id)->where('caja_id', $galicia->id)->get();
        $this->assertCount(1, $en_galicia, 'Hay un movimiento en Galicia.');
        $this->assertEqualsWithDelta(160812.95, (float) $en_galicia[0]->egreso, 0.01);
        $this->assertSame(0, MovimientoCaja::where('expense_id', $gasto->id)->where('caja_id', $qr->id)->count(), 'Nada en la QR.');
    }

    /**
     * 🔴 CA9 — Galicia acepta sólo Transferencia: (a) pedirla para Mercado Pago es un error que nombra la caja que sí lo acepta;
     * (b) sin caja_id, con la persona habiendo escrito Galicia, es el mismo error (no la tarjeta con la QR).
     *
     * @test
     */
    public function ca9_una_caja_que_no_acepta_el_metodo_se_dice_antes_de_la_tarjeta()
    {
        $this->escenario(['Transferencia']);
        $galicia = $this->cajas[self::GALICIA];

        // (a) caja_id explícito que no acepta el método.
        list($conversation, $assistant) = $this->conversacion('Cargá el gasto de internet por Mercado Pago');

        $respuesta = $this->gasto_mercado_pago($conversation, $assistant, $galicia->id);

        $this->assertFalse($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('no acepta Mercado Pago', $respuesta['error']);
        $this->assertStringContainsString(self::QR, $respuesta['error'], 'El error nombra la caja que sí acepta el método.');
        $this->assertSame(0, AiMessageAction::where('ai_message_id', $assistant->id)->count());

        // (b) sin caja_id, pero la persona había escrito la caja que no acepta el método.
        list($conversation_b, $assistant_b) = $this->conversacion(self::GALICIA);

        $respuesta_b = $this->gasto_mercado_pago($conversation_b, $assistant_b);

        $this->assertFalse($respuesta_b['ok'], json_encode($respuesta_b, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('no acepta Mercado Pago', $respuesta_b['error']);
        $this->assertSame(0, AiMessageAction::where('ai_message_id', $assistant_b->id)->count());
    }

    /**
     * 🔴 CA10 — Caja elegida por el sistema, dicha: sin caja nombrada y con alternativas (Galicia acepta todos) la tarjeta usa la
     * QR de por defecto y lo avisa en `presentacion.aviso`; sin alternativa (sólo la QR acepta Mercado Pago) no hay aviso.
     *
     * @test
     */
    public function ca10_la_caja_por_defecto_con_alternativas_se_avisa_en_la_tarjeta()
    {
        // Con alternativa: Galicia acepta todos los métodos.
        $this->escenario(null);

        list($conversation, $assistant) = $this->conversacion('Cargame el gasto de internet por Mercado Pago');

        $respuesta = $this->gasto_mercado_pago($conversation, $assistant);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $pago = (string) $this->renglon($respuesta['tarjeta_id'], 'Pago');
        $this->assertSame('→ ' . self::QR, substr($pago, -strlen('→ ' . self::QR)), 'El renglón Pago sigue con el formato <método> · <monto> → <caja>.');

        $aviso = (string) AiMessageAction::find($respuesta['tarjeta_id'])->presentacion['aviso'];
        $this->assertStringContainsString(self::QR, $aviso);
        $this->assertStringContainsString('caja por defecto', $aviso);

        // Sin alternativa: sólo la QR acepta Mercado Pago → no hay nada que avisar.
        $this->cajas[self::GALICIA]->current_acount_payment_methods()->sync([$this->metodo('Transferencia')->id]);

        list($conversation_b, $assistant_b) = $this->conversacion('Cargame el gasto de internet por Mercado Pago');

        $respuesta_b = $this->gasto_mercado_pago($conversation_b, $assistant_b);

        $this->assertTrue($respuesta_b['ok'], json_encode($respuesta_b, JSON_UNESCAPED_UNICODE));
        $this->assertNull(AiMessageAction::find($respuesta_b['tarjeta_id'])->presentacion['aviso'], 'Con una sola caja posible no hay aviso.');
    }
}
