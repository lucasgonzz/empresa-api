<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261206, unidad U8 (G12, baja) — el catálogo del agente de clientes dice «caja de N».
 *
 * 🔴 EL CASO REAL (Truvari, chat 75, msj 422-426): el cliente preguntó por un vino y el agente dio como precio por UNIDAD el que en
 * realidad es el de la CAJA: la línea del catálogo («- nombre | Precio: $x | Stock | Link | Código | Foto | Ref») no dice la unidad de
 * venta. El asistente del dueño ya la dice con `precio_es_por: caja de N` (`ArticleHelper::presentacion_multiplica_el_precio()`:
 * vinoteca + presentación + precio calculado).
 *
 * Contrato: con vinoteca y una presentación de 2 o más unidades (y precio calculado), la línea del artículo en el catálogo que ve el
 * modelo TERMINA en « | Precio por: caja de N». Sin vinoteca, o con presentación vacía o 1, la línea es idéntica a la de hoy (el sufijo
 * va al final, no junto al precio, para no romper las aserciones de formato de los otros tests de WhatsApp).
 *
 * Se mide por el camino real: el job que genera la respuesta arma el catálogo y lo manda al proveedor de IA (Http::fake). Nada sale a
 * la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types ni enum.
 *
 * @group whatsapp
 */
class Precio_por_caja_en_el_catalogo_del_agente_Test extends TestCase
{
    use DatabaseTransactions;

    /** Slug de la extensión que gatea el módulo del agente. */
    const SLUG = 'agentes_ia';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /**
     * Cuerpos de los requests que viajaron al proveedor de IA, en orden.
     *
     * @var array<int,array>
     */
    protected $payloads_ia = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.openai.api_key'    => 'clave-openai-de-prueba',
            'broadcasting.default'       => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio caja U255',
            'company_name' => 'Vinoteca caja U255',
            'email'        => 'caja-u255-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-u255',
            'phone_number_id'          => '5491100000255',
            'webhook_secret'           => 'secreto-u255',
            'is_active'                => false,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
        ]);

        $this->dar_extension(self::SLUG, 'WhatsApp');
    }

    /**
     * Le da al comercio una extensión (la crea si la base no la tiene).
     *
     * @param  string  $slug
     * @param  string  $nombre
     * @return void
     */
    protected function dar_extension($slug, $nombre)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $nombre]);

        $this->comercio->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->comercio->load('extencions');
    }

    /**
     * Fake de las APIs externas; guarda los payloads de IA. Los embeddings de consulta son siempre [1,0,0].
     *
     * @return void
     */
    protected function fakes_de_red()
    {
        $this->payloads_ia = [];

        Http::fake([
            'api.openai.com/*' => Http::response([
                'model' => 'text-embedding-3-small',
                'data'  => [['embedding' => [1.0, 0.0, 0.0]]],
                'usage' => ['prompt_tokens' => 7, 'total_tokens' => 7],
            ], 200),
            'api.anthropic.com/*' => function ($request) {
                $this->payloads_ia[] = $request->data();

                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => 'Respuesta del agente.']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            'api.kapso.ai/*' => Http::response(['messages' => [['id' => 'wamid.U255']]], 200),
            '*'              => Http::response([], 200),
        ]);
    }

    /**
     * Un artículo del catálogo con su vector (coseno `$s` contra la consulta [1,0,0]).
     *
     * @param  string  $nombre
     * @param  float  $s
     * @param  array  $extra
     * @return Article
     */
    protected function articulo($nombre, $s, array $extra = [])
    {
        $article = Article::create(array_merge([
            'name'            => $nombre,
            'user_id'         => $this->comercio->id,
            'status'          => 'active',
            'cost'            => 1000,
            'percentage_gain' => 50,
            'final_price'     => 9000,
            'stock'           => 10,
            'slug'            => Str::slug($nombre) . '-' . uniqid(),
        ], $extra));

        DB::table('articles')->where('id', $article->id)->update([
            'embedding' => json_encode([$s, sqrt(max(0.0, 1 - $s * $s)), 0.0]),
        ]);

        return $article->fresh();
    }

    /**
     * Un chat de prueba con el entrante del cliente y el job corrido (como lo haría la cola).
     *
     * @param  string  $mensaje
     * @return void
     */
    protected function el_cliente_pregunta($mensaje)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => 'test-' . uniqid(),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $mensaje]);

        $chat->update(['last_inbound_at' => now()]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        config(['services.anthropic.api_key' => 'clave-de-prueba']);

        $token = (int) WhatsappChat::find($chat->id)->ai_schedule_token;

        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));
    }

    /**
     * Aplana un payload a texto plano (system + strings de los mensajes).
     *
     * @param  mixed  $valor
     * @return string
     */
    protected function aplanar($valor)
    {
        if (is_array($valor)) {
            $partes = [];

            foreach ($valor as $hijo) {
                $partes[] = $this->aplanar($hijo);
            }

            return implode("\n", $partes);
        }

        return is_scalar($valor) ? (string) $valor : '';
    }

    /**
     * La línea del catálogo del artículo (la que empieza «- <nombre>») en el payload número `$indice`.
     *
     * @param  int  $indice
     * @param  string  $nombre
     * @return string
     */
    protected function linea_de($indice, $nombre)
    {
        $this->assertArrayHasKey($indice, $this->payloads_ia, 'Tendría que haber un request a la IA número ' . $indice);

        $this->assertSame(1, preg_match('/^- ' . preg_quote($nombre, '/') . ' \|.*$/mu', $this->aplanar($this->payloads_ia[$indice]), $coincidencia), 'La línea de «' . $nombre . '» está en el catálogo del payload ' . $indice);

        return $coincidencia[0];
    }

    /**
     * 🔴 CA21: dueño con vinoteca y un artículo con presentación 6 y precio calculado: la línea del catálogo termina en
     * « | Precio por: caja de 6». Sin vinoteca, o con presentación vacía o 1, la línea es idéntica a la de hoy (termina en la Ref).
     *
     * @test
     */
    public function test_la_linea_dice_caja_de_n_solo_con_vinoteca_y_presentacion()
    {
        Queue::fake();
        $this->fakes_de_red();

        $caja     = $this->articulo('LUIGI BOSCA MALBEC', 0.95, ['presentacion' => 6]);
        $unidad   = $this->articulo('LUIGI BOSCA CHARDONNAY', 0.90, ['presentacion' => 1]);
        $sin_pres = $this->articulo('LUIGI BOSCA ROSE', 0.85);

        // 1) Sin el módulo Vinoteca: las tres líneas, como hoy (terminan en su Ref).
        $this->el_cliente_pregunta('Hola, tenés vinos Luigi Bosca?');

        foreach ([[$caja, 'LUIGI BOSCA MALBEC'], [$unidad, 'LUIGI BOSCA CHARDONNAY'], [$sin_pres, 'LUIGI BOSCA ROSE']] as $par) {
            $linea = $this->linea_de(0, $par[1]);

            $this->assertStringEndsWith('| Ref: art' . $par[0]->id, $linea, 'Sin vinoteca la línea es la de hoy.');
            $this->assertStringNotContainsString('Precio por', $linea);
        }

        // 2) Con vinoteca: sólo la de presentación 6 dice «caja de 6»; presentación 1 o vacía, la línea de hoy.
        $this->dar_extension('vinoteca', 'Vinoteca');

        $this->assertTrue(ArticleHelper::presentacion_multiplica_el_precio($caja->fresh(), $this->comercio), 'Precondición (código que ya existe): con vinoteca el precio de la presentación 6 es el de la caja.');

        $this->el_cliente_pregunta('Hola, tenés vinos Luigi Bosca?');

        $linea_caja = $this->linea_de(1, 'LUIGI BOSCA MALBEC');

        $this->assertStringEndsWith(' | Precio por: caja de 6', $linea_caja, 'Con vinoteca y presentación 6 la línea termina en «Precio por: caja de 6»: ' . $linea_caja);
        $this->assertStringContainsString('| Ref: art' . $caja->id . ' | Precio por: caja de 6', $linea_caja, 'El sufijo va al final, después de la Ref.');
        $this->assertStringContainsString('Precio: $9.000,00', $linea_caja, 'El precio sigue donde estaba.');

        $linea_unidad = $this->linea_de(1, 'LUIGI BOSCA CHARDONNAY');

        $this->assertStringEndsWith('| Ref: art' . $unidad->id, $linea_unidad, 'Presentación 1: la línea de hoy.');

        $linea_sin = $this->linea_de(1, 'LUIGI BOSCA ROSE');

        $this->assertStringEndsWith('| Ref: art' . $sin_pres->id, $linea_sin, 'Sin presentación: la línea de hoy.');
    }
}
