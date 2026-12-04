<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\Client;
use App\Models\IvaCondition;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261204, unidad U7 (problema D4, media) — CUIT, razón social y condición de IVA en
 * `consultar_clientes`.
 *
 * 🔴 EL CASO REAL (Truvari, conversación 93, mensajes 1057-1063): la dueña pidió «el CUIT y la condición de IVA de
 * Gabriela Gamon» y `consultar_clientes` devolvió sólo id, nombre, teléfono, mail y saldo; el asistente contestó que no
 * tenía ese dato aunque está en la ficha del cliente (`consultar_datos` sí lo trae, pero el modelo eligió la herramienta
 * de clientes, que es la que describe «busca clientes»). Las claves de siempre no cambian.
 *
 * Fixture (PLAN §6): «GABRIELA GAMON» con CUIT, razón social y condición «Responsable Inscripto», y «GAMON SIN DATOS»
 * sin CUIT. Se llama por el despacho real del bucle. Ningún test sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U236_Cuit_en_consulta_de_clientes_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    /** @var AiConversation */
    protected $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba-u236']);

        $this->comercio = User::create([
            'name'         => 'Comercio clientes U236',
            'company_name' => 'Vinoteca U236',
            'email'        => 'clientes-u236-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);
    }

    /**
     * CA26: cada fila trae `cuit` ('' si no tiene), `razon_social` y `condicion_iva` (el nombre); las claves viejas
     * (`id`, `cliente`, `telefono`, `email`, `saldo`) siguen iguales.
     *
     * @test
     */
    public function consultar_clientes_trae_cuit_y_condicion_de_iva()
    {
        $condicion = IvaCondition::where('name', 'Responsable Inscripto')->first();

        $this->assertNotNull($condicion, 'La base de testing trae la condición «Responsable Inscripto».');

        $gabriela = Client::create([
            'name'              => 'GABRIELA GAMON U236',
            'user_id'           => $this->comercio->id,
            'phone'             => '2615550001',
            'email'             => 'gabriela-u236@test.local',
            'cuit'              => '27123456789',
            'razon_social'      => 'GAMON GABRIELA SRL',
            'iva_condition_id'  => $condicion->id,
        ]);

        $sin_datos = Client::create([
            'name'    => 'GAMON SIN DATOS U236',
            'user_id' => $this->comercio->id,
        ]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u236_' . uniqid(),
            'name'  => 'consultar_clientes',
            'input' => ['busqueda' => 'gamon'],
        ]], $this->conversation);

        $this->assertCount(1, $resultados);
        $this->assertArrayNotHasKey('is_error', $resultados[0], (string) $resultados[0]['content']);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        // Las filas pueden venir sueltas o bajo una clave (`clientes`): se buscan las que tienen `cliente`.
        $filas = [];

        $recolectar = function ($valor) use (&$recolectar, &$filas) {
            if (is_array($valor) && isset($valor['cliente'])) {
                $filas[$valor['cliente']] = $valor;
            } elseif (is_array($valor)) {
                foreach ($valor as $hijo) {
                    $recolectar($hijo);
                }
            }
        };
        $recolectar($cuerpo);

        $this->assertArrayHasKey('GABRIELA GAMON U236', $filas, 'La búsqueda encuentra a la clienta: ' . json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
        $this->assertArrayHasKey('GAMON SIN DATOS U236', $filas);

        $fila = $filas['GABRIELA GAMON U236'];

        // Las claves de siempre.
        $this->assertSame((int) $gabriela->id, $fila['id']);
        $this->assertSame('2615550001', $fila['telefono']);
        $this->assertSame('gabriela-u236@test.local', $fila['email']);
        $this->assertArrayHasKey('saldo', $fila);

        // Lo nuevo.
        $this->assertArrayHasKey('cuit', $fila, 'La fila trae el CUIT: ' . json_encode($fila, JSON_UNESCAPED_UNICODE));
        $this->assertSame('27123456789', $fila['cuit']);
        $this->assertSame('GAMON GABRIELA SRL', $fila['razon_social']);
        $this->assertSame('Responsable Inscripto', $fila['condicion_iva']);

        // Sin datos: CUIT vacío, no ausente.
        $this->assertSame('', $filas['GAMON SIN DATOS U236']['cuit']);
        $this->assertArrayHasKey('condicion_iva', $filas['GAMON SIN DATOS U236']);
    }
}
