<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Misión nombres-agente-personal-whatsapp (11/12/2026): el chat del dueño se llama «agente personal» (antes
 * «asistente personal»). Lee el texto del mensaje 403 del middleware, que el usuario ve en pantalla.
 */
class NombresAgentePersonalTest extends TestCase
{
    /**
     * El mensaje de acceso denegado dice «agente personal».
     *
     * @return void
     */
    public function test_el_mensaje_del_middleware_dice_agente_personal()
    {
        $codigo = file_get_contents(app_path('Http/Middleware/SoloElDuenoIa.php'));

        $this->assertStringContainsString('El agente personal es privado.', $codigo);
        $this->assertStringNotContainsString('El asistente personal es privado.', $codigo);
    }
}
