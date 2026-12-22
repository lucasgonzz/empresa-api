<?php

namespace Tests\Feature\ChatIa;

use App\Events\ChatIaMensajeActualizado;
use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\LinkDePdfIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\ExtencionEmpresa;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261222 (AA1, CA1 a CA4) — el asistente no manda enlaces mal copiados.
 *
 * El caso real (conversación 163, mensaje 841): el enlace del PDF de una venta salió con el dominio
 * `comeriocity.com` (falta una «c») y el otro enlace del mismo mensaje estaba bien. La herramienta lo había
 * devuelto correcto: el error fue del modelo al copiarlo.
 *
 * Todo pasa por el turno real (`AsistenteIaService::responder()`), con el modelo simulado. Nada sale a la red.
 * PHP 7.4.
 *
 * @group chat-ia
 */
class AA22_1_Enlace_exacto_de_la_herramienta_Test extends TestCase
{
    use DatabaseTransactions;

    /** Clase nueva que pide el plan (todavía no existe en el commit de tests). */
    const HELPER = 'App\\Http\\Controllers\\Helpers\\asistente_ia\\EnlacesExactosIaHelper';

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-aa22',
            'services.deepseek.model'          => 'deepseek-general-aa22',
            'services.deepseek.model_agil'     => 'deepseek-flash-aa22',
            'services.deepseek.model_profundo' => 'deepseek-pro-aa22',
            'services.deepseek.model_vision'   => 'deepseek-vision-aa22',
        ]);

        $this->comercio = User::create([
            'name'         => 'Pescamayorista AA22',
            'company_name' => 'Pescamayorista AA22',
            'email'        => 'aa22-1-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'api_url'      => 'https://api-x.comerciocity.com',
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = ConfianzaDelAgenteIaHelper::CAUTELOSO;
        $this->comercio->save();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first()
            ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        Event::fake([ChatIaMensajeActualizado::class]);
    }

    /**
     * CA1: el modelo escribe el enlace de una venta con `comeriocity` y el otro bien: salen los dos exactos.
     *
     * @test
     */
    public function ca1_host_mal_escrito_vuelve_al_de_la_herramienta()
    {
        list($uno, $link_uno) = $this->venta_con_link(990129);
        list($dos, $link_dos) = $this->venta_con_link(990128);

        $mal_escrito = str_replace('comerciocity.com', 'comeriocity.com', $link_uno);

        $this->assertNotSame($link_uno, $mal_escrito, 'Fixture: el enlace tiene el dominio que se va a romper.');

        $final = $this->turno("Acá van los dos:\n" . $mal_escrito . "\n" . $link_dos, [990129, 990128]);

        $this->assertStringContainsString($link_uno, $final, 'El mal escrito tiene que volver al exacto.');
        $this->assertStringContainsString($link_dos, $final, 'El que estaba bien queda intacto.');
        $this->assertStringNotContainsString('comeriocity', $final);
    }

    /**
     * CA2: el token copiado con un carácter cambiado vuelve al exacto, y dos enlaces parecidos (sólo cambia el
     * id de la venta) se corrigen cada uno al suyo.
     *
     * @test
     */
    public function ca2_token_mal_copiado_y_dos_enlaces_parecidos()
    {
        list($uno, $link_uno) = $this->venta_con_link(990129);
        list($dos, $link_dos) = $this->venta_con_link(990128);

        $token_cambiado = substr($link_uno, 0, -1) . (substr($link_uno, -1) === 'x' ? 'y' : 'x');
        $host_cambiado  = str_replace('comerciocity.com', 'comeriocity.com', $link_dos);

        $final = $this->turno("Venta 990129: " . $token_cambiado . "\nVenta 990128: " . $host_cambiado, [990129, 990128]);

        $this->assertStringContainsString('Venta 990129: ' . $link_uno, $final, 'El token mal copiado vuelve al exacto.');
        $this->assertStringContainsString('Venta 990128: ' . $link_dos, $final, 'Cada uno se corrige al suyo, por la ruta.');
    }

    /**
     * CA3 (negativo, pasa hoy): enlaces externos, enlaces exactos y un host parecido que no es del sistema no se
     * tocan.
     *
     * @test
     */
    public function ca3_enlaces_externos_y_exactos_no_se_tocan()
    {
        list($venta, $link) = $this->venta_con_link(990129);

        $texto = "Pagás acá: https://www.mercadopago.com.ar/checkout/v1/redirect?pref_id=123\n"
            . "El producto: https://ferreteria-ejemplo.com.ar/p/abc\n"
            . "Otro sistema: https://api-otro.comeriocity.com/algo\n"
            . "Tu PDF: " . $link;

        $this->assertSame($texto, $this->turno($texto, [990129]));

        $sin_enlaces = 'Son 145 artículos de Pinturas Sudamericanas.';
        $this->assertSame($sin_enlaces, $this->turno($sin_enlaces, []));
    }

    /**
     * CA3 (helper): el ayudante es conservador y no se rompe con enlaces de más de 255 caracteres.
     *
     * @test
     */
    public function ca3_helper_es_conservador()
    {
        $this->assertTrue(class_exists(self::HELPER), 'Falta la clase EnlacesExactosIaHelper (AA1).');

        $helper = self::HELPER;
        $conocido = 'https://api-x.comerciocity.com/sale/pdf/129?t=TOK129';
        $texto = 'https://www.mercadopago.com.ar/checkout/v1/redirect?pref_id=123 y https://api-x.comeriocity.com/algo y ' . $conocido . '.';

        // El host real no está entre los del sistema: el parecido no se corrige.
        $r = $helper::con_los_enlaces_exactos($texto, [$conocido], ['api-otro.comerciocity.com']);

        $this->assertSame($texto, $r['texto']);
        $this->assertCount(0, $r['cambios']);

        $largo = 'https://ejemplo-externo.com.ar/' . str_repeat('a', 300);
        $r = $helper::con_los_enlaces_exactos('Mirá ' . $largo, [$conocido, $largo . 'b'], ['api-x.comerciocity.com']);

        $this->assertStringStartsWith('Mirá https://', $r['texto']);
    }

    /**
     * CA4: un enlace que ninguna herramienta devolvió, con el host del sistema mal escrito, sale con el real.
     *
     * @test
     */
    public function ca4_host_del_sistema_mal_escrito_sin_herramienta()
    {
        $final = $this->turno('Entrá en https://api-x.comeriocity.com/algo y avisame.', []);

        $this->assertSame('Entrá en https://api-x.comerciocity.com/algo y avisame.', $final);
    }

    // ---------------------------------------------------------------------

    /**
     * Una venta del comercio y el enlace exacto que devuelve la herramienta para ella.
     *
     * @param  int  $numero
     * @return array{0: Sale, 1: string}
     */
    protected function venta_con_link($numero)
    {
        $venta = Sale::create([
            'num'       => $numero,
            'user_id'   => $this->comercio->id,
            'moneda_id' => 1,
            'total'     => 1530,
            'terminada' => 1,
        ]);

        $respuesta = LinkDePdfIaHelper::link((int) $this->comercio->id, $this->conversacion(), 'venta', $numero, null);

        $this->assertTrue(!empty($respuesta['link']), 'Fixture: la herramienta devuelve link: ' . json_encode($respuesta));

        return [$venta, (string) $respuesta['link']];
    }

    /** @return AiConversation */
    protected function conversacion()
    {
        return AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id, 'origen' => 'usuario']);
    }

    /**
     * Un turno real: el modelo pide el link de cada venta (una vuelta) y después contesta el texto dado.
     *
     * @param  string  $texto_final
     * @param  array<int,int>  $numeros  Ventas que consulta con la herramienta.
     * @return string  El texto final de la respuesta (el que el job guarda en `AiMessage::contenido`).
     */
    protected function turno($texto_final, array $numeros)
    {
        $vueltas = 0;
        $usos = [];

        foreach ($numeros as $i => $numero) {
            $usos[] = ['type' => 'tool_use', 'id' => 'toolu_aa22_' . $numero, 'name' => 'consultar_link_de_pdf', 'input' => ['tipo' => 'venta', 'numero' => $numero]];
        }

        // El stub se rearma en cada turno: sin limpiar, ganaría el del turno anterior del mismo test.
        Http::swap(new \Tests\Fakes\HttpFactorySinSalida(app('events')));

        Http::fake(function ($request) use (&$vueltas, $usos, $texto_final) {
            if (strpos($request->url(), 'deepseek') === false) {
                return Http::response(['error' => 'host sin stub'], 500);
            }

            $vueltas++;
            $pide = $vueltas === 1 && count($usos);

            return Http::response([
                'model'       => 'deepseek-flash-aa22',
                'stop_reason' => $pide ? 'tool_use' : 'end_turn',
                'content'     => $pide ? $usos : [['type' => 'text', 'text' => $texto_final]],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200);
        });

        $conversation = $this->conversacion();

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Pasame los PDF', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => false]);

        $texto = (string) (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(count($usos) ? 2 : 1, $vueltas, 'Fixture: el turno hizo las vueltas esperadas.');
        $this->assertNotSame('', $texto, 'Fixture: el turno tiene respuesta.');

        return $texto;
    }
}
