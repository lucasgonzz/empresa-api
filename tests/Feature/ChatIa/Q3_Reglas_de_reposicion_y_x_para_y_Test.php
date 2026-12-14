<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261214-b, Q1-B y Q3 — las dos reglas nuevas del prompt de listados, conteos y archivos
 * (AsistenteIaService::reglas_de_listados_conteos_y_archivos()).
 *
 * 🔴 Q1-B (Servian, conv 4): «armame el pedido para los proveedores con lo vendido» terminó con el asistente pidiendo el proveedor de más,
 * listando en texto, mandando las filas a exportar_excel y culpando al filtro por proveedor de exportar_articulos_excel, que trae TODO el
 * catálogo del proveedor y no lo vendido. La regla manda a `exportar_pedido_de_reposicion` y prohíbe esos tres desvíos.
 *
 * 🔴 Q3 (San Cayetano, conv 96): «Pásame el stock de riel para ménsula SC» contestó con las ménsulas («MENSULA … P/RIEL SC»): la búsqueda
 * por palabras tira «para» y el modelo tomó el primer resultado. Sin el argumento real de la búsqueda no hay una heurística segura
 * («nylon para bordeadora» hoy anda), así que se resuelve con una regla: en «X para Y» el artículo es X.
 *
 * Lo que se cuida: las dos reglas están en el prompt de TODOS los canales (con y sin acciones, WhatsApp y app) y UNA sola vez.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 *
 * @group chat-ia
 */
class Q3_Reglas_de_reposicion_y_x_para_y_Test extends TestCase
{
    use DatabaseTransactions;

    /**
     * 🔴 CA8: las dos reglas van en los cuatro juegos de herramientas, una sola vez cada una.
     *
     * @test
     */
    public function las_reglas_van_en_todos_los_canales_una_sola_vez()
    {
        $comercio = User::create([
            'name'     => 'Ferreteria Q3',
            'email'    => 'q3-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $conversation = AiConversation::create(['user_id' => $comercio->id, 'auth_user_id' => $comercio->id]);

        $service = new AsistenteIaService();

        // [con_acciones, es_whatsapp, es_app]
        foreach ([[true, false, false], [false, false, false], [true, true, false], [true, false, true]] as $caso) {

            $prompt = $service->build_system_prompt($conversation, $comercio, $caso[0], $caso[1], $caso[2]);

            $etiqueta = json_encode($caso);

            // Q1-B: el pedido a proveedores con lo vendido.
            $this->assertSame(1, substr_count($prompt, 'exportar_pedido_de_reposicion con el período'), 'Una sola vez. ' . $etiqueta);
            $this->assertStringContainsString('trae TODO el catálogo de ese proveedor, no lo vendido', $prompt, $etiqueta);

            // Q3: «X para Y».
            $this->assertSame(1, substr_count($prompt, 'el artículo pedido es X'), 'Una sola vez. ' . $etiqueta);
            $this->assertSame(1, substr_count($prompt, 'MENSULA P/RIEL SC'), 'Una sola vez. ' . $etiqueta);

            // La regla anterior sigue en su lugar (no se pisó el bloque).
            $this->assertSame(1, substr_count($prompt, 'Las CANTIDADES que decís'), $etiqueta);
        }
    }
}
