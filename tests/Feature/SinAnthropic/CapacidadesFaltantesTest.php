<?php

namespace Tests\Feature\SinAnthropic;

use App\Exceptions\AsistenteIaException;
use App\Models\AiMessage;
use App\Models\AiMessageImagen;
use App\Models\AiTokenUsage;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\Feature\AsistenteWhatsapp\AsistenteWhatsappTestCase;

/**
 * Misión producto-sin-anthropic (8/12/2026), CA2: lo que DeepSeek NO tiene igual que Claude y el comportamiento
 * definido para cada capacidad (PLAN §2): nunca otro proveedor en silencio, nunca Anthropic.
 *
 * Este archivo lo crea U1 con la capacidad que le toca —la TRANSCRIPCIÓN DE FOTOS del asistente (E12/E13), que
 * hasta hoy iba a Haiku de Anthropic fijo: ahora la lee DeepSeek Flash (`model_vision`, el único DeepSeek que
 * ve imágenes; evidencia: api-docs.deepseek.com/quick_start/pricing, "Vision ✓" en Flash, leída el 8/12/2026)
 * con el thinking apagado—. U3 agrega en este mismo archivo las capacidades de sus flujos (PDF como texto, PDF
 * escaneado, búsqueda web rechazada, relectura del escaneo) en métodos propios.
 *
 * 🔴 Ningún test sale a la red: el fake atiende sólo a DeepSeek y a un host de Anthropic lo frena el freno.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class CapacidadesFaltantesTest extends AsistenteWhatsappTestCase
{
    /** Lo que "lee" el modelo con visión en los fakes. */
    const TRANSCRIPCION = 'Botella de aceite de girasol Natura 1,5 L. Código de barras: 7 798111 212032';

    /** @var array<int, array> Los pedidos que salieron: url, headers y body. */
    protected $salidos = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension(self::SLUG_ASISTENTE);

        Storage::fake('local');

        config([
            'services.deepseek.api_key' => 'sk-deepseek-de-prueba',
            'services.openai.api_key'   => null,
        ]);
    }

    /**
     * Guarda una foto (PNG chico) en el mensaje del dueño.
     *
     * @param  \App\Models\AiMessage  $mensaje
     * @return \App\Models\AiMessageImagen
     */
    protected function guardar_foto_del_turno(AiMessage $mensaje)
    {
        $recurso = imagecreatetruecolor(30, 30);
        ob_start();
        imagepng($recurso);
        $binario = ob_get_clean();

        $path = 'asistente_imagenes/' . $this->comercio->id . '/' . $mensaje->id . '/1.webp';

        Storage::disk('local')->put($path, $binario);

        return AiMessageImagen::create([
            'ai_message_id' => $mensaje->id,
            'user_id'       => $this->comercio->id,
            'orden'         => 1,
            'path'          => $path,
            'mime'          => 'image/webp',
            'bytes'         => strlen($binario),
        ]);
    }

    /**
     * Un turno con una foto del dueño, listo para responder.
     *
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function turno_con_una_foto(): array
    {
        $conversation = $this->conversacion_whatsapp();
        $con_foto     = $this->mensaje($conversation, 'user', 'listo', ['contenido' => '¿Qué producto es?']);

        $this->guardar_foto_del_turno($con_foto);

        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Un fake que anota cada pedido y responde: la transcripción (primer pedido) o el fin de turno (los demás).
     * Un host de Anthropic recibe una respuesta de trampa (el freno igual lo detiene).
     *
     * @param  bool  $falla_la_transcripcion
     * @return void
     */
    protected function fingir_transcripcion(bool $falla_la_transcripcion = false): void
    {
        $this->salidos = [];

        Http::swap(new HttpFactorySinSalida(app('events')));

        Http::fake(function ($request) use ($falla_la_transcripcion) {
            $url = (string) $request->url();

            $this->salidos[] = ['url' => $url, 'headers' => $request->headers(), 'body' => $request->data()];

            if (strpos((string) parse_url($url, PHP_URL_HOST), 'anthropic.com') !== false) {
                return Http::response(['content' => [['type' => 'text', 'text' => 'FOTO 1: trampa de Anthropic']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]], 200);
            }

            if (count($this->salidos) === 1 && $falla_la_transcripcion) {
                return Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'falla de prueba']], 500);
            }

            $texto = count($this->salidos) === 1 ? 'FOTO 1: ' . self::TRANSCRIPCION : 'Es un aceite Natura.';

            return Http::response([
                'model'       => 'deepseek-flash',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => $texto]],
                'usage'       => ['input_tokens' => 900, 'output_tokens' => 60],
            ], 200);
        });
    }

    /**
     * CA2: la foto del asistente se transcribe con DeepSeek Flash: POST a `…/anthropic/v1/messages` con
     * `model = deepseek-flash`, thinking apagado, la clave por `Authorization: Bearer`, SIN `x-api-key` ni
     * `anthropic-version`; el consumo queda con `proveedor = deepseek`; y la respuesta del turno no lleva imágenes.
     *
     * @return void
     */
    public function test_foto_del_asistente_va_a_flash(): void
    {
        $this->fingir_transcripcion();

        [$conversation, $assistant] = $this->turno_con_una_foto();

        $this->assertSame('Es un aceite Natura.', (new AsistenteIaService())->responder($conversation, $assistant));

        $this->assertGreaterThanOrEqual(2, count($this->salidos));

        $transcripcion = $this->salidos[0];
        $headers       = array_change_key_case($transcripcion['headers'], CASE_LOWER);

        $this->assertSame('https://api.deepseek.com/anthropic/v1/messages', $transcripcion['url']);
        $this->assertSame('deepseek-flash', $transcripcion['body']['model']);
        $this->assertSame('disabled', $transcripcion['body']['thinking']['type'], 'Leer una foto no necesita razonar: thinking apagado.');
        $this->assertArrayHasKey('authorization', $headers, 'La clave de DeepSeek viaja por Authorization: Bearer.');
        $this->assertSame(['Bearer sk-deepseek-de-prueba'], $headers['authorization']);
        $this->assertArrayNotHasKey('x-api-key', $headers);
        $this->assertArrayNotHasKey('anthropic-version', $headers);
        $this->assertArrayNotHasKey('anthropic-beta', $headers);

        $bloques = json_encode($transcripcion['body']['messages']);

        $this->assertStringContainsString('"type":"image"', (string) $bloques, 'La transcripción SÍ lleva la imagen.');

        foreach (array_slice($this->salidos, 1) as $salido) {
            $this->assertStringNotContainsString('"type":"image"', (string) json_encode($salido['body']['messages']), 'La respuesta del turno va con el texto transcripto, sin imágenes.');
        }

        $fila = AiTokenUsage::where('user_id', $this->comercio->id)->where('proceso', 'chat_transcripcion_foto')->first();

        $this->assertNotNull($fila, 'La transcripción registra su consumo.');
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame('deepseek-flash', $fila->modelo);

        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }

    /**
     * Con una configuración VIEJA (asistente guardado en Claude y clave de Anthropic cargada) la foto igual la lee
     * DeepSeek: ningún pedido a Anthropic.
     *
     * @return void
     */
    public function test_foto_del_asistente_con_configuracion_vieja_no_llama_a_anthropic(): void
    {
        config(['services.anthropic.api_key' => 'sk-ant-de-prueba-vieja']);
        \Illuminate\Support\Facades\DB::table('users')->where('id', $this->comercio->id)->update(['agente_proveedor' => 'anthropic', 'agente_pensamiento' => 'equilibrado']);

        $this->fingir_transcripcion();

        [$conversation, $assistant] = $this->turno_con_una_foto();

        $this->assertSame('Es un aceite Natura.', (new AsistenteIaService())->responder($conversation, $assistant));

        foreach ($this->salidos as $salido) {
            $this->assertStringNotContainsString('anthropic.com', (string) parse_url($salido['url'], PHP_URL_HOST), 'Salió un pedido a ' . $salido['url']);
        }

        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }

    /**
     * Si DeepSeek no puede leer la foto, el turno termina con el error de transcripción existente (no hay otro
     * proveedor al que caer) y el turno no se manda sin leer las imágenes.
     *
     * @return void
     */
    public function test_si_deepseek_no_puede_leer_la_foto_el_turno_falla_claro_y_sin_otro_proveedor(): void
    {
        config(['services.anthropic.api_key' => 'sk-ant-de-prueba-vieja']);

        $this->fingir_transcripcion(true);

        [$conversation, $assistant] = $this->turno_con_una_foto();

        $mensaje = null;

        try {
            (new AsistenteIaService())->responder($conversation, $assistant);
        } catch (AsistenteIaException $e) {
            $mensaje = $e->getMessage();
        }

        $this->assertNotNull($mensaje, 'Sin poder leer las fotos el turno tiene que fallar.');
        $this->assertStringNotContainsString('Haiku', (string) $mensaje, 'El error no nombra a un modelo de Anthropic.');

        foreach ($this->salidos as $salido) {
            $this->assertStringNotContainsString('anthropic.com', (string) parse_url($salido['url'], PHP_URL_HOST));
            $this->assertStringContainsString('deepseek', $salido['url']);
        }

        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }
}
