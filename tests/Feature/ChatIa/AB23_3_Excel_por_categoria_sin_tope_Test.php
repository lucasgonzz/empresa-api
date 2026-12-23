<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261223 (AB3, CA10) — el Excel de una categoría se filtra por categoría y no tiene tope.
 *
 * EL CASO REAL (charla del 22/12): pidieron una categoría, el modelo filtró por «nombre contiene» y después ofreció «subir el límite»
 * de 100 filas, un tope que no existe.
 *
 * PHP 7.4.
 *
 * @group chat-ia
 */
class AB23_3_Excel_por_categoria_sin_tope_Test extends TestCase
{
    use DatabaseTransactions;

    /**
     * CA10: la consigna viaja una vez en todos los canales y la descripción de la herramienta lo repite.
     *
     * @test
     */
    public function ca10_la_consigna_y_la_descripcion_atan_categoria_al_filtro()
    {
        $comercio = User::create(['name' => 'Comercio AB23', 'email' => 'ab23-3-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);

        $conversation = AiConversation::create(['user_id' => $comercio->id, 'auth_user_id' => $comercio->id]);

        $service = new AsistenteIaService();

        // [con_acciones, es_whatsapp, es_app]
        foreach ([[true, false, false], [false, false, false], [true, true, false], [true, false, true]] as $caso) {
            $prompt = $service->build_system_prompt($conversation, $comercio, $caso[0], $caso[1], $caso[2]);

            $this->assertSame(1, substr_count($prompt, 'el filtro es categoria (o sub_categoria) igual con ese nombre, nunca nombre contiene'), json_encode($caso));
            $this->assertSame(1, substr_count($prompt, 'nunca digas que hay un tope o un límite'), json_encode($caso));
        }

        $descripcion = '';

        foreach ($service->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === 'exportar_articulos_excel') {
                $descripcion = $herramienta['description'];
            }
        }

        $this->assertStringContainsString('filtrá por categoria o sub_categoria', $descripcion);
        $this->assertStringContainsString('No hay tope de filas', $descripcion);
    }
}
