<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaPresupuestoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Budget;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261211, revisión 1 (K8) — el aviso de artículos que no se copiaron se arma contra los renglones del pivote: un artículo borrado
 * del todo (la fila ya no está en `articles`) desaparece de la relación y antes no se avisaba.
 *
 * @group chat-ia
 */
class R1_Presupuesto_origen_con_articulos_borrados_Test extends EmpresaTestCase
{
    /**
     * 🔴 Presupuesto de dos renglones donde uno de los artículos ya no existe: se copia el que queda y la tarjeta avisa que no se copió 1.
     *
     * @test
     */
    public function el_articulo_borrado_del_viejo_se_avisa()
    {
        config(['services.deepseek.api_key' => 'clave-de-prueba-r1']);

        $dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        foreach (['agentes_ia', PropuestaPresupuestoIaHelper::EXTENSION] as $slug) {
            $extencion = ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
            $dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        }

        User::where('id', $dueno->id)->update(['agente_confianza' => 'cauteloso']);
        $dueno = User::find($dueno->id);
        $dueno->load('extencions');

        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->actingAs($dueno, 'web');

        $cliente = Client::create(['name' => 'Fulano R1', 'user_id' => $dueno->id]);

        $nuevo = function ($nombre, $precio) use ($dueno) {
            return Article::create(['name' => $nombre, 'user_id' => $dueno->id, 'status' => 'active', 'final_price' => $precio, 'cost' => $precio / 2, 'stock' => 100, 'iva_id' => 2]);
        };

        $queda  = $nuevo('QUEDA R1', 1000);
        $borrar = $nuevo('BORRADO R1', 500);

        $presupuesto = Budget::create(['num' => 990031, 'user_id' => $dueno->id, 'client_id' => $cliente->id, 'total' => 100, 'budget_status_id' => PropuestaPresupuestoIaHelper::ESTADO_SIN_CONFIRMAR, 'moneda_id' => 1]);
        $presupuesto->articles()->attach($queda->id, ['amount' => 2, 'price' => 100, 'name' => 'QUEDA R1']);
        $presupuesto->articles()->attach($borrar->id, ['amount' => 1, 'price' => 50, 'name' => 'BORRADO R1']);

        // Borrado del todo: la fila del artículo ya no existe, el renglón del pivote sí.
        DB::table('articles')->where('id', $borrar->id)->delete();

        $conversation = AiConversation::create(['user_id' => $dueno->id, 'auth_user_id' => $dueno->id]);
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Rehacé el presupuesto vencido', 'estado' => 'listo']);
        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_presupuesto', ['presupuesto_origen' => 990031], $conversation, $assistant);
        $respuesta = json_decode($resultado['content'], true);

        $this->assertTrue(!empty($respuesta['ok']), $resultado['content']);

        $aviso = (string) AiMessageAction::find($respuesta['tarjeta_id'])->presentacion['aviso'];

        $this->assertStringContainsString('Copiado del presupuesto N° 990031', $aviso);
        $this->assertStringContainsString('No se copiaron 1 artículo', $aviso);
    }
}
