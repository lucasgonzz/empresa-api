<?php

namespace Tests\Feature\ChatIa;

use App\Events\BackgroundProcessUpdated;
use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionesIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\MasiveUpdate;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261202 (P2) — el código de proveedor como campo de la actualización masiva por filtro.
 *
 * 🔴 EL CASO REAL (Ferre Total, conversaciones 100 y 101). Pablo pidió «a todos los códigos del proveedor ROMBOIDAL
 * sacales el cero de adelante». El asistente dijo que no había edición masiva del código de proveedor y, al recortar
 * los códigos a mano con el modelo, propuso cambios erróneos («020721→ 721», «0130110 → 30110», «040110 → 1010»).
 *
 * Lo que protege este archivo (`proponer_actualizacion_masiva` con `campo: codigo_de_proveedor`):
 *  - CA7: la tarjeta trae los códigos CALCULADOS por el sistema (nunca por el modelo) y no toca nada al proponer;
 *  - CA8: al confirmar cambian el código del artículo y el de la fila del proveedor en `article_provider`, sólo
 *    del proveedor pedido y sólo del dueño;
 *  - CA9: se revierte desde el historial;
 *  - CA10: lo que quedaría repetido o vacío se avisa y no se aplica;
 *  - CA11: validaciones (filtro por proveedor, tarjeta aparte, prefijo obligatorio) y `agregar_prefijo`;
 *  - CA12: la cola sólo toca lo que vio la persona y rechequea repetidos;
 *  - CA13: la herramienta admite el campo y las tres operaciones nuevas, al final de cada enum.
 *
 * Fixtures: los 20 artículos del caso real con el proveedor «ROMBOIDAL S.A.» (código del artículo = código de su
 * fila de `article_provider`), más un proveedor «OTRO P226» y un dueño ajeno con su propio «ROMBOIDAL S.A.».
 *
 * 🔴 Sin red: la clave de Anthropic va en null y la cola se falsea donde se encola.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto (nada de lo propio de PHP 8).
 *
 * @group chat-ia
 */
class U226_Codigo_de_proveedor_en_la_masiva_Test extends EmpresaTestCase
{
    /** Nombre del proveedor del caso real. */
    const PROVEEDOR = 'ROMBOIDAL S.A.';

    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    /** @var User Otro negocio con un proveedor del mismo nombre. */
    protected $ajeno;

    /** @var Provider */
    protected $romboidal;

    /** @var Provider */
    protected $otro_proveedor;

    /** @var Article[] Los 20 artículos del caso real, en el orden de la conversación (por id). */
    protected $articulos = [];

    /** @var Article Artículo de «OTRO P226» con el mismo código que uno de ROMBOIDAL. */
    protected $articulo_de_otro_proveedor;

    /** @var Article Artículo del dueño ajeno con «040144». */
    protected $articulo_ajeno;

    /**
     * Nombre => código de proveedor de los 20 artículos del caso real (conversación 101, mensaje 919/920).
     *
     * @return array<string, string>
     */
    protected function articulos_del_caso_real()
    {
        return [
        'ESPÁRRAGO 250 MM GALVANIZADO' => '0130110',
        'ESPÁRRAGO 360 MM GALVANIZADO' => '0130111',
        'ALAMBRE NAVAJA ESPIRAL CONCERTINA 30 CMS X 8M' => '020721',
        'ALAMBRE NAVAJA ESPIRAL CONCERTINA 45CMSX10M' => '020722',
        'ALAMBRE DE PUA X 250 MTS' => '020727',
        'ALAMBRE DE PUA X 100 MTS' => '020728',
        'ALAMBRE DE PUA X 50 MTS' => '020729',
        'ALAMBRE DE PUA X 25 MTS' => '020730',
        'TEJIDO ROMBOIDAL 100X56X14X10MTS' => '020907',
        'TEJIDO ROMBOIDAL 100X68X14X10MTS' => '020914',
        'TEJIDO ROMBOIDAL 150X68X14X10MTS' => '020925',
        'TEJIDO ROMBOIDAL 180X68 X14X10MTS' => '020933',
        'TEJIDO ROMBOIDAL 200X68X14X10MTS' => '020934',
        'PALOMITA GALVANIZADA' => '040110',
        'TIRALAMBRE 5/16 X 9' => '040132',
        'TIRALAMBRE 5/16 X 10' => '040133',
        'TIRALAMBRE 3/8X 7' => '040141',
        'TIRALAMBRE 3/8X 8' => '040142',
        'TIRALAMBRE 3/8X 9' => '040143',
        'TIRALAMBRE 3/8X 10' => '040144',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null, 'broadcasting.default' => 'null']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $extencion = (ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']));
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');

        $this->ajeno = User::create([
            'name'     => 'Otro negocio P226',
            'email'    => 'p226-ajeno-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $this->romboidal = Provider::create(['name' => self::PROVEEDOR, 'user_id' => $this->dueno->id]);
        $this->otro_proveedor = Provider::create(['name' => 'OTRO P226', 'user_id' => $this->dueno->id]);

        foreach ($this->articulos_del_caso_real() as $nombre => $codigo) {
            $this->articulos[] = $this->articulo_con_codigo($nombre, $this->dueno, $this->romboidal, $codigo);
        }

        // El ESPÁRRAGO 250 también está vinculado a «OTRO P226» con el mismo código: esa fila no se toca nunca.
        $this->articulos[0]->providers()->attach($this->otro_proveedor->id, ['provider_code' => '0130110']);

        // Un artículo de «OTRO P226» con legado y pivote «040144» (el mismo código que el último de ROMBOIDAL).
        $this->articulo_de_otro_proveedor = $this->articulo_con_codigo('PALOMITA DE OTRO P226', $this->dueno, $this->otro_proveedor, '040144');

        // El dueño ajeno tiene su propio «ROMBOIDAL S.A.» y un artículo «040144».
        $romboidal_ajeno = Provider::create(['name' => self::PROVEEDOR, 'user_id' => $this->ajeno->id]);
        $this->articulo_ajeno = $this->articulo_con_codigo('TIRALAMBRE AJENO P226', $this->ajeno, $romboidal_ajeno, '040144');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Artículo activo con su código de proveedor en el artículo y en la fila de `article_provider`.
     *
     * @param  string  $nombre
     * @param  User  $dueno
     * @param  Provider  $proveedor
     * @param  string  $codigo
     * @return Article
     */
    protected function articulo_con_codigo($nombre, $dueno, $proveedor, $codigo)
    {
        $articulo = Article::create([
            'name'          => $nombre,
            'user_id'       => $dueno->id,
            'status'        => 'active',
            'cost'          => 100,
            'final_price'   => 200,
            'stock'         => 0,
            'iva_id'        => 2,
            'provider_id'   => $proveedor->id,
            'provider_code' => $codigo,
        ]);

        $articulo->providers()->attach($proveedor->id, ['provider_code' => $codigo]);

        return $articulo;
    }

    /**
     * Crea un proveedor del dueño con artículos de los códigos dados (nombre «<prefijo> <código>»).
     *
     * @param  string  $nombre_proveedor
     * @param  array<int, string>  $codigos
     * @return array{0: Provider, 1: Article[]}
     */
    protected function proveedor_con_codigos($nombre_proveedor, array $codigos)
    {
        $proveedor = Provider::create(['name' => $nombre_proveedor, 'user_id' => $this->dueno->id]);
        $articulos = [];

        foreach ($codigos as $codigo) {
            $articulos[$codigo] = $this->articulo_con_codigo('ART ' . $nombre_proveedor . ' ' . $codigo, $this->dueno, $proveedor, $codigo);
        }

        return [$proveedor, $articulos];
    }

    /**
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'a todos los códigos del proveedor ROMBOIDAL sacales el cero de adelante',
            'estado'             => 'listo',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'contenido'            => 'Te dejé la tarjeta.',
            'estado'               => 'listo',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * El input de «todos los artículos del proveedor» con un cambio de código de proveedor.
     *
     * @param  string  $proveedor
     * @param  string  $operacion
     * @param  string|null  $valor
     * @return array
     */
    protected function input($proveedor, $operacion = 'quitar_ceros_a_la_izquierda', $valor = null)
    {
        $cambio = ['campo' => 'codigo_de_proveedor', 'operacion' => $operacion];

        if (!is_null($valor)) {
            $cambio['valor'] = $valor;
        }

        return [
            'filtros' => [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => $proveedor]],
            'cambios' => [$cambio],
        ];
    }

    /**
     * Corre la herramienta por el despacho real y devuelve lo que ve el modelo (decodificado).
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  array  $input
     * @return array
     */
    protected function proponer(AiConversation $conversation, AiMessage $assistant, array $input)
    {
        $this->actingAs($this->dueno);

        $resultado = HerramientasDeCarga::ejecutar('proponer_actualizacion_masiva', $input, $conversation, $assistant);

        return json_decode($resultado['content'], true);
    }

    /**
     * Confirma la tarjeta como la persona y corre el job de la masiva a mano.
     *
     * @param  AiConversation  $conversation
     * @param  int  $tarjeta_id
     * @return MasiveUpdate
     */
    protected function confirmar_y_correr(AiConversation $conversation, $tarjeta_id)
    {
        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $this->actingAs($this->dueno);

        $resultado = EjecutorAccionesIaHelper::confirmar($conversation, (int) $tarjeta_id, $this->dueno, function () {
            return 1;
        });

        $this->assertSame(200, $resultado['status'], json_encode($resultado, JSON_UNESCAPED_UNICODE));

        $masiva = MasiveUpdate::where('user_id', $this->dueno->id)->orderBy('id', 'DESC')->first();
        $this->assertNotNull($masiva, 'La edición se encola como una actualización masiva.');

        Notification::fake();
        MasiveUpdateHelper::process_update($masiva->fresh());

        $this->assertSame('completed', $masiva->fresh()->status);

        return $masiva->fresh();
    }

    /**
     * El valor de un renglón de la tarjeta por su etiqueta (el primero).
     *
     * @param  AiMessageAction  $tarjeta
     * @param  string  $etiqueta
     * @return string|null
     */
    protected function renglon(AiMessageAction $tarjeta, $etiqueta)
    {
        foreach ($tarjeta->presentacion['renglones'] as $renglon) {
            if ($renglon['etiqueta'] === $etiqueta) {
                return $renglon['valor'];
            }
        }

        return null;
    }

    /**
     * Los valores de todos los renglones de una etiqueta.
     *
     * @param  AiMessageAction  $tarjeta
     * @param  string  $etiqueta
     * @return array<int, string>
     */
    protected function renglones(AiMessageAction $tarjeta, $etiqueta)
    {
        $valores = [];

        foreach ($tarjeta->presentacion['renglones'] as $renglon) {
            if ($renglon['etiqueta'] === $etiqueta) {
                $valores[] = $renglon['valor'];
            }
        }

        return $valores;
    }

    /**
     * El código del artículo y el de su fila de `article_provider` (del proveedor dado), leídos crudos.
     *
     * @param  Article  $articulo
     * @param  Provider  $proveedor
     * @return array{0: string|null, 1: string|null}
     */
    protected function codigos_de($articulo, $proveedor)
    {
        $legado = DB::table('articles')->where('id', $articulo->id)->value('provider_code');
        $pivote = DB::table('article_provider')->where('article_id', $articulo->id)->where('provider_id', $proveedor->id)->value('provider_code');

        return [$legado, $pivote];
    }

    // ---------------------------------------------------------------------
    // CA7 — la tarjeta
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA7: la tarjeta trae los 20 códigos calculados por el sistema y no toca nada al proponer.
     *
     * @test
     */
    public function la_tarjeta_trae_los_codigos_calculados_y_no_toca_nada()
    {
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer($conversation, $assistant, $this->input(self::PROVEEDOR));

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        $tarjetas = AiMessageAction::where('ai_conversation_id', $conversation->id)->get();
        $this->assertCount(1, $tarjetas);

        $tarjeta = $tarjetas[0];

        $this->assertSame(AiMessageAction::TIPO_ACTUALIZACION_MASIVA, $tarjeta->tipo);
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->estado);
        $this->assertSame('20', $this->renglon($tarjeta, 'Artículos alcanzados'));
        $this->assertSame('Código de proveedor: se sacan los ceros de adelante', $this->renglon($tarjeta, 'Cambio'));
        $this->assertSame('20', $this->renglon($tarjeta, 'Cambian'));

        $ejemplos = $this->renglones($tarjeta, 'Ejemplo');
        $this->assertCount(10, $ejemplos);
        $this->assertSame('ESPÁRRAGO 250 MM GALVANIZADO: 0130110 → 130110', $ejemplos[0], 'Orden por id.');

        // Lo que ve el modelo: la lista completa, calculada por el sistema.
        $this->assertCount(20, $r['codigos']);
        $this->assertContains('ALAMBRE NAVAJA ESPIRAL CONCERTINA 30 CMS X 8M: 020721 → 20721', $r['codigos']);
        $this->assertContains('PALOMITA GALVANIZADA: 040110 → 40110', $r['codigos']);

        // Nada cambió en la base al proponer.
        foreach ($this->articulos_del_caso_real() as $nombre => $codigo) {
            $this->assertSame(1, DB::table('articles')->where('user_id', $this->dueno->id)->where('name', $nombre)->where('provider_code', $codigo)->count(), $nombre);
        }
    }

    /**
     * CA7 (confianza «directo»): con el dueño en «directo» la tarjeta de la masiva también queda en propuesta.
     *
     * @test
     */
    public function con_la_confianza_directo_la_tarjeta_tambien_queda_en_propuesta()
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'directo']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer($conversation, $assistant, $this->input(self::PROVEEDOR));

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::findOrFail($r['tarjeta_id'])->estado);
        $this->assertSame(0, MasiveUpdate::where('user_id', $this->dueno->id)->count());
    }

    // ---------------------------------------------------------------------
    // CA8 y CA9 — aplicar y revertir
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA8: al confirmar cambian el código del artículo y el de su fila del proveedor pedido, sólo del dueño.
     *
     * @test
     */
    public function al_confirmar_cambian_legado_y_pivote_solo_del_proveedor_y_del_dueno()
    {
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer($conversation, $assistant, $this->input(self::PROVEEDOR));
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        $masiva = $this->confirmar_y_correr($conversation, $r['tarjeta_id']);

        $esperados = ['0130110' => '130110', '020721' => '20721', '040110' => '40110', '040144' => '40144'];

        foreach ($this->articulos_del_caso_real() as $nombre => $codigo) {
            $articulo = null;

            foreach ($this->articulos as $candidato) {
                if ($candidato->name === $nombre) {
                    $articulo = $candidato;
                }
            }

            $nuevo = ltrim($codigo, '0');
            $this->assertSame([$nuevo, $nuevo], $this->codigos_de($articulo, $this->romboidal), $nombre);

            if (isset($esperados[$codigo])) {
                $this->assertSame($esperados[$codigo], $nuevo);
            }
        }

        $this->assertSame('0130110', DB::table('article_provider')->where('article_id', $this->articulos[0]->id)->where('provider_id', $this->otro_proveedor->id)->value('provider_code'), 'La fila de otro proveedor no se toca.');
        $this->assertSame(['040144', '040144'], $this->codigos_de($this->articulo_de_otro_proveedor, $this->otro_proveedor), 'El artículo de otro proveedor no se toca.');
        $this->assertSame(['040144', '040144'], $this->codigos_de($this->articulo_ajeno, Provider::where('user_id', $this->ajeno->id)->first()), 'El artículo de otro dueño no se toca nunca.');

        $this->assertSame(20, (int) $masiva->affected_count);
        $this->assertSame(20, $masiva->articles()->count(), 'Los 20 quedan en el historial.');
    }

    /**
     * 🔴 CA9: revertir desde el historial devuelve el artículo y su fila del proveedor al código de antes, exactos.
     *
     * @test
     */
    public function se_revierte_desde_el_historial()
    {
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer($conversation, $assistant, $this->input(self::PROVEEDOR));
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        $masiva = $this->confirmar_y_correr($conversation, $r['tarjeta_id']);

        $this->assertTrue(MasiveUpdateHelper::can_revert($masiva));

        $reversion = MasiveUpdateHelper::create_pending_revert($masiva, $this->dueno->id);
        MasiveUpdateHelper::process_revert($reversion->fresh(), $masiva->fresh());

        $indice = 0;

        foreach ($this->articulos_del_caso_real() as $nombre => $codigo) {
            $this->assertSame([$codigo, $codigo], $this->codigos_de($this->articulos[$indice], $this->romboidal), $nombre);
            $indice++;
        }

        $this->assertSame('0130110', DB::table('article_provider')->where('article_id', $this->articulos[0]->id)->where('provider_id', $this->otro_proveedor->id)->value('provider_code'));
    }

    // ---------------------------------------------------------------------
    // CA10 — repetidos y vacíos
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA10: lo que quedaría repetido o vacío se avisa en la tarjeta y no se aplica; si ninguno cambia no hay tarjeta.
     *
     * @test
     */
    public function repetidos_y_vacios_se_avisan_y_no_se_aplican()
    {
        list($proveedor, $articulos) = $this->proveedor_con_codigos('ALAMBRES P226', ['0123', '0777', '777', '000', 'R100', '0456', '00456']);

        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer($conversation, $assistant, $this->input('ALAMBRES P226'));
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        $tarjeta = AiMessageAction::findOrFail($r['tarjeta_id']);

        $this->assertSame('1', $this->renglon($tarjeta, 'Cambian'));
        $this->assertSame('2', $this->renglon($tarjeta, 'Quedan igual'));

        $atencion = $this->renglon($tarjeta, 'Atención');
        $this->assertNotNull($atencion, 'Tiene que avisar lo que no se cambia.');

        foreach (['0777', '000', '0456', '00456'] as $codigo) {
            $this->assertStringContainsString('ART ALAMBRES P226 ' . $codigo, $atencion, 'El aviso nombra a ' . $codigo);
        }

        $this->confirmar_y_correr($conversation, $r['tarjeta_id']);

        $this->assertSame(['123', '123'], $this->codigos_de($articulos['0123'], $proveedor));

        foreach (['0777', '777', '000', 'R100', '0456', '00456'] as $codigo) {
            $this->assertSame([$codigo, $codigo], $this->codigos_de($articulos[$codigo], $proveedor), 'Queda exacto: ' . $codigo);
        }
    }

    /**
     * CA10: si NINGÚN artículo cambia no hay tarjeta y la respuesta es un error que lo dice.
     *
     * @test
     */
    public function si_ninguno_cambia_no_hay_tarjeta()
    {
        $this->proveedor_con_codigos('SIN CAMBIOS P226', ['777', 'R100']);

        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer($conversation, $assistant, $this->input('SIN CAMBIOS P226'));

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Ninguno', $r['error']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    // ---------------------------------------------------------------------
    // CA11 — validaciones y prefijos
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA11: sin filtro por proveedor → faltan; con otro cambio en la misma llamada → error de tarjeta aparte;
     * quitar/agregar prefijo sin valor → faltan; agregar «R-» propone «123 → R-123» y deja «R-5» como está.
     *
     * @test
     */
    public function validaciones_del_campo()
    {
        list($conversation, $assistant) = $this->conversacion();

        // Sin filtro por proveedor (sólo por nombre): faltan, sin tarjeta.
        $sin_proveedor = $this->proponer($conversation, $assistant, [
            'filtros' => [['campo' => 'nombre', 'operador' => 'contiene', 'valor' => 'TIRALAMBRE']],
            'cambios' => [['campo' => 'codigo_de_proveedor', 'operacion' => 'quitar_ceros_a_la_izquierda']],
        ]);
        $this->assertFalse($sin_proveedor['ok']);
        $this->assertNotEmpty($sin_proveedor['faltan'], 'Pide de qué proveedor son los códigos.');

        // Con otro cambio en la misma llamada: error, va en una tarjeta aparte.
        $con_otro_cambio = $this->proponer($conversation, $assistant, [
            'filtros' => [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => self::PROVEEDOR]],
            'cambios' => [
                ['campo' => 'codigo_de_proveedor', 'operacion' => 'quitar_ceros_a_la_izquierda'],
                ['campo' => 'costo', 'operacion' => 'subir_porcentaje', 'valor' => 10],
            ],
        ]);
        $this->assertFalse($con_otro_cambio['ok']);
        $this->assertStringContainsString('aparte', $con_otro_cambio['error']);

        // Prefijo sin valor: faltan.
        foreach (['quitar_prefijo', 'agregar_prefijo'] as $operacion) {
            $sin_valor = $this->proponer($conversation, $assistant, $this->input(self::PROVEEDOR, $operacion));
            $this->assertFalse($sin_valor['ok'], $operacion);
            $this->assertNotEmpty($sin_valor['faltan'], $operacion);
        }

        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Ninguna validación deja tarjeta.');

        // Agregar un prefijo: «123» pasa a «R-123» y «R-5» queda como está.
        $this->proveedor_con_codigos('PREFIJO P226', ['123', 'R-5']);

        $r = $this->proponer($conversation, $assistant, $this->input('PREFIJO P226', 'agregar_prefijo', 'R-'));
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        $tarjeta = AiMessageAction::findOrFail($r['tarjeta_id']);

        $this->assertSame('1', $this->renglon($tarjeta, 'Cambian'));
        $this->assertSame('1', $this->renglon($tarjeta, 'Quedan igual'));
        $this->assertSame('ART PREFIJO P226 123: 123 → R-123', $this->renglon($tarjeta, 'Ejemplo'));
        $this->assertStringContainsString('prefijo', $this->renglon($tarjeta, 'Cambio'));
    }

    /**
     * Ronda 2 (revisión 1, menor b): si el código del artículo y el de su fila de `article_provider` difieren, la
     * tarjeta muestra el del ARTÍCULO (el que la persona ve en la ficha).
     *
     * @test
     */
    public function la_tarjeta_muestra_el_codigo_del_articulo_si_difiere_del_de_la_tabla()
    {
        list($proveedor, $articulos) = $this->proveedor_con_codigos('DIFIEREN P226', ['0123']);

        DB::table('article_provider')->where('article_id', $articulos['0123']->id)->where('provider_id', $proveedor->id)->update(['provider_code' => '0999']);

        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer($conversation, $assistant, $this->input('DIFIEREN P226'));
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        $tarjeta = AiMessageAction::findOrFail($r['tarjeta_id']);

        $this->assertSame('ART DIFIEREN P226 0123: 0123 → 123', $this->renglon($tarjeta, 'Ejemplo'));
    }

    // ---------------------------------------------------------------------
    // CA12 — la cola es determinista
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA12: la cola sólo toca lo que vio la persona y vuelve a chequear repetidos. Un artículo que no estaba en la
     * tarjeta no se toca aunque cumpla el filtro; y si entre la tarjeta y la cola otro artículo del mismo proveedor
     * tomó el código nuevo, ese artículo no se cambia (ni el código del artículo ni el de su fila).
     *
     * @test
     */
    public function la_cola_solo_toca_lo_que_vio_la_persona_y_rechequea_repetidos()
    {
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer($conversation, $assistant, $this->input(self::PROVEEDOR));
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        // Entran DESPUÉS de la tarjeta: uno que nadie vio y otro que ya tiene el código nuevo del ESPÁRRAGO 250.
        $nuevo = $this->articulo_con_codigo('ARTICULO NUEVO P226', $this->dueno, $this->romboidal, '0999');
        $tomado = $this->articulo_con_codigo('ARTICULO CON EL CODIGO NUEVO P226', $this->dueno, $this->romboidal, '130110');

        $this->confirmar_y_correr($conversation, $r['tarjeta_id']);

        $this->assertSame(['0999', '0999'], $this->codigos_de($nuevo, $this->romboidal), 'No estaba en la tarjeta: no se toca.');
        $this->assertSame(['130110', '130110'], $this->codigos_de($tomado, $this->romboidal));

        $this->assertSame(['0130110', '0130110'], $this->codigos_de($this->articulos[0], $this->romboidal), 'Otro artículo tomó su código nuevo: no se cambia.');
        $this->assertSame(['20721', '20721'], $this->codigos_de($this->articulos[2], $this->romboidal), 'El resto sí cambia.');
    }

    // ---------------------------------------------------------------------
    // CA13 — la definición de la herramienta
    // ---------------------------------------------------------------------

    /**
     * CA13: `proponer_actualizacion_masiva` admite el campo y las tres operaciones nuevas, al final de cada enum, y
     * sigue admitiendo `stock_minimo` y `bodega`.
     *
     * @test
     */
    public function la_herramienta_admite_el_campo_y_sus_operaciones()
    {
        $definicion = null;

        foreach (HerramientasDeCarga::definiciones() as $candidata) {
            if ($candidata['name'] === 'proponer_actualizacion_masiva') {
                $definicion = $candidata;
            }
        }

        $this->assertNotNull($definicion);

        $propiedades = $definicion['input_schema']['properties']['cambios']['items']['properties'];

        $campos = $propiedades['campo']['enum'];
        $this->assertContains('codigo_de_proveedor', $campos);
        $this->assertSame('margen_en_lista', $campos[count($campos) - 1], 'Al final del enum, por el prefijo del caché (N1 de asistente-diario-20261213-b agregó margen_en_lista después).');
        $this->assertContains('stock_minimo', $campos);
        $this->assertContains('bodega', $campos);

        $operaciones = $propiedades['operacion']['enum'];
        $this->assertSame(['quitar_ceros_a_la_izquierda', 'quitar_prefijo', 'agregar_prefijo'], array_slice($operaciones, -3));
        $this->assertContains('setear', $operaciones);
    }
}
