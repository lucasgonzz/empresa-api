<?php

namespace Tests\Feature\Whatsapp;

use App\Models\Article;
use App\Models\Combo;
use App\Models\ExtencionEmpresa;
use App\Models\PromocionVinoteca;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261130 (P6, CA17 y CA18): el modo «mix/combo» que se arrastra del mensaje
 * anterior no tapa un producto nuevo que pide el cliente.
 *
 * 🔴 EL CASO REAL (Truvari, chat 72): «¿Tenés combos?» → lista de combos → «Quiero 6 botellas de fernet» →
 * «Permítame consultar con el equipo…». El modo estricto se heredó del mensaje anterior, las palabras
 * libres no se calcularon y el Fernet que la búsqueda sí encontró se sacó del catálogo. Con una palabra
 * del nombre de una promo («El de Ernesto»), el modo heredado tiene que seguir.
 *
 * Molde: test 42 (mismo helper de textos y de chat). Todo sin red.
 *
 * @group whatsapp
 */
class Mix_heredado_no_tapa_otro_producto_Test extends TestCase
{
    use DatabaseTransactions;

    /** Encabezado del bloque de promos (texto literal, como en el test 42). */
    const HEADER = '[Nota interna del sistema, el cliente no la ve] El cliente nombró un mix, un combo o una promo. Estas son las promos y combos del negocio que coinciden con lo que pidió. Cada uno se vende como una unidad, con su propio precio y su propio stock: no son los productos sueltos del catálogo.';

    /** Regla del modo estricto. */
    const RULE_STRICT = 'Si no podés confirmar lo que pidió, decilo y no le ofrezcas otros productos en su lugar.';

    /** Nota cuando el cliente nombró un mix y ninguna promo ni combo coincide. */
    const NONE = '[Nota interna del sistema, el cliente no la ve] El cliente nombró un mix, un combo o una promo, y ninguna promo ni combo del negocio coincide con lo que pidió. No digas que no existe ni que no hay: decile que lo consultás y le confirmás. No le ofrezcas otro producto en su lugar.';

    /** Artículos del caso. */
    const FERNET = 'Fernet Branca 750 ml';
    const ERNESTO = 'Ernesto Catena Malbec';

    /** Teléfono de un cliente final (sintético). */
    const PHONE = '5493416040217';

    /** @var User */
    protected $comercio;

    /** @var array<int,array> Cuerpos de los requests que viajaron al proveedor de IA. */
    protected $payloads_ia = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => null,
            'services.openai.api_key'          => 'clave-openai-de-prueba',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba',
            'services.deepseek.model_agil'     => 'deepseek-flash-test',
            'services.deepseek.model_profundo' => 'deepseek-pro-test',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Vinoteca mix heredado',
            'company_name' => 'Vinoteca mix heredado',
            'email'        => 'mix-heredado-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        foreach (['vinoteca', 'combos'] as $slug) {

            $extencion = ExtencionEmpresa::where('slug', $slug)->first();

            if (! $extencion) {
                $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
            }

            $this->comercio->extencions()->attach($extencion->id);
        }

        $this->comercio->load('extencions');
    }

    /**
     * Fake de OpenAI (embedding de consulta [1,0,0]) y de DeepSeek (respuesta fija), guardando cada payload.
     *
     * @return void
     */
    protected function fingir_deepseek_y_openai()
    {
        $this->payloads_ia = [];

        Http::fake([
            'api.openai.com/*'   => Http::response([
                'model' => 'text-embedding-3-small',
                'data'  => [['embedding' => [1.0, 0.0, 0.0]]],
                'usage' => ['prompt_tokens' => 7, 'total_tokens' => 7],
            ], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payloads_ia[] = $request->data();

                return Http::response([
                    'model'   => 'deepseek-flash-test',
                    'content' => [['type' => 'text', 'text' => 'Respuesta del agente.']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*'                  => Http::response([], 200),
        ]);
    }

    /**
     * Artículo del catálogo con su vector de similitud `s` con la consulta.
     *
     * @param  string  $nombre
     * @param  float   $s
     * @param  array   $extra
     * @return Article
     */
    protected function articulo($nombre, $s, array $extra = [])
    {
        $article = Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 1000,
            'stock'       => 10,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ], $extra));

        DB::table('articles')->where('id', $article->id)->update([
            'embedding' => json_encode([$s, sqrt(max(0.0, 1 - $s * $s)), 0.0]),
        ]);

        return $article;
    }

    /**
     * Corre el agente sobre un chat con ese historial y devuelve el último turno `user` que recibió la IA.
     *
     * @param  array  $mensajes  Lista de [direction, texto], en orden cronológico.
     * @return string
     */
    protected function turno_del_chat(array $mensajes)
    {
        $this->fingir_deepseek_y_openai();

        $config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-u217',
            'phone_number_id'          => '5491100000217',
            'webhook_secret'           => 'secreto-u217',
            'is_active'                => false,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
        ]);

        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => self::PHONE,
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        foreach ($mensajes as $indice => $mensaje) {
            WhatsappChatMessage::create([
                'whatsapp_chat_id' => $chat->id,
                'direction'        => $mensaje[0],
                'source'           => $mensaje[0] === 'in' ? 'cliente' : 'ia',
                'body'             => $mensaje[1],
                'created_at'       => now()->subMinutes(10 - $indice),
            ]);
        }

        (new WhatsappBotAiService())->generate_response_with_photo($chat, $config);

        $this->assertNotEmpty($this->payloads_ia, 'Tendría que haber salido un request a DeepSeek.');

        $payload = $this->payloads_ia[count($this->payloads_ia) - 1];
        $ultimo  = $payload['messages'][count($payload['messages']) - 1];

        $this->assertSame('user', $ultimo['role']);
        $this->assertIsString($ultimo['content']);

        return $ultimo['content'];
    }

    /**
     * 🔴 CA17: después de «¿Tenés combos?», «Quiero 6 botellas de fernet» llega con el Fernet en el catálogo y
     * sin la capa de promos (ni el encabezado, ni la nota de «no hay», ni la regla de no ofrecer otros).
     *
     * @test
     */
    public function el_fernet_despues_de_combos_llega_sin_capa()
    {
        Combo::create(['name' => 'Combo Nº 6 Espumantes', 'num' => random_int(900000, 999999), 'price' => 90000, 'user_id' => $this->comercio->id]);

        $this->articulo(self::FERNET, 0.90, ['final_price' => 17000, 'stock' => 10]);

        $turno = $this->turno_del_chat([
            ['in', '¿Tenés combos?'],
            ['out', 'Sí: Combo Nº 6 Espumantes. ¿Querés que te cuente más?'],
            ['in', 'Quiero 6 botellas de fernet'],
        ]);

        $this->assertStringContainsString(self::FERNET, $turno, 'El Fernet tiene que llegar al modelo.');
        $this->assertStringNotContainsString(self::HEADER, $turno);
        $this->assertStringNotContainsString(self::NONE, $turno);
        $this->assertStringNotContainsString(self::RULE_STRICT, $turno);
    }

    /**
     * 🔴 CA18 (guarda de regresión, hoy ya pasa): si el mensaje usa una palabra del nombre de una promo
     * («El de Ernesto»), el mix sigue: el artículo suelto «Ernesto Catena Malbec» no llega y la regla estricta sí.
     *
     * @test
     */
    public function el_de_ernesto_sigue_en_el_mix()
    {
        PromocionVinoteca::create([
            'name'        => 'Mix Ernesto Catena',
            'slug'        => Str::slug('Mix Ernesto Catena') . '-' . uniqid(),
            'final_price' => 45000,
            'stock'       => 3,
            'online'      => 0,
            'user_id'     => $this->comercio->id,
        ]);

        $this->articulo(self::ERNESTO, 0.90, ['final_price' => 38000, 'stock' => 12]);

        $turno = $this->turno_del_chat([
            ['in', '¿Tenés el mix Catena?'],
            ['out', 'Tengo el Mix Ernesto Catena. ¿Lo querés?'],
            ['in', 'El de Ernesto'],
        ]);

        $this->assertStringContainsString('- Promo: Mix Ernesto Catena', $turno);
        $this->assertStringContainsString(self::RULE_STRICT, $turno);
        $this->assertStringNotContainsString(self::ERNESTO, $turno);
    }
}
