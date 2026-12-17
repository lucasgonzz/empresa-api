<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RenglonesResueltosIaHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\providerOrder\ProviderOrderAltaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\PermissionEmpresa;
use App\Models\Provider;
use App\Models\ProviderDiscount;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderStatus;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;

/**
 * Misión asistente-diario-20261217 (tanda B), unidad B1 / W9 — `proponer_compra_con_articulos`: el pedido a un proveedor dictado con todos sus
 * artículos, en UNA sola llamada y UNA sola tarjeta.
 *
 * 🔴 EL CASO REAL. Un dueño dictó por audio un pedido a su proveedor de pinturas con once artículos. El asistente sólo sabía armar la compra SIN
 * artículos y la compra con la foto de la factura; fue buscando los artículos de a uno, el turno se cortó («attempted too many times or run too long») y
 * no quedó nada cargado. Una compra con artículos existe en la pantalla de Compras: un PEDIDO en estado «En proceso», que no suma stock, ni deuda, ni
 * toca costos ni precios hasta que se lo recibe.
 *
 * Contrato que se fija (PLAN §2 B1 y §6 CA1 a CA7):
 *  - una sola llamada con el proveedor y todos los renglones deja UNA tarjeta, y no crea nada hasta confirmar;
 *  - al confirmar nace una compra «En proceso» con sus renglones (cantidad y cantidad pedida iguales, costo del sistema o el dictado), y NO se mueve
 *    stock, costo, precio, proveedor del artículo, cuenta corriente ni ofertas del proveedor;
 *  - si algo no se pudo resolver (renglón ambiguo, inexistente, sin cantidad, proveedor que no existe) no hay tarjeta: UNA respuesta `faltan` con todo
 *    junto, más `lectura` y `ya_resueltos`, y los renglones quedan guardados en el mensaje para el turno siguiente;
 *  - un texto ambiguo en el catálogo se resuelve solo si es único entre los artículos de ESE proveedor;
 *  - siempre espera el sí (también en «directo» y «resuelto»), una sola vez, con permiso de compras y con artículos del dueño;
 *  - `ProviderOrderAltaHelper::crear()` sin la clave nueva sigue registrando la oferta del proveedor (no regresión).
 *
 * Nombres inventados y prefijo «zz-w09» en los artículos para no cruzarse con los del fixture. Sin red. PHP 7.4.
 *
 * @group chat-ia
 */
class W09_Compra_con_articulos_Test extends EmpresaTestCase
{
    use OtorgaAgentesIa;

    /** Nombre del proveedor del ejemplo (inventado). */
    const PROVEEDOR = 'zz-w09 PINTURAS SUDAMERICANAS SRL';

    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    /** @var Provider */
    protected $proveedor;

    /** @var Provider Otro proveedor del mismo dueño. */
    protected $otro_proveedor;

    /** @var array<string,Article> Los cuatro artículos del pedido, por clave corta. */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba-w09']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $this->otorgar_agentes_ia($this->dueno);

        $this->poner_confianza(ConfianzaDelAgenteIaHelper::CAUTELOSO);

        $this->proveedor      = $this->crear_proveedor(self::PROVEEDOR);
        $this->otro_proveedor = $this->crear_proveedor('zz-w09 OTRA DISTRIBUIDORA SA');

        // Los cuatro artículos del pedido: cantidades 18, 18, 6 y 12 y costos 1.000, 1.100, 2.000 y 600 (CA1 y CA2).
        $this->articulos = [
            'latex'    => $this->crear_articulo('zz-w09 LATEX INTERIOR BLANCO 20L', 1000, $this->proveedor),
            'enduido'  => $this->crear_articulo('zz-w09 ENDUIDO PLASTICO 20KG', 1100, $this->proveedor),
            'sellador' => $this->crear_articulo('zz-w09 SELLADOR FIJADOR 4L', 2000, $this->proveedor),
            'esmalte'  => $this->crear_articulo('zz-w09 ESMALTE SINTETICO NEGRO 1L', 600, $this->proveedor),
        ];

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
        $this->dueno->load('extencions');
    }

    /**
     * Un proveedor del dueño con sus cuentas corrientes, como lo deja la pantalla.
     *
     * @param  string  $nombre
     * @return Provider
     */
    protected function crear_proveedor($nombre)
    {
        $proveedor = Provider::create(['user_id' => $this->dueno->id, 'name' => $nombre]);

        CreditAccountHelper::crear_credit_accounts('provider', $proveedor->id, $this->dueno->id);

        return $proveedor;
    }

    /**
     * Un artículo activo del dueño, con stock, costo y precio conocidos; del proveedor dado si se lo pasa (titular y vínculo de artículo-proveedor).
     *
     * @param  string  $nombre
     * @param  float|null  $costo
     * @param  Provider|null  $proveedor
     * @param  array  $extra  Columnas que pisan las de por defecto.
     * @return Article
     */
    protected function crear_articulo($nombre, $costo, $proveedor = null, array $extra = [])
    {
        $articulo = Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'cost'        => $costo,
            'final_price' => is_null($costo) ? 1000 : $costo * 2,
            'stock'       => 7,
            'iva_id'      => 2,
            'provider_id' => is_null($proveedor) ? null : $proveedor->id,
        ], $extra));

        if (!is_null($proveedor)) {

            $articulo->providers()->attach($proveedor->id, ['cost' => $costo]);
        }

        return $articulo;
    }

    /**
     * Una conversación del panel con el pedido del dueño y el assistant pendiente (con las herramientas de carga).
     *
     * @param  string  $pedido
     * @param  User|null  $persona  Quien charla (el dueño si no se da).
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido, $persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        return [$conversation, $this->turno($conversation, $pedido)];
    }

    /**
     * Un turno nuevo (mensaje del usuario y assistant pendiente) en una conversación existente.
     *
     * @param  AiConversation  $conversation
     * @param  string  $pedido
     * @return AiMessage
     */
    protected function turno(AiConversation $conversation, $pedido)
    {
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        return AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);
    }

    /**
     * Llama a `proponer_compra_con_articulos` por el despacho real del bucle y devuelve lo que ve el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  array  $input
     * @return array
     */
    protected function proponer($conversation, $assistant, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar('proponer_compra_con_articulos', $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        $cuerpo = json_decode($resultado['content'], true);

        return is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultado['content']];
    }

    /**
     * El `input` de la herramienta con los renglones dados.
     *
     * @param  array  $items
     * @param  string|null  $proveedor  El proveedor dicho (el de la escena si no se da).
     * @return array
     */
    protected function input(array $items, $proveedor = null)
    {
        return ['proveedor' => is_null($proveedor) ? self::PROVEEDOR : $proveedor, 'items' => $items];
    }

    /** Los cuatro renglones del pedido de CA1: 18, 18, 6 y 12 unidades, por el nombre exacto. */
    protected function cuatro_renglones()
    {
        return [
            ['articulo' => $this->articulos['latex']->name, 'cantidad' => 18],
            ['articulo' => $this->articulos['enduido']->name, 'cantidad' => 18],
            ['articulo' => $this->articulos['sellador']->name, 'cantidad' => 6],
            ['articulo' => $this->articulos['esmalte']->name, 'cantidad' => 12],
        ];
    }

    /**
     * Confirma una tarjeta por el endpoint real, como el botón de la pantalla.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  int  $tarjeta_id
     * @param  User|null  $persona  Quien confirma (el dueño si no se da).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id, $persona = null)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        Auth::forgetGuards();
        $this->actingAs(is_null($persona) ? $this->dueno : User::find($persona->id), 'web');

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * Las compras del dueño al proveedor dado.
     *
     * @param  Provider  $proveedor
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function compras_de(Provider $proveedor)
    {
        return ProviderOrder::where('user_id', $this->dueno->id)->where('provider_id', $proveedor->id)->get();
    }

    /**
     * Las filas del pivot compra-artículo de una compra, por id de artículo.
     *
     * @param  ProviderOrder  $compra
     * @return array<int,object>
     */
    protected function renglones_de(ProviderOrder $compra)
    {
        $filas = [];

        foreach (DB::table('article_provider_order')->where('provider_order_id', $compra->id)->get() as $fila) {

            $filas[(int) $fila->article_id] = $fila;
        }

        return $filas;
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
     * @param  AiConversation  $conversation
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
     * @return User
     */
    protected function empleado(array $slugs)
    {
        $empleado = User::create([
            'name'             => 'zz-w09 empleado ' . uniqid(),
            'email'            => 'empleado-w09-' . uniqid() . '@test.local',
            'doc_number'       => 'DOC-W09-' . uniqid(),
            'password'         => Hash::make('clave-w09'),
            'visible_password' => 'clave-w09',
            'owner_id'         => $this->dueno->id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {

            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {

                $permiso = PermissionEmpresa::forceCreate(['name' => 'zz-w09 ' . $slug, 'slug' => $slug, 'model_name' => explode('.', $slug)[0]]);
            }

            $ids[] = (int) $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }

    // ---------------------------------------------------------------------
    // CA1 a CA7
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA1: el proveedor, cuatro artículos y sus cantidades (18, 18, 6 y 12) en una sola llamada dejan UNA tarjeta con los cuatro renglones. Todavía no
     * se creó ninguna compra.
     *
     * @test
     */
    public function test_ca1_dicta_el_pedido_y_queda_una_sola_tarjeta()
    {
        list($conversation, $assistant) = $this->conversacion('Pedile a pinturas sudamericanas 18 de latex, 18 de enduido, 6 de sellador y 12 de esmalte');

        $respuesta = $this->proponer($conversation, $assistant, $this->input($this->cuatro_renglones()));

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertArrayHasKey('tarjeta_id', $respuesta);

        $this->assertSame(1, $this->tarjetas_en($conversation), 'Una sola tarjeta para todo el pedido.');
        $this->assertSame('compra_con_articulos', AiMessageAction::find($respuesta['tarjeta_id'])->tipo);

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']);

        $this->assertStringContainsString('PINTURAS SUDAMERICANAS SRL', $texto, 'La tarjeta dice a qué proveedor.');

        foreach ($this->articulos as $articulo) {

            $this->assertStringContainsString($articulo->name, $texto, 'Un renglón por artículo: falta «' . $articulo->name . '».');
        }

        foreach (['18 ×', '6 ×', '12 ×'] as $cantidad) {

            $this->assertStringContainsString($cantidad, $texto, 'La tarjeta dice la cantidad de cada renglón («' . $cantidad . '»).');
        }

        $this->assertSame(0, $this->compras_de($this->proveedor)->count(), 'Proponer no crea la compra.');
    }

    /**
     * 🔴 CA2: al confirmar hay UNA compra «En proceso» con los cuatro renglones, cantidad y cantidad pedida iguales y el costo del sistema. Con costos 1.000,
     * 1.100, 2.000 y 600 la tarjeta dice $57.000 y la compra da ese total. NO cambian stock, costo, precio ni proveedor del artículo, y no hay movimientos de
     * stock, de cuenta corriente ni ofertas nuevas del proveedor (es un pedido, no una recepción).
     *
     * @test
     */
    public function test_ca2_al_confirmar_es_un_pedido_que_no_mueve_stock_deuda_ni_costos()
    {
        list($conversation, $assistant) = $this->conversacion('Pedile a pinturas sudamericanas 18 de latex, 18 de enduido, 6 de sellador y 12 de esmalte');

        $respuesta = $this->proponer($conversation, $assistant, $this->input($this->cuatro_renglones()));

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        // 18×1.000 + 18×1.100 + 6×2.000 + 12×600 = 57.000, y la tarjeta lo dice.
        $this->assertStringContainsString('57.000', $this->tarjeta_como_texto($respuesta['tarjeta_id']), 'La tarjeta dice el costo estimado.');

        $antes = [];

        foreach ($this->articulos as $clave => $articulo) {

            $fila = Article::find($articulo->id);
            $antes[$clave] = [(float) $fila->stock, (float) $fila->cost, (float) $fila->final_price, (int) $fila->provider_id];
        }

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $compras = $this->compras_de($this->proveedor);

        $this->assertCount(1, $compras, 'La confirmación crea UNA compra.');

        $compra = $compras[0];

        $this->assertSame('En proceso', ProviderOrderStatus::find($compra->provider_order_status_id)->name);
        $this->assertSame(0, (int) $compra->update_stock, 'Es un pedido: no suma stock.');
        $this->assertSame(0, (int) $compra->generate_current_acount, 'Es un pedido: no genera deuda.');
        $this->assertSame(0, (int) $compra->update_prices, 'Es un pedido: no toca costos ni precios.');
        $this->assertEqualsWithDelta(57000.0, (float) $compra->total, 0.01, 'La compra da el mismo total que la tarjeta.');

        $renglones = $this->renglones_de($compra);

        $this->assertCount(4, $renglones);

        $esperado = ['latex' => [18, 1000], 'enduido' => [18, 1100], 'sellador' => [6, 2000], 'esmalte' => [12, 600]];

        foreach ($esperado as $clave => $cantidad_y_costo) {

            $fila = $renglones[(int) $this->articulos[$clave]->id];

            $this->assertEqualsWithDelta($cantidad_y_costo[0], (float) $fila->amount, 0.0001, $clave . ': cantidad.');
            $this->assertEqualsWithDelta($cantidad_y_costo[0], (float) $fila->amount_pedida, 0.0001, $clave . ': cantidad pedida igual a la cantidad.');
            $this->assertEqualsWithDelta($cantidad_y_costo[1], (float) $fila->cost, 0.0001, $clave . ': costo del sistema.');
        }

        foreach ($this->articulos as $clave => $articulo) {

            $fila = Article::find($articulo->id);

            $this->assertSame($antes[$clave], [(float) $fila->stock, (float) $fila->cost, (float) $fila->final_price, (int) $fila->provider_id], $clave . ': el pedido no cambia stock, costo, precio ni proveedor.');
        }

        $ids = array_map(function ($articulo) {
            return (int) $articulo->id;
        }, array_values($this->articulos));

        $this->assertSame(0, DB::table('stock_movements')->whereIn('article_id', $ids)->count(), 'Cero movimientos de stock.');
        $this->assertSame(0, DB::table('current_acounts')->where('provider_order_id', $compra->id)->count(), 'Cero movimientos de cuenta corriente.');
        $this->assertSame(0, DB::table('provider_price_offers')->where('provider_id', $this->proveedor->id)->whereIn('article_id', $ids)->count(), 'Un costo estimado no es una oferta del proveedor.');
    }

    /**
     * 🔴 CA3: con dos renglones ambiguos, uno inexistente y el proveedor mal dicho no hay tarjeta: UNA respuesta que pregunta las cuatro cosas juntas, con los
     * renglones seguros en `ya_resueltos` y la `lectura` completa. Los renglones quedan guardados en el mensaje para el turno siguiente.
     *
     * @test
     */
    public function test_ca3_lo_dudoso_se_pregunta_todo_junto_y_lo_seguro_se_recuerda()
    {
        // Dos artículos que encajan con «brocha» y dos con «rodillo»: ninguno es del proveedor del pedido (no hay con qué desempatar).
        $this->crear_articulo('zz-w09 BROCHA CERDA 2 PULGADAS', 300, $this->otro_proveedor);
        $this->crear_articulo('zz-w09 BROCHA CERDA 3 PULGADAS', 400, $this->otro_proveedor);
        $this->crear_articulo('zz-w09 RODILLO LANA 22CM', 500, $this->otro_proveedor);
        $this->crear_articulo('zz-w09 RODILLO ESPUMA 22CM', 450, $this->otro_proveedor);

        list($conversation, $assistant) = $this->conversacion('Pedile a los de pintureria del sur: latex, enduido, brocha, rodillo y una hidrolavadora');

        $respuesta = $this->proponer($conversation, $assistant, $this->input([
            ['articulo' => $this->articulos['latex']->name, 'cantidad' => 18],
            ['articulo' => $this->articulos['enduido']->name, 'cantidad' => 18],
            ['articulo' => 'zz-w09 brocha', 'cantidad' => 6],
            ['articulo' => 'zz-w09 rodillo', 'cantidad' => 12],
            ['articulo' => 'zz-w09 hidrolavadora industrial', 'cantidad' => 1],
        ], 'zz-w09 pintureria del sur'));

        $this->assertFalse(!empty($respuesta['ok']), 'Con algo sin resolver no hay tarjeta.');
        $this->assertSame(0, $this->tarjetas_en($conversation));
        $this->assertSame(0, ProviderOrder::where('user_id', $this->dueno->id)->count());

        $this->assertNotEmpty($respuesta['faltan']);
        $this->assertGreaterThanOrEqual(4, count($respuesta['faltan']), 'Se preguntan juntas las cuatro cosas: el proveedor, la brocha, el rodillo y la hidrolavadora.');

        $faltan = json_encode($respuesta['faltan'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach (['pintureria del sur', 'brocha', 'rodillo', 'hidrolavadora'] as $dicho) {

            $this->assertStringContainsString($dicho, $faltan, 'La pregunta incluye «' . $dicho . '».');
        }

        // Los seguros viajan en `ya_resueltos` con su id; la lectura trae los cinco renglones con su estado.
        $this->assertArrayHasKey('ya_resueltos', $respuesta);
        $resueltos = array_column($respuesta['ya_resueltos'], 'articulo_id');

        $this->assertEqualsCanonicalizing([(int) $this->articulos['latex']->id, (int) $this->articulos['enduido']->id], array_map('intval', $resueltos));

        $this->assertArrayHasKey('lectura', $respuesta);
        $this->assertCount(5, $respuesta['lectura']);

        // Quedan en el mensaje del asistente para el turno siguiente, con la nota que ya habla de la compra.
        $guardado = $assistant->fresh()->renglones_resueltos;

        $this->assertNotEmpty($guardado, 'Los renglones leídos se guardan en el mensaje.');

        $ids_guardados = [];

        foreach ((array) $guardado as $renglon) {

            if (isset($renglon['articulo_id'])) {

                $ids_guardados[] = (int) $renglon['articulo_id'];
            }
        }

        $this->assertContains((int) $this->articulos['latex']->id, $ids_guardados);
        $this->assertContains((int) $this->articulos['enduido']->id, $ids_guardados);

        $this->assertStringContainsString('de la compra en armado', RenglonesResueltosIaHelper::para_historial($assistant->fresh()));
    }

    /**
     * 🔴 CA4: un texto ambiguo en el catálogo que es único entre los artículos del proveedor se resuelve solo; si entre los de ese proveedor hay dos, se
     * pregunta (con los dos ids).
     *
     * @test
     */
    public function test_ca4_lo_ambiguo_se_resuelve_entre_los_articulos_del_proveedor()
    {
        $del_proveedor = $this->crear_articulo('zz-w09 RODILLO LANA 22CM', 500, $this->proveedor);
        $this->crear_articulo('zz-w09 RODILLO ESPUMA 22CM', 450, $this->otro_proveedor);

        list($conversation, $assistant) = $this->conversacion('Pedile 12 rodillos');

        $respuesta = $this->proponer($conversation, $assistant, $this->input([['articulo' => 'zz-w09 rodillo', 'cantidad' => 12]]));

        $this->assertTrue(!empty($respuesta['ok']), 'Entre los artículos del proveedor hay uno solo: se toma. ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString($del_proveedor->name, $this->tarjeta_como_texto($respuesta['tarjeta_id']));
        $this->assertStringNotContainsString('RODILLO ESPUMA', $this->tarjeta_como_texto($respuesta['tarjeta_id']));

        // Si el proveedor tiene los dos, se pregunta cuál.
        $otro_del_proveedor = $this->crear_articulo('zz-w09 RODILLO ANTIGOTA 22CM', 700, $this->proveedor);

        $assistant_2 = $this->turno($conversation, 'Pedile 12 rodillos');

        $segunda = $this->proponer($conversation, $assistant_2, $this->input([['articulo' => 'zz-w09 rodillo', 'cantidad' => 12]]));

        $this->assertFalse(!empty($segunda['ok']), 'Con dos candidatos del mismo proveedor no se elige.');
        $this->assertNotEmpty($segunda['faltan']);

        $texto = json_encode($segunda, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertStringContainsString((string) $del_proveedor->id, $texto, 'Se ofrecen los dos con su id.');
        $this->assertStringContainsString((string) $otro_del_proveedor->id, $texto);
    }

    /**
     * 🔴 CA5: el costo dictado reemplaza al del sistema en la compra y no en el artículo; sin costo la tarjeta lo dice y no muestra un total parcial; el mismo
     * artículo dos veces es un renglón con la suma (y con dos costos distintos se pregunta); una cantidad ausente se pregunta y nunca vale 1.
     *
     * @test
     */
    public function test_ca5_costo_dictado_sin_costo_repetido_y_sin_cantidad()
    {
        // a) Costo dictado: la compra queda con 1.500 y el artículo conserva su 1.000.
        list($conversation, $assistant) = $this->conversacion('Pedile 10 de latex a 1500');

        $dictado = $this->proponer($conversation, $assistant, $this->input([['articulo' => $this->articulos['latex']->name, 'cantidad' => 10, 'costo' => 1500]]));

        $this->assertTrue(!empty($dictado['ok']), json_encode($dictado, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('15.000', $this->tarjeta_como_texto($dictado['tarjeta_id']), '10 × 1.500 = 15.000.');

        $this->confirmar($conversation, $assistant, $dictado['tarjeta_id'])->assertStatus(200);

        $compra = $this->compras_de($this->proveedor)[0];
        $fila = $this->renglones_de($compra)[(int) $this->articulos['latex']->id];

        $this->assertEqualsWithDelta(1500.0, (float) $fila->cost, 0.0001, 'En la compra va el costo dictado.');
        $this->assertEqualsWithDelta(1000.0, (float) Article::find($this->articulos['latex']->id)->cost, 0.0001, 'El artículo no cambia de costo.');

        // b) Un renglón sin costo en el sistema ni dictado: va igual, la tarjeta lo dice y no muestra la suma de los demás.
        $sin_costo = $this->crear_articulo('zz-w09 DILUYENTE SIN COSTO 1L', null, $this->proveedor, ['cost' => null]);

        list($conversation_b, $assistant_b) = $this->conversacion('Pedile 10 de enduido y 3 de diluyente');

        $parcial = $this->proponer($conversation_b, $assistant_b, $this->input([
            ['articulo' => $this->articulos['enduido']->name, 'cantidad' => 10, 'costo' => 500],
            ['articulo' => $sin_costo->name, 'cantidad' => 3],
        ]));

        $this->assertTrue(!empty($parcial['ok']), json_encode($parcial, JSON_UNESCAPED_UNICODE));

        $texto = $this->tarjeta_como_texto($parcial['tarjeta_id']);

        $this->assertStringContainsString($sin_costo->name, $texto, 'El renglón sin costo va igual.');
        $this->assertStringContainsStringIgnoringCase('sin costo', $texto, 'La tarjeta dice que a ese renglón le falta el costo.');
        $this->assertStringNotContainsString('5.000', $texto, 'No se muestra un total que le falta un renglón.');

        // c) El mismo artículo dos veces con el mismo costo: un renglón con la suma.
        list($conversation_c, $assistant_c) = $this->conversacion('Pedile 6 de sellador y después 4 más de sellador');

        $repetido = $this->proponer($conversation_c, $assistant_c, $this->input([
            ['articulo' => $this->articulos['sellador']->name, 'cantidad' => 6],
            ['articulo' => $this->articulos['sellador']->name, 'cantidad' => 4],
        ]));

        $this->assertTrue(!empty($repetido['ok']), json_encode($repetido, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('10 ×', $this->tarjeta_como_texto($repetido['tarjeta_id']), 'Un renglón con la suma de las cantidades.');

        $this->confirmar($conversation_c, $assistant_c, $repetido['tarjeta_id'])->assertStatus(200);

        $compra_c = ProviderOrder::where('user_id', $this->dueno->id)->orderBy('id', 'DESC')->first();
        $filas = DB::table('article_provider_order')->where('provider_order_id', $compra_c->id)->where('article_id', $this->articulos['sellador']->id)->get();

        $this->assertCount(1, $filas, 'Una sola fila para el artículo.');
        $this->assertEqualsWithDelta(10.0, (float) $filas[0]->amount, 0.0001);

        // d) El mismo artículo con dos costos dictados distintos: se pregunta.
        list($conversation_d, $assistant_d) = $this->conversacion('Pedile 6 de esmalte a 600 y 4 a 700');

        $dos_costos = $this->proponer($conversation_d, $assistant_d, $this->input([
            ['articulo' => $this->articulos['esmalte']->name, 'cantidad' => 6, 'costo' => 600],
            ['articulo' => $this->articulos['esmalte']->name, 'cantidad' => 4, 'costo' => 700],
        ]));

        $this->assertFalse(!empty($dos_costos['ok']));
        $this->assertNotEmpty($dos_costos['faltan'], 'Con dos costos distintos para el mismo artículo se pregunta cuál.');
        $this->assertSame(0, $this->tarjetas_en($conversation_d));

        // e) Cantidad ausente o no positiva: se pregunta, nunca se carga un 1.
        foreach ([[], ['cantidad' => 0], ['cantidad' => '']] as $cantidad) {

            list($conversation_e, $assistant_e) = $this->conversacion('Pedile latex');

            $sin_cantidad = $this->proponer($conversation_e, $assistant_e, $this->input([array_merge(['articulo' => $this->articulos['latex']->name], $cantidad)]));

            $this->assertFalse(!empty($sin_cantidad['ok']), 'Sin cantidad no hay tarjeta: ' . json_encode($cantidad));
            $this->assertNotEmpty($sin_cantidad['faltan']);
            $this->assertSame(0, $this->tarjetas_en($conversation_e));
        }
    }

    /**
     * 🔴 CA6: en «directo» y «resuelto» también espera el sí (son cantidades dictadas por audio); dos confirmaciones crean UNA compra; sin permiso de compras
     * o con un artículo de otro dueño no crea nada.
     *
     * @test
     */
    public function test_ca6_siempre_espera_el_si_una_vez_con_permiso_y_del_dueno()
    {
        // a) Ningún modo la ejecuta sola.
        foreach ([ConfianzaDelAgenteIaHelper::DIRECTO, ConfianzaDelAgenteIaHelper::RESUELTO] as $modo) {

            $this->poner_confianza($modo);

            list($conversation, $assistant) = $this->conversacion('Pedile a pinturas sudamericanas 18 de latex');

            $respuesta = $this->proponer($conversation, $assistant, $this->input([['articulo' => $this->articulos['latex']->name, 'cantidad' => 18]]));

            $this->assertTrue(!empty($respuesta['ok']), $modo . ': ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($respuesta['tarjeta_id'])->estado_guardado(), $modo . ': queda esperando el sí.');
            $this->assertSame(0, $this->compras_de($this->proveedor)->count(), $modo . ': no se creó nada.');
        }

        // b) Dos confirmaciones seguidas de la misma tarjeta: una sola compra.
        $this->poner_confianza(ConfianzaDelAgenteIaHelper::CAUTELOSO);

        list($conversation_b, $assistant_b) = $this->conversacion('Pedile 18 de latex');

        $tarjeta = $this->proponer($conversation_b, $assistant_b, $this->input([['articulo' => $this->articulos['latex']->name, 'cantidad' => 18]]));

        $this->confirmar($conversation_b, $assistant_b, $tarjeta['tarjeta_id'])->assertStatus(200);
        $this->confirmar($conversation_b, $assistant_b, $tarjeta['tarjeta_id']);

        $this->assertSame(1, $this->compras_de($this->proveedor)->count(), 'Dos sí no crean dos compras.');
    }

    /**
     * 🔴 CA6 (permisos y dueño): un empleado sin el permiso de compras no arma la tarjeta; si se lo sacan después de proponer, confirmar no crea nada; y un
     * artículo que ya no es del dueño frena la ejecución.
     *
     * @test
     */
    public function test_ca6_sin_permiso_de_compras_o_con_un_articulo_ajeno_no_crea_nada()
    {
        // a) Sin permiso al proponer.
        $sin_permiso = $this->empleado(['article.index']);

        list($conversation, $assistant) = $this->conversacion('Pedile 18 de latex', $sin_permiso);

        $respuesta = $this->proponer($conversation, $assistant, $this->input([['articulo' => $this->articulos['latex']->name, 'cantidad' => 18]]));

        $this->assertFalse(!empty($respuesta['ok']));
        $this->assertNotEmpty($respuesta['error'], 'Se le cuenta el motivo: no tiene permiso.');
        $this->assertSame(0, $this->tarjetas_en($conversation));

        // b) Con permiso al proponer y sin él al confirmar.
        $con_permiso = $this->empleado(['provider_order.store']);

        list($conversation_b, $assistant_b) = $this->conversacion('Pedile 18 de latex', $con_permiso);

        $tarjeta = $this->proponer($conversation_b, $assistant_b, $this->input([['articulo' => $this->articulos['latex']->name, 'cantidad' => 18]]));

        $this->assertTrue(!empty($tarjeta['ok']), json_encode($tarjeta, JSON_UNESCAPED_UNICODE));

        $con_permiso->permissions()->sync([]);

        // El endpoint del panel es sólo del dueño (middleware solo_el_dueno_ia): un empleado recibe 403 antes de llegar al ejecutor.
        $this->confirmar($conversation_b, $assistant_b, $tarjeta['tarjeta_id'], $con_permiso)->assertStatus(403);

        // El camino que sí usa un empleado (el «sí» por WhatsApp llega al mismo ejecutor): sin el permiso, el rechazo es un 422.
        $directo = EjecutorAccionesIaHelper::confirmar($conversation_b, $tarjeta['tarjeta_id'], User::find($con_permiso->id), function () {
            return 0;
        });

        $this->assertSame(422, $directo['status'], 'El ejecutor rechaza al empleado sin permiso de compras.');
        $this->assertSame(0, $this->compras_de($this->proveedor)->count(), 'Sin permiso al confirmar no se crea la compra.');

        // c) El artículo pasa a otro dueño entre la propuesta y el sí.
        $otro_dueno = User::create(['name' => 'zz-w09 otro dueno', 'email' => 'otro-dueno-w09-' . uniqid() . '@test.local', 'password' => Hash::make('x')]);

        list($conversation_c, $assistant_c) = $this->conversacion('Pedile 18 de enduido');

        $segunda = $this->proponer($conversation_c, $assistant_c, $this->input([['articulo' => $this->articulos['enduido']->name, 'cantidad' => 18]]));

        $this->assertTrue(!empty($segunda['ok']), json_encode($segunda, JSON_UNESCAPED_UNICODE));

        Article::where('id', $this->articulos['enduido']->id)->update(['user_id' => $otro_dueno->id]);

        $this->confirmar($conversation_c, $assistant_c, $segunda['tarjeta_id'])->assertStatus(422);
        $this->assertSame(0, $this->compras_de($this->proveedor)->count(), 'Un artículo ajeno frena la compra.');
    }

    /**
     * CA7 (no regresión, ya verde): el alta de la pantalla —`ProviderOrderAltaHelper::crear()` sin la clave nueva `catalogar_costo_del_proveedor`— sigue
     * registrando la oferta del proveedor. El asistente es el único que la apaga.
     *
     * @test
     */
    public function test_ca7_la_compra_de_la_pantalla_sigue_registrando_la_oferta()
    {
        $articulo = $this->articulos['latex'];

        $estado = ProviderOrderStatus::firstOrCreate(['name' => 'En proceso']);

        $compra = ProviderOrderAltaHelper::crear([
            'user_id'                  => $this->dueno->id,
            'provider_id'              => $this->proveedor->id,
            'provider_order_status_id' => $estado->id,
            'modo_facturacion'         => 'manual',
            'update_prices'            => 0,
            'update_stock'             => 0,
            'generate_current_acount'  => 0,
            'total_with_iva'           => 1,
            'moneda_id'                => 1,
            'precios_incluyen_iva'     => 0,
            'articles'                 => [[
                'id'            => $articulo->id,
                'bar_code'      => null,
                'provider_code' => null,
                'pivot'         => ['amount' => 5, 'amount_pedida' => 5, 'cost' => 1234],
            ]],
        ]);

        $ofertas = DB::table('provider_price_offers')
            ->where('provider_id', $this->proveedor->id)
            ->where('article_id', $articulo->id)
            ->where('referencia_id', $compra->id)
            ->count();

        $this->assertSame(1, $ofertas, 'Sin la clave nueva, la compra registra la oferta del proveedor como siempre.');
    }

    // ---------------------------------------------------------------------
    // Ronda 2 de la revisión (hallazgos 1 a 3)
    // ---------------------------------------------------------------------

    /**
     * 🔴 R2-1 — El total de la tarjeta sale de la misma cuenta que la compra: `get_total_article()` multiplica por la presentación. Con presentación 12 y costo
     * 1.000, dos unidades son $24.000 (y no $2.000), la tarjeta lo dice y la compra creada da lo mismo.
     *
     * @test
     */
    public function test_r2_el_total_de_la_tarjeta_multiplica_por_la_presentacion_como_la_compra()
    {
        $caja = $this->crear_articulo('zz-w09 TORNILLO CAJA X12', 1000, $this->proveedor, ['presentacion' => 12]);

        list($conversation, $assistant) = $this->conversacion('Pedile 2 cajas de tornillos');

        $respuesta = $this->proponer($conversation, $assistant, $this->input([['articulo' => $caja->name, 'cantidad' => 2]]));

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']);

        $this->assertStringContainsString('24.000', $texto, 'La tarjeta usa la cuenta de la compra (por presentación).');
        $this->assertStringContainsStringIgnoringCase('presentación', $texto, 'La tarjeta dice que el costo es por presentación.');

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(24000.0, (float) $this->compras_de($this->proveedor)[0]->total, 0.01, 'La compra da el mismo total que la tarjeta.');
    }

    /**
     * 🔴 R2-1 — Si el proveedor tiene una bonificación, la compra la aplica al crearse: la tarjeta no da un total que después no coincide, y lo avisa ANTES del sí.
     *
     * @test
     */
    public function test_r2_con_bonificacion_del_proveedor_no_da_un_total_y_lo_avisa_antes_del_si()
    {
        ProviderDiscount::create(['provider_id' => $this->proveedor->id, 'percentage' => 10, 'nombre' => 'zz-w09 pago contado']);

        list($conversation, $assistant) = $this->conversacion('Pedile 2 de latex');

        $respuesta = $this->proponer($conversation, $assistant, $this->input([['articulo' => $this->articulos['latex']->name, 'cantidad' => 2]]));

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']);

        $this->assertStringContainsStringIgnoringCase('bonificaci', $texto, 'Se avisa de la bonificación antes del sí.');
        $this->assertStringNotContainsString('2.000', $texto, 'Sin total: la compra lo calcula con la bonificación.');
    }

    /**
     * 🔴 R2-2 — Un costo dictado en un artículo con costo en dólares conserva la moneda del artículo (como la pantalla) y la tarjeta dice «USD». Si la persona dijo
     * otra moneda, se pregunta: nunca se pasa a pesos en silencio.
     *
     * @test
     */
    public function test_r2_un_costo_dictado_en_un_articulo_en_dolares_sigue_en_dolares()
    {
        $en_dolares = $this->crear_articulo('zz-w09 IMPORTADO EN DOLARES', 10, $this->proveedor, ['cost_in_dollars' => 1]);

        list($conversation, $assistant) = $this->conversacion('Pedile 5 importados a 12');

        $respuesta = $this->proponer($conversation, $assistant, $this->input([['articulo' => $en_dolares->name, 'cantidad' => 5, 'costo' => 12]]));

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('USD', $this->tarjeta_como_texto($respuesta['tarjeta_id']), 'La tarjeta dice la moneda.');

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $fila = $this->renglones_de($this->compras_de($this->proveedor)[0])[(int) $en_dolares->id];

        $this->assertSame(1, (int) $fila->cost_in_dollars, 'El renglón conserva la moneda del artículo.');
        $this->assertEqualsWithDelta(12.0, (float) $fila->cost, 0.0001);

        // Cambio de contrato (ronda 2, segunda vuelta): la pregunta por la moneda se elimina. Si la persona dijo pesos para un artículo cargado en dólares, se
        // respeta en ESE renglón, la tarjeta lo muestra y avisa que el artículo está cargado en dólares.
        list($conversation_b, $assistant_b) = $this->conversacion('Pedile 5 importados a 12 mil pesos');

        $en_pesos = $this->proponer($conversation_b, $assistant_b, $this->input([['articulo' => $en_dolares->name, 'cantidad' => 5, 'costo' => 12000, 'moneda' => 'pesos']]));

        $this->assertTrue(!empty($en_pesos['ok']), 'Dijo la moneda: se respeta, no se pregunta. ' . json_encode($en_pesos, JSON_UNESCAPED_UNICODE));

        $texto = $this->tarjeta_como_texto($en_pesos['tarjeta_id']);

        $this->assertStringContainsString('$ 12.000 c/u', $texto, 'La tarjeta muestra los pesos dichos.');
        $this->assertStringContainsString($en_dolares->name . ' está cargado en dólares', $texto, 'Avisa que la moneda difiere de la del artículo.');
        $this->assertStringContainsString('60.000', $texto, 'Con el renglón en pesos el total se muestra.');

        $this->confirmar($conversation_b, $assistant_b, $en_pesos['tarjeta_id'])->assertStatus(200);

        $compras = $this->compras_de($this->proveedor);
        $fila_b = $this->renglones_de($compras[count($compras) - 1])[(int) $en_dolares->id];

        $this->assertSame(0, (int) $fila_b->cost_in_dollars, 'La compra guarda la moneda dicha.');
        $this->assertEqualsWithDelta(12000.0, (float) $fila_b->cost, 0.0001);
    }

    /**
     * 🔴 R2-2 (otro sentido) — Un artículo cargado en pesos con un costo dictado en dólares: la tarjeta dice «USD 95,00 c/u», avisa que el artículo está cargado en
     * pesos, no muestra total (hay un renglón en dólares) y lo dice; la compra guarda cost_in_dollars. Sin moneda dicha queda la del artículo.
     *
     * @test
     */
    public function test_r2_un_costo_dictado_en_dolares_para_un_articulo_en_pesos()
    {
        $en_pesos = $this->crear_articulo('zz-w09 NACIONAL EN PESOS', 9000, $this->proveedor);

        list($conversation, $assistant) = $this->conversacion('Pedile 2 a 95 dólares');

        $respuesta = $this->proponer($conversation, $assistant, $this->input([['articulo' => $en_pesos->name, 'cantidad' => 2, 'costo' => 95, 'moneda' => 'dolares']]));

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']);

        $this->assertStringContainsString('USD 95,00 c/u', $texto);
        $this->assertStringContainsString($en_pesos->name . ' está cargado en pesos', $texto);
        $this->assertStringNotContainsString('190', $texto, 'Con un renglón en dólares no se muestra total.');

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $fila = $this->renglones_de($this->compras_de($this->proveedor)[0])[(int) $en_pesos->id];

        $this->assertSame(1, (int) $fila->cost_in_dollars);
        $this->assertEqualsWithDelta(95.0, (float) $fila->cost, 0.0001);

        // Sin moneda dicha, queda la del artículo y no hay aviso.
        list($conversation_b, $assistant_b) = $this->conversacion('Pedile 2 a 9500');

        $sin_decir = $this->proponer($conversation_b, $assistant_b, $this->input([['articulo' => $en_pesos->name, 'cantidad' => 2, 'costo' => 9500]]));

        $this->assertTrue(!empty($sin_decir['ok']));
        $this->assertStringContainsString('$ 9.500 c/u', $this->tarjeta_como_texto($sin_decir['tarjeta_id']));
        $this->assertStringNotContainsString('está cargado en', $this->tarjeta_como_texto($sin_decir['tarjeta_id']));
    }

    /**
     * 🔴 R2-3 — Una medida dicha que no figura entera en el nombre del artículo elegido vuelve dudosa: «barniz marino 4» no es BARNIZ MARINO 40L y «thinner 1» no
     * es THINNER 1/2L. Con la medida entera («40») sí se toma.
     *
     * @test
     */
    public function test_r2_un_numero_dicho_tiene_que_ser_una_medida_entera_del_nombre()
    {
        $this->crear_articulo('zz-w09 BARNIZ MARINO 40L', 5000, $this->proveedor);
        $this->crear_articulo('zz-w09 THINNER 1/2L', 800, $this->proveedor);

        foreach (['zz-w09 barniz marino 4', 'zz-w09 thinner 1'] as $dicho) {

            list($conversation, $assistant) = $this->conversacion('Pedile ' . $dicho);

            $respuesta = $this->proponer($conversation, $assistant, $this->input([['articulo' => $dicho, 'cantidad' => 3]]));

            $this->assertFalse(!empty($respuesta['ok']), '«' . $dicho . '»: la medida no figura entera, no hay tarjeta.');
            $this->assertNotEmpty($respuesta['faltan']);
            $this->assertSame(0, $this->tarjetas_en($conversation));
        }

        list($conversation_b, $assistant_b) = $this->conversacion('Pedile barniz marino 40');

        $entera = $this->proponer($conversation_b, $assistant_b, $this->input([['articulo' => 'zz-w09 barniz marino 40', 'cantidad' => 3]]));

        $this->assertTrue(!empty($entera['ok']), 'Con la medida entera se toma: ' . json_encode($entera, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Retoques de B1 — «u$d», «u$s», «usd», «us$» y «dólar/es» son dólares; sólo «pesos», «$» y «ars» son pesos; cualquier otro texto es como si no se hubiera dicho
     * (queda la moneda del artículo). Y la pregunta por costos distintos del mismo artículo nombra la moneda.
     *
     * @test
     */
    public function test_r3_la_moneda_dicha_se_lee_estricta_y_la_pregunta_nombra_la_moneda()
    {
        $en_pesos = $this->crear_articulo('zz-w09 LECTURA DE MONEDA', 9000, $this->proveedor);

        foreach (['u$d' => 'USD', 'u$s' => 'USD', 'usd' => 'USD', 'us$' => 'USD', 'dólares' => 'USD', 'pesos' => '$ 95', '$' => '$ 95', 'ars' => '$ 95', 'bitcoin' => '$ 95', 'u$' => '$ 95'] as $dicho => $esperado) {

            list($conversation, $assistant) = $this->conversacion('Pedile 2 a 95');

            $respuesta = $this->proponer($conversation, $assistant, $this->input([['articulo' => $en_pesos->name, 'cantidad' => 2, 'costo' => 95, 'moneda' => $dicho]]));

            $this->assertTrue(!empty($respuesta['ok']), '«' . $dicho . '»: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
            $this->assertStringContainsString($esperado . ($esperado === 'USD' ? ' 95,00 c/u' : ' c/u'), $this->tarjeta_como_texto($respuesta['tarjeta_id']), '«' . $dicho . '» se lee como ' . $esperado);
        }

        list($conversation_b, $assistant_b) = $this->conversacion('Pedile 2 a 95 pesos y 2 a 95 dólares');

        $dos = $this->proponer($conversation_b, $assistant_b, $this->input([
            ['articulo' => $en_pesos->name, 'cantidad' => 2, 'costo' => 95, 'moneda' => 'pesos'],
            ['articulo' => $en_pesos->name, 'cantidad' => 2, 'costo' => 95, 'moneda' => 'usd'],
        ]));

        $this->assertFalse(!empty($dos['ok']));

        $pregunta = json_encode($dos['faltan'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('$ 95 y USD 95,00', $pregunta, 'La pregunta nombra la moneda de cada costo.');
    }
}
