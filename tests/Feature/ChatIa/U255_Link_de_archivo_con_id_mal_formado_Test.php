<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\LinksDeArchivosIaHelper;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261207, unidad U1 (H1, alta) — la guarda de links ve también los ids mal formados.
 *
 * 🔴 EL CASO REAL (Pesca Mayorista, conv. 83-85, msj 746): el asistente escribió un link
 * `/asistente/archivo/8ea9663bc0de-4bd6-…` con un id de 35 caracteres (12-4-4-12) y un token de 43; ninguna herramienta
 * lo había devuelto. La guarda `sin_links_que_no_abren()` existe, pero su patrón exigía un id de exactamente 36
 * caracteres: el link mal formado no se reconocía y salía tal cual.
 *
 * Lo que se cuida (CA1): el link con id de 35 caracteres sale del texto y en su lugar va el aviso; un link real del
 * dueño en el mismo texto queda intacto.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U255_Link_de_archivo_con_id_mal_formado_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User El dueño. */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);

        $this->comercio = User::create([
            'name'         => 'Pesca U255',
            'company_name' => 'Pesca U255',
            'email'        => 'u255-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'api_url'      => 'https://api-u255.comerciocity.com',
        ]);
    }

    /**
     * 🔴 CA1 (reproduce H1): el link con id de 35 caracteres se reemplaza por el aviso y se cuenta como quitado; el link real
     * del mismo texto queda tal cual. Hoy el link inventado sale igual (el patrón pide 36 caracteres).
     *
     * @test
     */
    public function test_link_con_id_de_35_caracteres_se_saca_y_el_real_queda()
    {
        // El link real de la conversación (msj 746): id de 35 caracteres y token de 43.
        $inventado = 'https://api-x.comerciocity.com/asistente/archivo/8ea9663bc0de-4bd6-9c1e-0e0e8a0f0f95?t=4TpkLzvQ0zCzLmXKjBpK7rYb1QnVdHsAeWfNiTgUoSc';

        // Precondición: el id mide 35 caracteres (el caso que el patrón de 36 no ve).
        $id_inventado = basename((string) parse_url($inventado, PHP_URL_PATH));
        $this->assertSame(35, strlen($id_inventado), 'Precondición: el id inventado mide 35 caracteres.');

        $texto = "Te armo el Excel:\n\n" . $inventado;

        $r = LinksDeArchivosIaHelper::sin_links_que_no_abren($this->comercio->id, $texto);

        $this->assertStringNotContainsString('asistente/archivo/', $r['texto'], 'El link inventado no puede salir: ' . $r['texto']);
        $this->assertStringNotContainsString('8ea9663bc0de', $r['texto']);
        $this->assertStringContainsString(LinksDeArchivosIaHelper::AVISO, $r['texto']);
        $this->assertCount(1, $r['quitados']);

        // Un link real del dueño, en el mismo texto que el inventado, queda intacto.
        $tabla = [
            'titulo'   => 'Esmaltes U255',
            'columnas' => [['clave' => 'nombre', 'etiqueta' => 'Artículo', 'formato' => 'texto']],
            'filas'    => [['nombre' => 'ESMALTE AC. MULT. BLANCO']],
        ];

        $guardado = ArchivosDelAgenteIaHelper::guardar_tabla_en_excel($this->comercio->id, null, null, $tabla);

        $this->assertTrue($guardado['ok'], json_encode($guardado));

        $real = $guardado['link'];

        $mezcla = "Real: " . $real . "\nInventado: " . $inventado;

        $r = LinksDeArchivosIaHelper::sin_links_que_no_abren($this->comercio->id, $mezcla);

        $this->assertStringContainsString($real, $r['texto'], 'El link real queda intacto.');
        $this->assertStringNotContainsString('8ea9663bc0de', $r['texto']);
        $this->assertCount(1, $r['quitados']);
    }
}
