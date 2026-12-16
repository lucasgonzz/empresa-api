<?php

namespace Tests\Feature\ChatIa;

use App\Events\ChatIaMensajeActualizado;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\Address;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Budget;
use App\Models\Client;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Conserva el modelo Ágil en cargas simples sin cambiar la confirmación por WhatsApp.
 *
 * @group chat-ia
 */
class FlashCargasSimplesTest extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    private const FLASH = 'deepseek-flash';
    private const PRO = 'deepseek-v4-pro';

    private $local;
    private $origin;
    private $customer;
    private $consumer;

    /** Prepara al dueño ficticio con las mismas preferencias que se usaron en el ensayo. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
        $this->dueno->forceFill(['agente_confianza' => 'resuelto', 'agente_pensamiento' => 'agil'])->save();
        $this->dar_extension('agentes_ia');
        $this->dar_extension('budgets');
        $this->actuar_como($this->dueno);

        $this->local = Address::create(['user_id' => $this->dueno->id, 'street' => 'Local Pje. Carmen Frías']);
        $this->origin = Address::create(['user_id' => $this->dueno->id, 'street' => 'San Carlos']);
        $this->customer = Client::where('user_id', $this->dueno->id)
            ->where('name', TestingFerreteriaSeeder::CLIENTE_CC)->firstOrFail();
        $this->customer->forceFill(['name' => 'Ferretería Cliente de Prueba'])->save();
        $this->consumer = Client::create(['name' => 'Consumidor Final', 'user_id' => $this->dueno->id]);
        Event::fake([ChatIaMensajeActualizado::class]);
        config([
            'broadcasting.default' => 'null',
            'services.deepseek.api_key' => 'pruebas-sin-red',
            'services.deepseek.base_url' => 'https://api.deepseek.com/anthropic',
            'services.deepseek.model_agil' => self::FLASH,
            'services.deepseek.model_profundo' => self::PRO,
        ]);
    }

    /** @return array Datos, herramienta y resultado esperado de los casos de San Cayetano. */
    public function simple_requests(): array
    {
        return [
            'venta' => [
                'Poneme en cuenta corriente de Ferretería Cliente de Prueba 3 m de cable taller 2x1,5 mm, de la sucursal Pje. Carmen Fría.',
                'CABLE TALLER 2 X 1,5 NEGRO', 350, 30, 30, 'proponer_venta', 'venta', 3, 27, 30,
            ],
            'presupuesto' => [
                'Haceme un presupuesto a consumidor final de siete chapas de 3,50 m acanalada calibre 27. Sucursal Pasaje Carmen Fría.',
                'CHAPA ACANALADA GALVANIZADA C27 X 3,50 M', 60436, 20, 25, 'proponer_presupuesto', 'presupuesto', 7, 20, 25,
            ],
            'traslado' => [
                'Pasá cuatro lavandinas Más Brillo de San Carlos a Pasaje Carmen Frías.',
                'LAVANDINA MAS BRILLO BIDON X 5 L', 3200, 3, 8, 'proponer_movimiento_de_stock', 'movimiento_stock', 4, 7, 4,
            ],
            'ajuste' => [
                'Sumale 750 adobes al stock del local de Pasaje Carmen Frías.',
                'ADOBE', 1200, 20, 9, 'proponer_stock_en_deposito', 'stock_deposito', 750, 770, 9,
            ],
        ];
    }

    /**
     * Prueba la propuesta con Flash, el sí sin modelo y el efecto real de la confirmación.
     *
     * @dataProvider simple_requests
     */
    public function test_simple_writes_keep_flash_and_confirm_once($request, $title, $price, $local, $origin, $tool, $type, $quantity, $final_local, $final_origin): void
    {
        $article = $this->article($title, $price, $local, $origin);
        if ($type === 'venta' || $type === 'presupuesto') {
            $this->article($type === 'venta' ? 'CABLE TALLER 2 X 2,5 NEGRO' : 'CHAPA ACANALADA GALVANIZADA C27 X 6 M', 70100, 5, 5);
        }

        // La consulta puede devolver el distractor sin volver ambiguo el pedido que da la medida.
        $search = $type === 'venta' ? 'cable taller' : ($type === 'presupuesto' ? 'chapa acanalada' : $title);
        $input = $this->input($article, $type, $quantity);
        $models = [];
        $this->fake_turns($models, [
            [$this->tool('consultar_stock_de_articulos', 'lectura', ['busqueda' => $search])],
            [$this->tool($tool, 'propuesta', $input)],
        ]);

        list($conversation, $reply) = $this->vuelta($request);
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $action = AiMessageAction::where('ai_conversation_id', $conversation->id)->sole();
        $this->assertSame($type, $action->tipo);
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $action->estado);
        $this->assertSame([$local, $origin], $this->stock($article));

        list(, $confirmation) = $this->vuelta('Sí', $conversation);
        (new ResponderMensajeChatIaJob($confirmation->id))->handle();
        (new ResponderMensajeChatIaJob($confirmation->id))->handle();
        $this->assertSame('listo', $confirmation->fresh()->estado);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $action->fresh()->estado);
        $this->assertSame(1, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
        $this->assertSame([$final_local, $final_origin], $this->stock($article));

        $result = $action->fresh()->resultado;
        if ($type === 'venta') {
            $sale = Sale::findOrFail($result->venta_id);
            $this->assert_record($sale, $article, $quantity, $price, $this->customer);
            $this->assertSame(1, CurrentAcount::where('sale_id', $sale->id)
                ->where('client_id', $this->customer->id)->where('debe', $price * $quantity)->count());
        } elseif ($type === 'presupuesto') {
            $budget = Budget::findOrFail($result->presupuesto_id);
            $this->assert_record($budget, $article, $quantity, $price, $this->consumer);
        }

        $this->assertSame([self::FLASH, self::FLASH, self::FLASH], $models);
    }

    /** @return array Pedidos que no usan la búsqueda general de artículos. */
    public function direct_sale_candidates(): array
    {
        return [
            'otra medida' => ['CABLE TALLER 2 X 2,5 NEGRO', self::FLASH],
            'misma medida' => ['CABLE TALLER 2 X 1,5 BLANCO', self::PRO],
        ];
    }

    /**
     * La medida de una venta directa tiene que distinguir un único artículo del dueño.
     *
     * @dataProvider direct_sale_candidates
     */
    public function test_direct_sale_uses_flash_only_if_the_spoken_measure_is_unique(string $other_product, string $expected_model): void
    {
        $request = 'Poneme en cuenta corriente de Ferretería Cliente de Prueba 3 m de cable taller 2x1,5 mm, de la sucursal Pje. Carmen Fría.';
        $article = $this->article('CABLE TALLER 2 X 1,5 NEGRO');
        $this->article($other_product);
        $models = [];
        $this->fake_turns($models, [[$this->tool('proponer_venta', 'venta', $this->input($article, 'venta', 3))]]);
        list($conversation, $reply) = $this->vuelta($request);
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $action = AiMessageAction::where('ai_conversation_id', $conversation->id)->sole();
        $this->assertSame($article->id, (int) $action->datos['payload']['items'][0]['id']);
        $this->assertSame([self::FLASH, $expected_model], $models);
    }

    /** Consultar la pantalla entre vueltas no equivale a una segunda carga. */
    public function test_screen_read_before_a_simple_sale_keeps_flash(): void
    {
        $request = 'Poneme en cuenta corriente de Ferretería Cliente de Prueba 3 m de cable taller 2x1,5 mm, de la sucursal Pje. Carmen Fría.';
        $article = $this->article('CABLE TALLER 2 X 1,5 NEGRO');
        $this->article('CABLE TALLER 2 X 2,5 NEGRO');
        $models = [];
        $this->fake_turns($models, [
            [$this->tool('consultar_clientes', 'cliente', ['busqueda' => $this->customer->name])],
            [$this->tool('que_puedo_consultar', 'catalogo', ['entidad' => 'article'])],
            [$this->tool('consultar_por_pantalla', 'pantalla', [
                'ruta' => 'api/article/index/from-status',
                'consulta' => ['per_page' => 2],
            ])],
            [$this->tool('proponer_venta', 'venta', $this->input($article, 'venta', 3))],
        ]);

        list($conversation, $reply) = $this->vuelta($request);
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $tool_result = collect(Http::recorded()[3][0]->data()['messages'])->last()['content'][0];
        $screen = json_decode($tool_result['content'], true);
        $this->assertTrue($screen['ok']);
        $this->assertSame('GET', $screen['metodo']);
        $action = AiMessageAction::where('ai_conversation_id', $conversation->id)->sole();
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $action->estado);
        $this->assertSame($article->id, (int) $action->datos['payload']['items'][0]['id']);
        $this->assertSame([self::FLASH, self::FLASH, self::FLASH, self::FLASH, self::FLASH], $models);
    }

    /** Una consulta por depósito acredita el artículo, aunque enumere varias sucursales. */
    public function test_stock_by_branch_suffices_for_a_simple_transfer(): void
    {
        $article = $this->article('LAVANDINA MAS BRILLO BIDON X 5 L');
        $models = [];
        $this->fake_turns($models, [
            [$this->tool('consultar_stock_por_deposito', 'depositos', ['busqueda' => 'Lavandina Más Brillo'])],
            [$this->tool('proponer_movimiento_de_stock', 'traslado', $this->input($article, 'movimiento_stock', 4))],
        ]);
        list($conversation, $reply) = $this->vuelta('Pasá cuatro lavandinas Más Brillo de San Carlos a Pasaje Carmen Frías.');
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $action = AiMessageAction::where('ai_conversation_id', $conversation->id)->sole();
        $this->assertSame($article->id, (int) $action->datos['esperado']['article_id']);
        $this->assertSame([self::FLASH, self::FLASH, self::FLASH], $models);
    }

    /** @return array Consultas que esconden otras medidas del mismo producto. */
    public function narrowed_stock_lookups(): array
    {
        return [
            'depósitos por nombre exacto' => ['consultar_stock_por_deposito', ['busqueda' => 'CHAPA C27 DE 6 M'], [self::FLASH, self::PRO, self::PRO]],
            'filtro agregado por el modelo' => ['consultar_stock_de_articulos', ['busqueda' => 'CHAPA C27'], [self::FLASH, self::PRO, self::PRO]],
            'página posterior' => ['consultar_stock_de_articulos', ['busqueda' => 'CHAPA', 'pagina' => 2, 'limite' => 1], [self::FLASH, self::FLASH, self::PRO]],
        ];
    }

    /**
     * Los filtros y las páginas posteriores no resuelven una variante que faltó en el pedido.
     *
     * @dataProvider narrowed_stock_lookups
     */
    public function test_narrowed_stock_lookup_keeps_pro_for_unspecified_variant(string $tool, array $args, array $expected_models): void
    {
        $article = $this->article('CHAPA C27 DE 6 M');
        $this->article('CHAPA C25 DE 3,50 M');
        $models = [];
        $this->fake_turns($models, [
            [$this->tool($tool, 'lectura', $args)],
            [$this->tool('proponer_presupuesto', 'presupuesto', $this->input($article, 'presupuesto', 7))],
        ]);
        list(, $reply) = $this->vuelta('Presupuestame siete chapas a consumidor final en Pasaje Carmen Frías.');
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $this->assertSame($expected_models, $models);
    }

    /** @return array Fallas de resolución con y sin tarjeta devuelta por la herramienta. */
    public function ambiguous_requests(): array
    {
        return [
            'cliente homónimo' => ['homonym', true],
            'cliente elegido por ID sin nombrarlo' => ['client_id', true],
            'falta sucursal' => ['no_branch', false],
            'medida irresuelta' => ['no_measure', false],
        ];
    }

    /**
     * Los clientes no identificados y las propuestas rechazadas conservan el escalado a Pro.
     *
     * @dataProvider ambiguous_requests
     */
    public function test_ambiguous_or_unvalidated_write_promotes_to_pro(string $case, bool $expected_action): void
    {
        $article = $this->article('CABLE TALLER 2 X 1,5 NEGRO');
        $tool = $this->tool('proponer_venta', 'venta', $this->input($article, 'venta', 3));
        $request = 'Vendé a cuenta corriente de Ferretería Cliente de Prueba 3 m de cable 2x1,5 en Pje. Carmen Fría.';
        if ($case === 'homonym') {
            Client::create(['name' => $this->customer->name, 'user_id' => $this->dueno->id]);
        } elseif ($case === 'client_id') {
            $tool['input']['cliente'] = $this->customer->id;
            $request = 'Vendé a cuenta corriente de la ferretería 3 m de cable 2x1,5 en Pje. Carmen Fría.';
        } elseif ($case === 'no_branch') {
            unset($tool['input']['sucursal']);
            $request = 'Vendé a cuenta corriente de Ferretería Cliente de Prueba 3 m de cable 2x1,5.';
        } else {
            $this->article('CABLE TALLER 2 X 2,5 NEGRO');
            $tool['input']['items'] = [['articulo' => 'CABLE TALLER', 'cantidad' => 3]];
            $request = 'Vendé a cuenta corriente de Ferretería Cliente de Prueba 3 m de cable taller en Pje. Carmen Fría.';
        }

        $models = [];
        $this->fake_turns($models, [[$tool]]);
        list($conversation, $reply) = $this->vuelta($request);
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $this->assertSame($expected_action ? 1 : 0, AiMessageAction::where('ai_conversation_id', $conversation->id)
            ->where('estado', AiMessageAction::ESTADO_PROPUESTA)->count());
        $this->assertSame([self::FLASH, self::PRO], $models);
    }

    /** Las sugerencias de parecido llevan el pedido de carga a Pro aun sin propuesta previa. */
    public function test_ambiguous_search_promotes_before_closing(): void
    {
        $this->article('ADOBE');
        $models = [];
        $this->fake_turns($models, [[$this->tool('consultar_stock_de_articulos', 'parecidos', ['busqueda' => 'adove'])]]);
        list(, $reply) = $this->vuelta('Sumale 4 adoves al stock del local de Pasaje Carmen Frías.');
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $request = Http::recorded()[1][0]->data();
        $tool_result = collect($request['messages'])->last()['content'][0];
        $this->assertNotEmpty(json_decode($tool_result['content'], true)['parecidos']);
        $this->assertSame([self::FLASH, self::PRO], $models);
    }

    /** Si los dos clientes se llaman igual, se escala aun antes de proponer una venta. */
    public function test_customer_lookup_with_homonyms_uses_pro_for_clarification(): void
    {
        Client::create(['name' => $this->customer->name, 'user_id' => $this->dueno->id]);
        $models = [];
        $this->fake_turns($models, [[$this->tool('consultar_clientes', 'clientes', ['busqueda' => $this->customer->name])]]);
        list(, $reply) = $this->vuelta('Vendé 2 adobes a cuenta corriente de Ferretería Cliente de Prueba en Pasaje Carmen Frías.');
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $this->assertSame([self::FLASH, self::PRO], $models);
    }

    /** Buscar varias medidas compatibles con «chapas C27» promueve antes de elegir un ID. */
    public function test_unresolved_measure_promotes_before_the_model_picks_an_article(): void
    {
        $article = $this->article('CHAPAS C27 DE 6 M');
        $this->article('CHAPAS C27 DE 3,50 M');
        $models = [];
        $this->fake_turns($models, [
            [$this->tool('consultar_stock_de_articulos', 'opciones', ['busqueda' => 'chapas C27'])],
            [$this->tool('proponer_presupuesto', 'propuesta', $this->input($article, 'presupuesto', 7))],
        ]);
        list(, $reply) = $this->vuelta('Presupuestame 7 chapas C27 a consumidor final en Pasaje Carmen Frías.');
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $this->assertSame([self::FLASH, self::PRO, self::PRO], $models);
    }

    /** Un segundo ajuste también puede llegar con otra cantidad y sin volver a decir «sumá». */
    public function test_two_amounts_in_the_same_adjustment_use_pro(): void
    {
        $article = $this->article('ADOBE');
        $models = [];
        $this->fake_turns($models, [[$this->tool('proponer_stock_en_deposito', 'ajuste', $this->input($article, 'stock_deposito', 2))]]);
        list(, $reply) = $this->vuelta('Sumá 2 adobes y 3 martillos en Pasaje Carmen Frías.');
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $this->assertSame([self::PRO, self::PRO], $models);
    }

    /** La conjunción dentro de un nombre de cliente no convierte una venta en dos pedidos. */
    public function test_conjunction_in_clear_customer_name_keeps_flash(): void
    {
        $this->customer->forceFill(['name' => 'Ferretería Sol y Luna'])->save();
        $article = $this->article('ADOBE');
        $models = [];
        $this->fake_turns($models, [[$this->tool('proponer_venta', 'venta', $this->input($article, 'venta', 2))]]);
        list($conversation, $reply) = $this->vuelta('Vendé 2 adobes a cuenta corriente de Ferretería Sol y Luna en Pasaje Carmen Frías.');
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $action = AiMessageAction::where('ai_conversation_id', $conversation->id)->sole();
        $this->assertSame($this->customer->id, (int) $action->datos['payload']['client_id']);
        $this->assertSame([self::FLASH, self::FLASH], $models);
    }

    /** @return array Formas en que la segunda operación puede aparecer. */
    public function multiple_requests(): array
    {
        return ['mismo lote' => [true], 'rondas sucesivas' => [false]];
    }

    /**
     * Más de una carga, incluso del mismo tipo, promueve el turno cuando se descubre la segunda.
     *
     * @dataProvider multiple_requests
     */
    public function test_multiple_writes_keep_pro(bool $together): void
    {
        $article = $this->article('ADOBE');
        $second_article = $this->article('ADOBE GRANDE');
        $first = $this->tool('proponer_stock_en_deposito', 'primera', $this->input($article, 'stock_deposito', 4));
        $second = $this->tool('proponer_stock_en_deposito', 'segunda', $this->input($second_article, 'stock_deposito', 2));
        $models = [];
        $this->fake_turns($models, $together ? [[$first, $second]] : [[$first], [$second]]);
        list($conversation, $reply) = $this->vuelta('Sumale 4 adobes al stock del local de Pasaje Carmen Frías.');
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $this->assertSame(2, AiMessageAction::where('ai_conversation_id', $conversation->id)
            ->where('estado', AiMessageAction::ESTADO_PROPUESTA)->count());
        $this->assertSame($together ? [self::FLASH, self::PRO] : [self::FLASH, self::FLASH, self::PRO], $models);
    }

    /** @return array Tarjetas válidas cuyo contenido no coincide con lo que se pidió. */
    public function unsupported_proposals(): array
    {
        return [
            'ID de una medida que no se dijo ni se buscó' => [
                'Presupuestame siete chapas a consumidor final en Pasaje Carmen Frías.',
                'CHAPAS DE 6 M', 'proponer_presupuesto', 'presupuesto', 7, [],
            ],
            'nombre de una medida que no se dijo ni se buscó' => [
                'Presupuestame siete chapas a consumidor final en Pasaje Carmen Frías.',
                'CHAPAS DE 6 M', 'proponer_presupuesto', 'presupuesto', 7,
                ['items' => [['articulo' => 'CHAPAS DE 6 M', 'cantidad' => 7]]],
            ],
            'artículo de otra medida' => [
                'Presupuestame siete chapas de 3,50 m a consumidor final en Pasaje Carmen Frías.',
                'CHAPAS DE 6 M', 'proponer_presupuesto', 'presupuesto', 7, [],
            ],
            'cantidad sacada del tipo de operación' => [
                'Haceme un presupuesto de siete chapas a consumidor final en Pasaje Carmen Frías.',
                'CHAPAS', 'proponer_presupuesto', 'presupuesto', 1, [],
            ],
            'fijar en lugar de sumar' => [
                'Sumale 4 adobes al stock en Pasaje Carmen Frías.',
                'ADOBE', 'proponer_stock_en_deposito', 'stock_deposito', 4, ['modo' => 'fijar'],
            ],
            'depósitos al revés' => [
                'Trasladá 4 adobes a San Carlos desde Pasaje Carmen Frías.',
                'ADOBE', 'proponer_movimiento_de_stock', 'movimiento_stock', 4, [],
            ],
            'consulta sin pedir una carga' => [
                '¿Cuánto stock hay de los 4 adobes en Pasaje Carmen Frías?',
                'ADOBE', 'proponer_stock_en_deposito', 'stock_deposito', 4, [],
            ],
            'adjetivo de otra variante' => [
                'Sumá 4 adobes chicos en Pasaje Carmen Frías.',
                'ADOBE GRANDE', 'proponer_stock_en_deposito', 'stock_deposito', 4, [],
            ],
        ];
    }

    /**
     * Una tarjeta válida no prueba que el modelo entendió la intención de carga.
     *
     * @dataProvider unsupported_proposals
     */
    public function test_resolved_but_unsupported_proposals_use_pro(string $request, string $title, string $tool, string $type, int $quantity, array $overrides): void
    {
        $article = $this->article($title);
        $input = $overrides + $this->input($article, $type, $quantity);
        $models = [];
        $this->fake_turns($models, [[$this->tool($tool, 'propuesta', $input)]]);
        list($conversation, $reply) = $this->vuelta($request);
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $action = AiMessageAction::where('ai_conversation_id', $conversation->id)->sole();
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $action->estado);
        $this->assertSame([self::FLASH, self::PRO], $models);
    }

    /** El modelo no puede acortar el nombre de un cliente inequívoco a otro cliente. */
    public function test_customer_prefix_is_not_enough_to_use_flash(): void
    {
        $this->customer->forceFill(['name' => 'Ferretería La Unión'])->save();
        Client::create(['name' => 'Ferretería La Unión Norte', 'user_id' => $this->dueno->id]);
        $article = $this->article('ADOBE');
        $models = [];
        $this->fake_turns($models, [[$this->tool('proponer_venta', 'venta', $this->input($article, 'venta', 4))]]);
        list($conversation, $reply) = $this->vuelta('Vendé 4 adobes a cuenta corriente de Ferretería La Unión Norte en Pasaje Carmen Frías.');
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $action = AiMessageAction::where('ai_conversation_id', $conversation->id)->sole();
        $this->assertSame($this->customer->id, (int) $action->datos['payload']['client_id']);
        $this->assertSame([self::FLASH, self::PRO], $models);
    }

    /** @return array Pedidos múltiples con una escritura y una tarea adicional explícita. */
    public function compound_requests(): array
    {
        return [
            ['Haceme un presupuesto de 3 chapas a consumidor final en Pasaje Carmen Frías y pasame el PDF.'],
            ['Haceme un presupuesto de 3 chapas a consumidor final en Pasaje Carmen Frías, después facturalo.'],
        ];
    }

    /**
     * El pedido complicado se atiende con Pro aunque el modelo proponga sólo la primera carga.
     *
     * @dataProvider compound_requests
     */
    public function test_explicit_compound_request_uses_pro(string $request): void
    {
        $article = $this->article('CHAPAS');
        $tool = $this->tool('proponer_presupuesto', 'presupuesto', $this->input($article, 'presupuesto', 3));
        $models = [];
        $this->fake_turns($models, [[$tool]]);
        list(, $reply) = $this->vuelta($request);
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $this->assertSame([self::PRO, self::PRO], $models);
    }

    /** @return array Preferencias y modelos que se mantienen con la excepción. */
    public function existing_routes(): array
    {
        return [
            'profundo elegido' => ['resuelto', 'profundo', [self::PRO, self::PRO]],
            'directo mantiene escalado' => ['directo', 'agil', [self::FLASH, self::PRO]],
        ];
    }

    /**
     * Respeta el modo de razonamiento explícito y la ruta histórica de Directo.
     *
     * @dataProvider existing_routes
     */
    public function test_advanced_or_direct_requests_keep_the_existing_route(string $confidence, string $mode, array $expected): void
    {
        $this->dueno->forceFill(['agente_confianza' => $confidence, 'agente_pensamiento' => $mode])->save();
        $article = $this->article('ADOBE');
        $tool = $this->tool('proponer_stock_en_deposito', 'ajuste', $this->input($article, 'stock_deposito', 4));
        $models = [];
        $this->fake_turns($models, [[$tool]]);
        list($conversation, $reply) = $this->vuelta('Sumale 4 adobes al stock del local de Pasaje Carmen Frías.');
        (new ResponderMensajeChatIaJob($reply->id))->handle();
        $this->assertSame('listo', $reply->fresh()->estado);
        $action = AiMessageAction::where('ai_conversation_id', $conversation->id)->sole();
        $this->assertSame($confidence === 'directo' ? AiMessageAction::ESTADO_CONFIRMADA : AiMessageAction::ESTADO_PROPUESTA, $action->estado);
        $this->assertSame($expected, $models);
    }

    /**
     * Crea una entrada de catálogo y sus pivots en los dos depósitos.
     *
     * @param string $name Nombre ficticio del artículo.
     * @param int $price Precio unitario.
     * @param int $local Stock en Pje. Carmen Frías.
     * @param int $origin Stock en San Carlos.
     * @return Article
     */
    private function article(string $name, int $price = 350, int $local = 20, int $origin = 9): Article
    {
        $article = Article::create([
            'user_id' => $this->dueno->id, 'name' => $name, 'status' => 'active',
            'final_price' => $price, 'cost' => $price / 2, 'stock' => $local + $origin, 'iva_id' => 2,
        ]);
        $this->local->articles()->attach($article->id, ['amount' => $local]);
        $this->origin->articles()->attach($article->id, ['amount' => $origin]);

        return $article;
    }

    /**
     * Lee los saldos reales de los depósitos desde la base.
     *
     * @param Article $article Artículo en cuestión.
     * @return array Saldos de local y origen.
     */
    private function stock(Article $article): array
    {
        return [
            (int) $this->local->articles()->findOrFail($article->id)->pivot->amount,
            (int) $this->origin->articles()->findOrFail($article->id)->pivot->amount,
        ];
    }

    /**
     * Devuelve parámetros que recibiría la herramienta de manos del modelo.
     *
     * @param Article $article Artículo resuelto.
     * @param string $type Tipo de operación.
     * @param int $quantity Cantidad pedida.
     * @return array
     */
    private function input(Article $article, string $type, int $quantity): array
    {
        $item = ['articulo_id' => $article->id, 'cantidad' => $quantity];
        if ($type === 'venta') {
            return ['items' => [$item], 'sucursal' => $this->local->street, 'cliente' => $this->customer->name, 'cobro' => 'cuenta_corriente'];
        }
        if ($type === 'presupuesto') {
            return ['items' => [$item], 'sucursal' => $this->local->street, 'cliente' => 'consumidor final'];
        }
        if ($type === 'movimiento_stock') {
            return $item + ['desde' => $this->origin->street, 'hacia' => $this->local->street];
        }

        return $item + ['deposito' => $this->local->street, 'modo' => 'sumar'];
    }

    /**
     * Arma un bloque de herramienta con ID propio para probar el intercambio real.
     *
     * @param string $name Nombre de la herramienta.
     * @param string $id ID de la llamada en el turno.
     * @param array $input Argumentos.
     * @return array
     */
    private function tool(string $name, string $id, array $input): array
    {
        return ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input];
    }

    /**
     * Simula al proveedor y captura cada modelo en el payload HTTP.
     *
     * @param array $models Contenedor de la secuencia real.
     * @param array $rounds Lotes iniciales de herramientas devueltos al servicio.
     * @return void
     */
    private function fake_turns(array &$models, array $rounds): void
    {
        Http::fake(function ($request) use (&$models, $rounds) {
            $index = count($models);
            $models[] = $request->data()['model'];
            $tools = $rounds[$index] ?? [];

            return Http::response([
                'model' => $models[$index],
                'stop_reason' => count($tools) ? 'tool_use' : 'end_turn',
                'content' => $tools ?: [['type' => 'text', 'text' => '¿Lo confirmás?']],
                'usage' => ['input_tokens' => 20, 'output_tokens' => 12],
            ]);
        });
    }

    /**
     * Verifica cliente, renglón, cantidad, importe y sucursal de una operación real.
     *
     * @param Sale|Budget $record Operación guardada.
     * @param Article $article Artículo esperado.
     * @param int $quantity Cantidad pedida.
     * @param int $price Precio unitario esperado.
     * @param Client $client Cliente pedido.
     * @return void
     */
    private function assert_record($record, Article $article, int $quantity, int $price, Client $client): void
    {
        $line = $record->articles()->sole();
        $this->assertSame($article->id, $line->id);
        $this->assertSame($quantity, (int) $line->pivot->amount);
        $this->assertSame((float) ($price * $quantity), (float) $record->total);
        $this->assertSame($client->id, (int) $record->client_id);
        $this->assertSame($this->local->id, (int) $record->address_id);
    }
}
