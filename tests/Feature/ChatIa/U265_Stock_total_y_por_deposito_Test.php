<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261208, unidad U265 (I1, media) — `consultar_stock_de_articulos` dice el TOTAL y el reparto por depósito.
 *
 * 🔴 EL CASO REAL (San Blas, cemento Portland): la herramienta devolvía `stock` (el total de la ficha) y `stock_en_depositos` (la SUMA
 * del reparto), nunca el reparto por depósito: ese sólo lo daba `consultar_stock_por_deposito`. El asistente contestaba un número
 * sin decir en qué depósito estaba, y la persona veía «126», «103» y «241» sin poder reconciliarlos.
 *
 * Contrato (CA4 del PLAN): si el dueño tiene DOS o más depósitos, cada fila suma AL FINAL (después de todas las claves de hoy)
 * `stock_por_deposito: [{deposito, stock}]`. Con UN solo depósito la fila queda idéntica a la de hoy (sin la clave nueva).
 *
 * El stock se arma con el motor real (`StockMovementController::crear`). Nada sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U265_Stock_total_y_por_deposito_Test extends EmpresaTestCase
{
    /** El nombre del artículo del caso. */
    const NOMBRE_DEL_ARTICULO = 'CEMENTO PORTLAND LOMA NEGRA X 25 KG U265';

    /** @var User El dueño autenticado del fixture. */
    protected $dueno;

    /** @var Address Depósito «Ferretería». */
    protected $ferreteria;

    /** @var Address Depósito «Corralón». */
    protected $corralon;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.deepseek.api_key'  => 'clave-deepseek-de-prueba-u265',
            'broadcasting.default'       => 'null',
        ]);

        $this->dueno = auth()->user();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        // Se borra el depósito «Principal» sembrado (adentro de la transacción del test) y se arman los del caso real.
        Address::where('user_id', $this->dueno->id)->whereNull('buyer_id')->delete();

        $this->ferreteria = Address::create(['street' => 'Ferretería', 'user_id' => $this->dueno->id]);
        $this->corralon   = Address::create(['street' => 'Corralón', 'user_id' => $this->dueno->id]);
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Un artículo con el stock pedido en cada depósito, cargado por el motor real (ingresos manuales).
     *
     * @param  array<int, array{0: Address, 1: float}>  $reparto  Pares [depósito, cantidad].
     * @return Article
     */
    protected function articulo_con_stock(array $reparto)
    {
        $articulo = Article::create([
            'name'        => self::NOMBRE_DEL_ARTICULO,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'iva_id'      => 2,
        ])->fresh();

        foreach ($reparto as $par) {
            (new StockMovementController(false))->crear([
                'model_id'                     => $articulo->id,
                'amount'                       => $par[1],
                'to_address_id'                => $par[0]->id,
                'concepto_stock_movement_name' => 'Ingreso manual',
            ], false, $this->dueno, $this->dueno->id);
        }

        return $articulo->fresh();
    }

    /**
     * Corre `consultar_stock_de_articulos` por el despacho real del bucle y devuelve las filas de artículos (con o sin el sobre de
     * paginación que la herramienta usa cuando no entra todo).
     *
     * @param  string  $busqueda
     * @return array<int, array<string, mixed>>
     */
    protected function filas_de_stock($busqueda)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => '¿Cuánto cemento hay?', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u265_' . uniqid(),
            'name'  => 'consultar_stock_de_articulos',
            'input' => ['busqueda' => $busqueda],
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return isset($cuerpo['articulos']) ? $cuerpo['articulos'] : $cuerpo;
    }

    // ---------------------------------------------------------------------
    // CA4
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA4: con dos depósitos, «loma negra» devuelve el artículo con `stock` 241 y, COMO ÚLTIMA CLAVE de la fila,
     * `stock_por_deposito` con Ferretería 25 y Corralón 216. Las claves de siempre (`stock`, `stock_en_depositos`) no se tocan.
     *
     * @test
     */
    public function test_reparto_por_deposito_al_final()
    {
        $articulo = $this->articulo_con_stock([[$this->ferreteria, 25], [$this->corralon, 216]]);

        // Precondición del fixture: el motor real dejó el stock del caso.
        $this->assertEqualsWithDelta(241, (float) $articulo->stock, 0.005, 'Precondición: stock total 241.');

        $filas = $this->filas_de_stock('loma negra');

        $this->assertCount(1, $filas, json_encode($filas));

        $fila = $filas[0];

        $this->assertSame(self::NOMBRE_DEL_ARTICULO, $fila['nombre']);
        $this->assertEqualsWithDelta(241, (float) $fila['stock'], 0.005, 'El total de la ficha sigue.');
        $this->assertEqualsWithDelta(241, (float) $fila['stock_en_depositos'], 0.005, 'La suma del reparto sigue.');

        $this->assertArrayHasKey('stock_por_deposito', $fila, 'Con dos depósitos la fila trae el reparto: ' . json_encode(array_keys($fila)));

        $claves = array_keys($fila);

        $this->assertSame('stock_por_deposito', end($claves), 'La clave nueva va AL FINAL de la fila (después de todas las de hoy).');

        $reparto = [];

        foreach ($fila['stock_por_deposito'] as $deposito) {
            $reparto[$deposito['deposito']] = (float) $deposito['stock'];
        }

        $this->assertCount(2, $reparto, json_encode($fila['stock_por_deposito']));
        $this->assertEqualsWithDelta(25, $reparto['Ferretería'], 0.005);
        $this->assertEqualsWithDelta(216, $reparto['Corralón'], 0.005);
    }

    /**
     * CA4 (guarda, pasa hoy y tiene que seguir pasando): un dueño con UN solo depósito recibe la fila con las mismas claves de hoy,
     * sin `stock_por_deposito`.
     *
     * @test
     */
    public function test_un_solo_deposito_fila_igual()
    {
        // El dueño se queda con un solo depósito.
        Address::where('id', $this->corralon->id)->delete();

        $articulo = $this->articulo_con_stock([[$this->ferreteria, 241]]);

        $this->assertEqualsWithDelta(241, (float) $articulo->stock, 0.005, 'Precondición: stock total 241.');

        $filas = $this->filas_de_stock('loma negra');

        $this->assertCount(1, $filas, json_encode($filas));

        $fila = $filas[0];

        $this->assertEqualsWithDelta(241, (float) $fila['stock'], 0.005);
        $this->assertArrayHasKey('stock_en_depositos', $fila);
        $this->assertArrayNotHasKey('stock_por_deposito', $fila, 'Con un solo depósito no hay reparto que contar: la fila queda idéntica.');
    }
}
