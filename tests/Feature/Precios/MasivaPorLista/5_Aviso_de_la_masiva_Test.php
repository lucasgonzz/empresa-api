<?php

namespace Tests\Feature\Precios\MasivaPorLista;

use App\Notifications\GlobalNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * El aviso final de la actualización masiva de artículos dice QUÉ cambió y EN CUÁLES artículos
 * (misión precios-masivos-listas, 1/12/2026; PLAN CA10, CA11 y CA12). Vale para toda masiva de
 * artículos, no sólo por lista.
 *
 * El aviso es la `GlobalNotification` que `MasiveUpdateHelper::notify_result()` manda al dueño al
 * terminar la última tanda. La sección 0 "Resultado" queda IDÉNTICA a la de hoy (los tests de
 * `ChatIa/66_...` la fijan) y se SUMAN:
 *  - "Qué cambió": una línea por acción del formulario con cuántos artículos cambió.
 *  - "Artículos actualizados": los primeros 10 con `#número nombre`, y "y N artículos más: tocá
 *    «Ver historial» para verlos todos." si hay más.
 *  - "Qué se pidió": en lugar de las dos anteriores, cuando no cambió ningún artículo.
 * La reversión avisa como hoy, sin secciones nuevas.
 *
 * El job es el real (con la cola de tandas real) y `DB::afterCommit()` corre como en producción
 * (trait AfterCommitComoEnProduccion): sin él, bajo DatabaseTransactions el aviso nunca se emite.
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 ni de PHP 8.1 (expresiones de
 * comparación nuevas, operador de acceso seguro, argumentos nombrados, tipos unión, etc.).
 *
 * @group precios-masivos-listas
 */
class Aviso_de_la_masiva_Test extends MasivaPorListaTestCase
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
     * Los avisos globales que recibió el dueño, en el orden en que salieron.
     *
     * @return array Lista de \App\Notifications\GlobalNotification
     */
    protected function avisos()
    {
        return Notification::sent($this->dueno, GlobalNotification::class)->values()->all();
    }

    /**
     * El último aviso global que recibió el dueño (falla si no recibió ninguno).
     *
     * @return \App\Notifications\GlobalNotification
     */
    protected function ultimo_aviso()
    {
        $avisos = $this->avisos();

        $this->assertNotEmpty($avisos, 'El dueño no recibió ningún aviso de la masiva.');

        return $avisos[count($avisos) - 1];
    }

    /**
     * "#número nombre" de un artículo, el renglón con el que lo lista el aviso. Sin número (null o
     * vacío) el renglón es sólo el nombre.
     *
     * @param  \App\Models\Article $articulo
     * @return string
     */
    protected function renglon($articulo)
    {
        $fila = DB::table('articles')->where('id', $articulo->id)->first();

        if ($fila->num === null || trim((string) $fila->num) === '') {
            return $fila->name;
        }

        return '#' . $fila->num . ' ' . $fila->name;
    }

    /**
     * CA10: "Aumentar el precio manual 10 %" de Mayorista sobre A y B. Alcanzó 2, cambió 1 (B).
     * "Resultado" idéntico a hoy; "Qué cambió" con una línea; "Artículos actualizados" con B.
     *
     * @return void
     */
    public function test_que_cambio_y_cuales()
    {
        $a = $this->articulo_a('zz Articulo A aviso');
        $b = $this->articulo_b('zz Articulo B aviso');

        $this->masiva([$a->id, $b->id], [
            $this->item(
                'increment_price_lista_' . $this->mayorista->id,
                10,
                $this->etiqueta('Aumentar el', 'Precio manual', $this->mayorista),
                0
            ),
        ]);

        $aviso = $this->ultimo_aviso();

        $this->assertSame('La actualización masiva de artículos finalizó correctamente', $aviso->message_text);
        $this->assertCount(3, $aviso->info_to_show, 'Resultado + Qué cambió + Artículos actualizados.');

        $this->assertSame([
            'title'    => 'Resultado',
            'parrafos' => ['Artículos alcanzados: 2', 'Registros afectados: 1', 'Cambios aplicados: 1'],
        ], $aviso->info_to_show[0], 'La sección Resultado queda igual que hoy.');

        $this->assertSame([
            'title'    => 'Qué cambió',
            'parrafos' => ['Aumentar el Precio manual — lista zz Mayorista 10 %: 1 artículo'],
        ], $aviso->info_to_show[1]);

        $this->assertSame([
            'title'    => 'Artículos actualizados',
            'parrafos' => [$this->renglon($b)],
        ], $aviso->info_to_show[2]);
    }

    /**
     * CA10: dos acciones en la misma masiva (costo +5 % y margen de Mayorista +10 %) sobre 3
     * artículos: una línea por acción, en el orden del formulario, cada una con su cuenta.
     *
     * @return void
     */
    public function test_dos_acciones()
    {
        $articulos = [
            $this->articulo_a('zz Articulo uno'),
            $this->articulo_a('zz Articulo dos'),
            $this->articulo_a('zz Articulo tres'),
        ];

        $ids = [];
        $renglones = [];

        foreach ($articulos as $articulo) {
            $ids[]       = $articulo->id;
            $renglones[] = $this->renglon($articulo);
        }

        $this->masiva($ids, [
            $this->item('increment_cost', 5, 'Aumentar el Costo', 0),
            $this->item(
                'increment_percentage_gain_lista_' . $this->mayorista->id,
                10,
                $this->etiqueta('Aumentar el', 'Margen de ganancia', $this->mayorista),
                0
            ),
        ]);

        $aviso = $this->ultimo_aviso();

        $this->assertCount(3, $aviso->info_to_show);

        $this->assertSame([
            'title'    => 'Qué cambió',
            'parrafos' => [
                'Aumentar el Costo 5 %: 3 artículos',
                'Aumentar el Margen de ganancia — lista zz Mayorista 10 %: 3 artículos',
            ],
        ], $aviso->info_to_show[1]);

        $this->assertSame('Artículos actualizados', $aviso->info_to_show[2]['title']);

        $listados = $aviso->info_to_show[2]['parrafos'];
        sort($listados);
        sort($renglones);

        $this->assertSame($renglones, $listados, 'Los tres artículos aparecen, cada uno una vez.');
    }

    /**
     * CA11: 12 artículos cambiados (costo +5 %, una acción genérica: el aviso nuevo vale para toda
     * masiva de artículos): "Artículos actualizados" trae 10 renglones y la línea "y 2 artículos
     * más: tocá «Ver historial» para verlos todos.". No se fija el orden de los 10.
     *
     * @return void
     */
    public function test_mas_de_diez()
    {
        $ids = [];
        $renglones = [];

        for ($i = 1; $i <= 12; $i++) {
            $articulo    = $this->articulo_a('zz Articulo ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT));
            $ids[]       = $articulo->id;
            $renglones[] = $this->renglon($articulo);
        }

        $this->masiva($ids, [
            $this->item('increment_cost', 5, 'Aumentar el Costo', 0),
        ]);

        $aviso = $this->ultimo_aviso();

        $this->assertSame(['Registros afectados: 12', 'Cambios aplicados: 12'], $aviso->info_to_show[0]['parrafos']);
        $this->assertCount(3, $aviso->info_to_show, 'Resultado + Qué cambió + Artículos actualizados.');

        $this->assertSame([
            'title'    => 'Qué cambió',
            'parrafos' => ['Aumentar el Costo 5 %: 12 artículos'],
        ], $aviso->info_to_show[1]);

        $this->assertSame('Artículos actualizados', $aviso->info_to_show[2]['title']);

        $parrafos = $aviso->info_to_show[2]['parrafos'];

        $this->assertCount(11, $parrafos, '10 renglones y la línea de "y N más".');
        $this->assertSame('y 2 artículos más: tocá «Ver historial» para verlos todos.', $parrafos[10]);

        $listados = array_slice($parrafos, 0, 10);

        $this->assertCount(10, array_unique($listados), 'Los 10 renglones son artículos distintos.');
        $this->assertSame([], array_diff($listados, $renglones), 'Todos los renglones son de la masiva.');
    }

    /**
     * CA12: "Aumentar el precio manual 10 %" sólo sobre A (sin precio manual): no cambia nada. El
     * mensaje y la sección "Resultado" son los de hoy, y en lugar de las secciones nuevas aparece
     * "Qué se pidió" explicando por qué.
     *
     * @return void
     */
    public function test_sin_cambios_explica()
    {
        $a = $this->articulo_a('zz Articulo A sin cambios');

        $this->masiva([$a->id], [
            $this->item(
                'increment_price_lista_' . $this->mayorista->id,
                10,
                $this->etiqueta('Aumentar el', 'Precio manual', $this->mayorista),
                0
            ),
        ]);

        $aviso = $this->ultimo_aviso();

        $this->assertSame('La actualización masiva de artículos terminó sin cambiar ningún artículo', $aviso->message_text);
        $this->assertSame('warning', $aviso->color_variant);

        $this->assertSame([
            'title'    => 'Resultado',
            'parrafos' => [
                'Alcanzó a 1 artículo, pero no cambió: ya tenía esos valores o el cambio no se le aplica.',
                'Registros afectados: 0',
                'Cambios aplicados: 0',
            ],
        ], $aviso->info_to_show[0], 'La sección Resultado queda igual que hoy.');

        $this->assertCount(2, $aviso->info_to_show, 'Resultado + Qué se pidió.');

        $this->assertSame([
            'title'    => 'Qué se pidió',
            'parrafos' => [
                'Aumentar el Precio manual — lista zz Mayorista 10 %: no cambió ningún artículo. Solo cambia los que ya tienen precio manual en esa lista.',
            ],
        ], $aviso->info_to_show[1]);
    }

    /**
     * CA12: la reversión sigue avisando como hoy: "Resultado" solo, sin "Qué cambió" ni "Artículos
     * actualizados".
     *
     * @return void
     */
    public function test_reversion_sin_secciones()
    {
        $b = $this->articulo_b('zz Articulo B reversion');

        $masiva = $this->masiva([$b->id], [
            $this->item(
                'increment_price_lista_' . $this->mayorista->id,
                10,
                $this->etiqueta('Aumentar el', 'Precio manual', $this->mayorista),
                0
            ),
        ]);

        $this->assertCount(3, $this->ultimo_aviso()->info_to_show, 'Fixture: la masiva original sí trae las secciones nuevas.');

        $this->revertir($masiva);

        $aviso = $this->ultimo_aviso();

        $this->assertSame('La reversión de la actualización masiva finalizó correctamente', $aviso->message_text);
        $this->assertCount(1, $aviso->info_to_show, 'La reversión sólo trae "Resultado".');
        $this->assertSame('Resultado', $aviso->info_to_show[0]['title']);
    }
}
