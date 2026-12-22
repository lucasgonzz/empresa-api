<?php

namespace Tests\Feature\UnidadesDeMedida;

use App\Http\Controllers\Helpers\asistente_ia\AccionIaException;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionDePantallaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RespuestaDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\UnidadDeMedidaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión unidades-medida-familias, hallazgos de la revisión:
 *  - el punto o la coma decimal distinguen nombres ("Bolsa 2.5 kg" no es "Bolsa 25 kg");
 *  - el asistente resuelve por id las unidades del sistema (user_id NULL) y las propias, no las ajenas.
 */
class Decimales_e_ids_del_sistema_Test extends EmpresaTestCase
{
    /** @var User */
    protected $owner;

    /** @var User */
    protected $otro;

    /** @var int */
    protected $kilo;

    /** @var int */
    protected $propia;

    /** @var int */
    protected $ajena;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);

        $this->owner = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->otro = User::create([
            'name'     => 'Otro comercio decimales',
            'email'    => 'unidades-dec-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        DB::table('unidad_medidas')->delete();

        $this->kilo = $this->unidad('Kilo', null);
        $this->propia = $this->unidad('Bolsa 25 kg', $this->owner->id);
        $this->ajena = $this->unidad('Cajon ajeno', $this->otro->id);
    }

    /** @return int */
    protected function unidad($nombre, $user_id)
    {
        return (int) DB::table('unidad_medidas')->insertGetId([
            'name'        => $nombre,
            'magnitude'   => 'mass',
            'base_factor' => 1000,
            'user_id'     => $user_id,
        ]);
    }

    /** Alta por el endpoint. */
    protected function alta($nombre)
    {
        return $this->postJson('api/unidad-medida', ['name' => $nombre, 'family' => 'mass', 'equivalence' => 1]);
    }

    /** @test */
    public function el_punto_y_la_coma_decimal_distinguen_nombres()
    {
        $this->alta('Bolsa 2.5 kg')->assertStatus(201);
        $this->alta('Caja 15')->assertStatus(201);
        $this->alta('Caja 1.5')->assertStatus(201);

        foreach (['Bolsa 2,5 kg' => 'Bolsa 2.5 kg', 'bolsa 2.5KG.' => 'Bolsa 2.5 kg', 'Caja 1,5' => 'Caja 1.5', 'KG.' => 'Kilo', 'Kg' => 'Kilo'] as $nombre => $existente) {
            $respuesta = $this->alta($nombre);

            $respuesta->assertStatus(422);
            $this->assertSame('Ya existe la unidad ' . $existente . '.', $respuesta->json('message'), $nombre);
        }
    }

    /** @test */
    public function el_resolvedor_del_asistente_no_confunde_decimales()
    {
        $respuesta = UnidadDeMedidaIaHelper::resolver('bolsa 2.5 kg', $this->owner->id);

        $this->assertTrue(is_array($respuesta) && RespuestaDeCargaIa::es_negativa($respuesta), 'No es la de 25 kg.');

        $chica = $this->unidad('Bolsa 2.5 kg', $this->owner->id);

        $this->assertSame($chica, (int) UnidadDeMedidaIaHelper::resolver('bolsa 2,5 kg', $this->owner->id)->id);
        $this->assertSame($this->propia, (int) UnidadDeMedidaIaHelper::resolver('bolsa 25 kg', $this->owner->id)->id);
        $this->assertSame($this->kilo, (int) UnidadDeMedidaIaHelper::resolver('KG.', $this->owner->id)->id);
    }

    /** @test */
    public function la_edicion_generica_resuelve_por_id_las_del_sistema_y_las_propias_y_no_las_ajenas()
    {
        $comercio = $this->owner;

        $confianza = $comercio->agente_confianza;
        $comercio->agente_confianza = 'cauteloso';
        $comercio->save();

        $articulo = Article::create(['name' => 'zz por id ' . uniqid(), 'user_id' => $comercio->id, 'status' => 'active']);

        $conversation = AiConversation::create(['user_id' => $comercio->id, 'auth_user_id' => $comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'cambiá la unidad', 'estado' => 'listo']);

        $editar = function ($unidad_id) use ($conversation, $articulo) {
            $assistant = AiMessage::create([
                'ai_conversation_id'   => $conversation->id,
                'rol'                  => 'assistant',
                'estado'               => 'pendiente',
                'acciones_habilitadas' => true,
            ]);

            $resultado = HerramientasDeCarga::ejecutar('proponer_edicion', [
                'entidad'  => 'article',
                'registro' => (int) $articulo->id,
                'cambios'  => ['unidad_medida_id' => $unidad_id],
            ], $conversation, $assistant);

            return json_decode($resultado['content'], true);
        };

        foreach ([$this->kilo, $this->propia] as $id) {
            $contenido = $editar($id);

            $this->assertTrue($contenido['ok'], json_encode($contenido));
            $this->assertSame($id, (int) AiMessageAction::find($contenido['tarjeta_id'])->datos['cambios']['unidad_medida_id']);
        }

        $this->assertFalse($editar($this->ajena)['ok']);

        $comercio->agente_confianza = $confianza;
        $comercio->save();
    }

    /**
     * El chequeo de tenencia de las acciones de pantalla sobre una unidad.
     *
     * @return string|null Mensaje del rechazo, o null si pasa.
     */
    protected function verificar($metodo, array $argumentos)
    {
        $conversation = AiConversation::create(['user_id' => $this->owner->id, 'auth_user_id' => $this->owner->id]);

        $reflexion = new \ReflectionMethod(EjecutorAccionDePantallaIaHelper::class, $metodo);
        $reflexion->setAccessible(true);

        try {
            $reflexion->invoke(null, ContextoDeCargaIa::de_la_conversacion($conversation), ...$argumentos);
        } catch (AccionIaException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** @test */
    public function las_acciones_de_pantalla_leen_las_del_sistema_y_no_las_escriben()
    {
        $ajeno = EjecutorAccionDePantallaIaHelper::MENSAJE_AJENO;

        // Como referencia: sistema y propia pasan.
        $this->assertNull($this->verificar('verificar_fila', ['unidad_medidas', $this->kilo, false]));
        $this->assertNull($this->verificar('verificar_fila', ['unidad_medidas', $this->propia, false]));

        // Como destino de una escritura: la propia pasa, la del sistema no.
        $this->assertNull($this->verificar('verificar_fila', ['unidad_medidas', $this->propia, true]));
        $this->assertSame(EjecutorAccionDePantallaIaHelper::MENSAJE_NO_VERIFICABLE, $this->verificar('verificar_fila', ['unidad_medidas', $this->kilo, true]));

        $this->assertSame($ajeno, $this->verificar('verificar_fila', ['unidad_medidas', $this->ajena, false]));
        $this->assertSame($ajeno, $this->verificar('verificar_fila', ['unidad_medidas', 999999, false]));

        // Subiendo por los padres de una fila: la del sistema no es de otro dueño.
        $this->assertNull($this->verificar('tenencia_por_padres', [['unidad_medida_id' => $this->kilo], 2]));
        $this->assertSame($ajeno, $this->verificar('tenencia_por_padres', [['unidad_medida_id' => $this->ajena], 2]));
    }
}
