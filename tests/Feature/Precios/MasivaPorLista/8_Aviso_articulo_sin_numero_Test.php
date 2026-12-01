<?php

namespace Tests\Feature\Precios\MasivaPorLista;

use App\Notifications\GlobalNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * El aviso de la masiva no arma un "# nombre" con numeral vacío cuando el artículo no tiene número
 * (misión precios-masivos-listas, 1/12/2026). La columna `articles.num` admite null (cuentas reales
 * e importaciones). Sin número el renglón es sólo el nombre; con número queda "#número nombre".
 * El orden es determinístico: primero los que tienen número (de menor a mayor) y después los que no
 * lo tienen, por id.
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 en este archivo.
 *
 * @group precios-masivos-listas
 */
class Aviso_articulo_sin_numero_Test extends MasivaPorListaTestCase
{
    use \Tests\Support\EjecutaMasivasAsincronas;
    use \Tests\Support\AfterCommitComoEnProduccion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ejecutar_after_commit_como_en_produccion();

        $this->armar_comercios();

        Notification::fake();
    }

    /**
     * Tres artículos: uno sin número, uno con número 7 y otro sin número. El aviso lista primero el
     * numerado y después los sin número por id, sin ningún "# " vacío.
     *
     * @return void
     */
    public function test_renglones_con_y_sin_numero()
    {
        $sin_numero_uno = $this->articulo_a('zz Clavos N° 2');
        $con_numero     = $this->articulo_a('zz Tornillo');
        $sin_numero_dos = $this->articulo_a('zz Arandela');

        DB::table('articles')->whereIn('id', [$sin_numero_uno->id, $sin_numero_dos->id])->update(['num' => null]);
        DB::table('articles')->where('id', $con_numero->id)->update(['num' => 7]);

        $this->masiva([$sin_numero_uno->id, $con_numero->id, $sin_numero_dos->id], [
            $this->item('increment_cost', 5, 'Aumentar el Costo', 0),
        ]);

        $avisos = Notification::sent($this->dueno, GlobalNotification::class)->values()->all();
        $this->assertNotEmpty($avisos, 'El dueño no recibió ningún aviso de la masiva.');
        $aviso = $avisos[count($avisos) - 1];

        $seccion = null;
        foreach ($aviso->info_to_show as $item) {
            if ($item['title'] === 'Artículos actualizados') {
                $seccion = $item;
            }
        }

        $this->assertNotNull($seccion, 'Falta la sección Artículos actualizados.');

        $this->assertSame([
            '#7 zz Tornillo',
            'zz Clavos N° 2',
            'zz Arandela',
        ], $seccion['parrafos']);
    }
}
