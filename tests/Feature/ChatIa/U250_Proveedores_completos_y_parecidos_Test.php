<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\BusquedaPorPalabrasIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261206, unidad U2 (G2, alta) — `consultar_proveedores` dice cuándo la lista NO es completa y, si
 * la búsqueda no encaja, ofrece parecidos.
 *
 * 🔴 EL CASO REAL (Pesca Mayorista, conv. 62): el asistente enumeró 17 proveedores «como si fueran todos» y dijo «Surfish no
 * figura», pero Surfish existía (412 artículos). `consultar_proveedores` corta en 20 por nombre SIN avisar que hay más, y con una
 * búsqueda que no encaja devuelve `[]` sin parecidos ni nota: el modelo concluyó que no existía.
 *
 * Contrato (compatible hacia atrás):
 *  - búsqueda vacía y más de 20 proveedores: `{proveedores: [...20...], total: N, hay_mas: true, nota}`;
 *  - búsqueda sin resultados: `{proveedores: [], parecidos: [{id, nombre}], total: N, nota}`;
 *  - cualquier otro caso: la lista plana de siempre (la consumen 12_Acciones_gasto, 51_…, 49_… y el MCP).
 *
 * El modelo no interviene: se llama a la herramienta por la puerta de las de carga. Nada sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U250_Proveedores_completos_y_parecidos_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User El dueño del negocio. */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => null, 'services.deepseek.api_key' => 'clave-deepseek-de-prueba-u250', 'broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio proveedores U250',
            'company_name' => 'Pesquera U250',
            'email'        => 'proveedores-u250-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
    }

    /**
     * Crea N proveedores «Alfa U250 NN» (ordenan antes que «Surfish») y, si se pide, «Surfish».
     *
     * @param  int  $cantidad  Cuántos «Alfa» crear.
     * @param  bool  $con_surfish  Si se suma «Surfish» (queda último por nombre).
     * @return Provider|null  Surfish, si se creó.
     */
    protected function proveedores($cantidad, $con_surfish)
    {
        for ($i = 1; $i <= $cantidad; $i++) {
            Provider::create(['name' => 'Alfa U250 ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'user_id' => $this->comercio->id]);
        }

        return $con_surfish ? Provider::create(['name' => 'Surfish', 'user_id' => $this->comercio->id]) : null;
    }

    /**
     * Corre `consultar_proveedores` por la puerta de las herramientas de carga y devuelve el cuerpo decodificado.
     *
     * @param  string  $busqueda
     * @return array
     */
    protected function consultar($busqueda)
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'qué proveedores tengo', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('consultar_proveedores', ['busqueda' => $busqueda], $conversation, $assistant);

        $this->assertFalse(!empty($resultado['is_error']), json_encode($resultado));

        $cuerpo = json_decode($resultado['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultado['content']);

        return $cuerpo;
    }

    /**
     * 🔴 CA6: con 25 proveedores (uno es «Surfish», el último por nombre) y búsqueda vacía, la respuesta dice `total: 25`,
     * `hay_mas: true`, trae las 20 filas de siempre y la nota; con 3 proveedores es la lista plana de hoy (3 filas, sin envoltorio).
     *
     * @test
     */
    public function test_busqueda_vacia_con_mas_del_tope_dice_el_total()
    {
        $this->proveedores(24, true);

        $cuerpo = $this->consultar('');

        $this->assertArrayHasKey('proveedores', $cuerpo, 'Con más del tope la lista viene envuelta: ' . json_encode(array_keys($cuerpo)));
        $this->assertCount(20, $cuerpo['proveedores'], 'Las 20 filas de siempre.');
        $this->assertSame(25, $cuerpo['total']);
        $this->assertTrue($cuerpo['hay_mas']);
        $this->assertStringContainsString('Son 25 proveedores', $cuerpo['nota']);
        $this->assertStringContainsString('no es la lista completa', $cuerpo['nota']);
        $this->assertStringContainsString('buscalo por su nombre', $cuerpo['nota']);

        // Cada fila conserva la forma de siempre.
        $this->assertSame(['id', 'proveedor', 'telefono', 'cuentas'], array_keys($cuerpo['proveedores'][0]));

        // Con pocos proveedores (otro dueño con 3): la misma lista plana de hoy.
        $this->comercio = User::create([
            'name'         => 'Comercio chico U250',
            'company_name' => 'Chico U250',
            'email'        => 'proveedores-u250-chico-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->proveedores(2, true);

        $plana = $this->consultar('');

        $this->assertCount(3, $plana, 'Con 3 proveedores devuelve la lista plana: ' . json_encode($plana));
        $this->assertArrayNotHasKey('proveedores', $plana);
        $this->assertArrayNotHasKey('total', $plana);
        $this->assertSame(['id', 'proveedor', 'telefono', 'cuentas'], array_keys($plana[0]));
    }

    /**
     * 🔴 CA7: la búsqueda «Surfich» (mal escrita) no encaja por palabras: `proveedores: []`, pero `parecidos` trae a Surfish y la nota
     * dice «Antes de decir que no existe…». «Surfish» bien escrito sigue siendo la lista plana con Surfish (como hoy).
     *
     * Si la similitud medida de «Surfich» no alcanzara, se usa otro error de tipeo de una letra (no se baja el umbral).
     *
     * @test
     */
    public function test_sin_coincidencia_trae_parecidos_y_nota()
    {
        $surfish = $this->proveedores(24, true);

        // Precondición (código que ya existe): el buscador de parecidos SÍ encuentra a Surfish con «Surfich».
        $parecidos_del_buscador = array_column(BusquedaPorPalabrasIaHelper::parecidos(Provider::where('user_id', $this->comercio->id), 'Surfich', 'name'), 'id');

        $this->assertContains((int) $surfish->id, array_map('intval', $parecidos_del_buscador), 'Precondición: «Surfich» se parece a Surfish.');

        $cuerpo = $this->consultar('Surfich');

        $this->assertArrayHasKey('parecidos', $cuerpo, 'Sin coincidencia hoy devuelve [] sin parecidos ni nota: ' . json_encode($cuerpo));
        $this->assertSame([], $cuerpo['proveedores'], 'Sin coincidencia por palabras: proveedores vacío.');

        $ids = [];

        foreach ($cuerpo['parecidos'] as $parecido) {
            $this->assertArrayHasKey('id', $parecido);
            $this->assertArrayHasKey('nombre', $parecido);

            $ids[] = (int) $parecido['id'];
        }

        $this->assertContains((int) $surfish->id, $ids, 'Surfish figura entre los parecidos de «Surfich»: ' . json_encode($cuerpo['parecidos']));
        $this->assertSame(25, $cuerpo['total']);
        $this->assertStringContainsString('Antes de decir que no existe', $cuerpo['nota']);
        $this->assertStringContainsString('Surfich', $cuerpo['nota']);

        // Bien escrito: la lista plana de hoy, con Surfish.
        $exacta = $this->consultar('Surfish');

        $this->assertArrayNotHasKey('proveedores', $exacta, 'Con resultados, la lista plana de siempre.');
        $this->assertCount(1, $exacta);
        $this->assertSame('Surfish', $exacta[0]['proveedor']);
        $this->assertSame((int) $surfish->id, $exacta[0]['id']);
    }

    /**
     * CA8: el system prompt (bloque de carga) trae la regla de no negar la existencia de algo sin haberlo buscado por su nombre.
     *
     * @test
     */
    public function test_regla_de_no_negar_existencia_en_el_prompt()
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        $system = implode("\n", array_column((new AsistenteIaService())->build_system_payload($conversation, $this->comercio, true, true), 'text'));

        $this->assertEnElTexto('Nunca digas que un proveedor, cliente, marca o categoría no existe', $system);
        $this->assertEnElTexto('sin haberlo buscado por su nombre', $system);
    }

    /**
     * Afirma que el texto grande (el system del turno) contiene lo buscado, sin volcar el texto entero si falla.
     *
     * @param  string  $buscado
     * @param  string  $texto
     * @param  string  $mensaje
     * @return void
     */
    protected function assertEnElTexto($buscado, $texto, $mensaje = '')
    {
        $this->assertTrue(strpos($texto, $buscado) !== false, ($mensaje !== '' ? $mensaje . ' — ' : '') . 'No figura en el system: «' . $buscado . '»');
    }

    /**
     * Afirma que el texto grande (el system del turno) NO contiene lo buscado, sin volcar el texto entero si falla.
     *
     * @param  string  $buscado
     * @param  string  $texto
     * @param  string  $mensaje
     * @return void
     */
    protected function assertNoEnElTexto($buscado, $texto, $mensaje = '')
    {
        $this->assertTrue(strpos($texto, $buscado) === false, ($mensaje !== '' ? $mensaje . ' — ' : '') . 'No tendría que figurar en el system: «' . $buscado . '»');
    }
}
