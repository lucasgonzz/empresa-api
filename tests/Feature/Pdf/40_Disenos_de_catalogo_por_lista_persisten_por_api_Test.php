<?php

namespace Tests\Feature\Pdf;

use App\Models\PdfColumnOption;
use App\Models\PdfColumnProfile;
use App\Models\PriceType;
use App\Models\User;
use App\Services\PdfColumnService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Los diseños de "Lista de artículos" (catálogo en PDF) quedan atados a UNA lista de precios y
 * viajan por la API real de perfiles (misión pdf-articulos-listas-cc, ticket #179 de Gol al Norte).
 * Criterios CA1, CA2 y CA3 del PLAN.
 *
 * El contrato: `pdf_column_profiles.price_type_id` guarda el ID de la lista del dueño (nunca el
 * nombre). NULL = el diseño de siempre. Un valor que no es una lista del dueño (ajena, inexistente,
 * basura, vacío, 0) se guarda NULL sin dar 422, y sólo tiene efecto en diseños de artículo.
 *
 * Datos ficticios fijos: listas Revendedor / Mayorista / Minorista de un dueño nuevo con
 * `listas_de_precio = 1`; hoja 210/210 con margen 5 (200 mm disponibles).
 *
 * @group pdf-articulos-listas-cc
 */
class Disenos_de_catalogo_por_lista_persisten_por_api_Test extends TestCase
{
    use DatabaseTransactions;

    /** Dueño del comercio de prueba (con listas de precio). */
    protected $dueno;

    /** Listas del dueño por nombre: ['Revendedor' => PriceType, 'Mayorista' => …, 'Minorista' => …]. */
    protected $listas = [];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->dueno = $this->crear_dueno('Dueno catalogo por lista');
        $this->listas = $this->crear_listas($this->dueno);

        $this->actingAs($this->dueno, 'web');
    }

    // ── Ayudas ──────────────────────────────────────────────────────────────────────────────

    /**
     * Un dueño nuevo (owner_id null) con las listas de precio prendidas.
     *
     * @param string $nombre
     * @return \App\Models\User
     */
    protected function crear_dueno($nombre)
    {
        return User::create([
            'name'             => $nombre,
            'company_name'     => $nombre,
            'email'            => 'catalogo-lista-'.uniqid('', true).'@test.local',
            'password'         => Hash::make('secret'),
            'status'           => 'commerce',
            'listas_de_precio' => 1,
        ]);
    }

    /**
     * Las tres listas del dueño, en el orden de §6 (Revendedor 1, Mayorista 2, Minorista 3).
     *
     * @param \App\Models\User $dueno
     * @return array nombre => PriceType
     */
    protected function crear_listas(User $dueno)
    {
        $listas = [];

        foreach (['Revendedor' => 1, 'Mayorista' => 2, 'Minorista' => 3] as $nombre => $posicion) {
            $listas[$nombre] = PriceType::create([
                'name'     => $nombre,
                'user_id'  => $dueno->id,
                'position' => $posicion,
            ]);
        }

        return $listas;
    }

    /**
     * La opción del catálogo global de columnas de artículo por su resolver (se siembra desde el
     * código al pedir el catálogo).
     *
     * @param string $resolver
     * @return \App\Models\PdfColumnOption
     */
    protected function opcion($resolver)
    {
        PdfColumnService::get_options('article');

        $opcion = PdfColumnOption::where('model_name', 'article')->where('value_resolver', $resolver)->first();

        $this->assertNotNull($opcion, 'Falta la opción de artículo '.$resolver);

        return $opcion;
    }

    /**
     * Una fila de `pdf_column_options` tal como la manda la SPA.
     *
     * @param string $resolver
     * @param int    $orden
     * @param int    $ancho
     * @return array
     */
    protected function columna($resolver, $orden, $ancho)
    {
        return [
            'id'    => $this->opcion($resolver)->id,
            'pivot' => ['visible' => true, 'order' => $orden, 'width' => $ancho, 'wrap_content' => false],
        ];
    }

    /**
     * El cuerpo de un POST de diseño "Lista de artículos".
     *
     * @param string $nombre
     * @param array  $columnas
     * @param array  $extra
     * @return array
     */
    protected function cuerpo_de_catalogo($nombre, array $columnas, array $extra = [])
    {
        return array_merge([
            'model_name'         => 'article',
            'name'               => $nombre,
            'paper_width_mm'     => 210,
            'printable_width_mm' => 210,
            'margin_mm'          => 5,
            'pdf_column_options' => $columnas,
        ], $extra);
    }

    /**
     * Las columnas visibles de un diseño leído por la API, ordenadas, como [resolver => [order, width]].
     *
     * @param array $modelo `model` de la respuesta de la API.
     * @return array
     */
    protected function columnas_visibles(array $modelo)
    {
        $visibles = [];

        foreach ($modelo['pdf_column_options'] as $opcion) {
            if (! empty($opcion['pivot']['visible'])) {
                $visibles[] = [
                    'resolver' => $opcion['value_resolver'],
                    'order'    => (int) $opcion['pivot']['order'],
                    'width'    => (float) $opcion['pivot']['width'],
                ];
            }
        }

        usort($visibles, function ($a, $b) {
            return $a['order'] - $b['order'];
        });

        return $visibles;
    }

    /**
     * Crea los dos diseños de §6 (Mayorista y Minorista) por la API y devuelve sus ids.
     *
     * @return array ['mayorista' => id, 'minorista' => id]
     */
    protected function crear_los_dos_disenos()
    {
        $mayorista = $this->postJson('api/pdf-column-profiles', $this->cuerpo_de_catalogo('Catálogo Mayorista', [
            $this->columna('article_first_image', 1, 30),
            $this->columna('article_name', 2, 120),
            $this->columna('article_final_price', 3, 50),
        ], ['price_type_id' => $this->listas['Mayorista']->id]));
        $mayorista->assertStatus(201);

        $minorista = $this->postJson('api/pdf-column-profiles', $this->cuerpo_de_catalogo('Catálogo Minorista', [
            $this->columna('article_name', 1, 100),
            $this->columna('article_bar_code', 2, 40),
            $this->columna('article_final_price', 3, 60),
        ], ['price_type_id' => $this->listas['Minorista']->id]));
        $minorista->assertStatus(201);

        return [
            'mayorista' => $mayorista->json('model.id'),
            'minorista' => $minorista->json('model.id'),
        ];
    }

    // ── CA1 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Criterio de cierre del pedido: se guardan y reabren dos diseños con listas distintas y se
     * conservan sus columnas y anchos.
     *
     * @test
     */
    public function dos_disenos_con_listas_distintas_se_guardan_y_se_reabren_con_sus_columnas_y_anchos()
    {
        $ids = $this->crear_los_dos_disenos();

        /** Reabrir el Mayorista (GET real). */
        $mayorista = $this->getJson('api/pdf-column-profiles/'.$ids['mayorista']);
        $mayorista->assertStatus(200);
        $this->assertSame($this->listas['Mayorista']->id, (int) $mayorista->json('model.price_type_id'));
        $this->assertSame([
            ['resolver' => 'article_first_image', 'order' => 1, 'width' => 30.0],
            ['resolver' => 'article_name', 'order' => 2, 'width' => 120.0],
            ['resolver' => 'article_final_price', 'order' => 3, 'width' => 50.0],
        ], $this->columnas_visibles($mayorista->json('model')));

        /** Reabrir el Minorista (GET real). */
        $minorista = $this->getJson('api/pdf-column-profiles/'.$ids['minorista']);
        $minorista->assertStatus(200);
        $this->assertSame($this->listas['Minorista']->id, (int) $minorista->json('model.price_type_id'));
        $this->assertSame([
            ['resolver' => 'article_name', 'order' => 1, 'width' => 100.0],
            ['resolver' => 'article_bar_code', 'order' => 2, 'width' => 40.0],
            ['resolver' => 'article_final_price', 'order' => 3, 'width' => 60.0],
        ], $this->columnas_visibles($minorista->json('model')));

        /** El listado del ABM trae los dos, cada uno con su lista. */
        $listado = $this->getJson('api/pdf-column-profiles?model_name=article');
        $listado->assertStatus(200);

        $lista_por_nombre = [];
        foreach ($listado->json('models') as $modelo) {
            $lista_por_nombre[$modelo['name']] = isset($modelo['price_type_id']) ? (int) $modelo['price_type_id'] : null;
        }

        $this->assertSame($this->listas['Mayorista']->id, $lista_por_nombre['Catálogo Mayorista'] ?? null);
        $this->assertSame($this->listas['Minorista']->id, $lista_por_nombre['Catálogo Minorista'] ?? null);
    }

    // ── CA2 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Cambiar los anchos de un diseño (PUT sin la clave price_type_id) conserva su lista y no toca
     * el otro diseño.
     *
     * @test
     */
    public function actualizar_los_anchos_de_un_diseno_no_toca_su_lista_ni_el_otro_diseno()
    {
        $ids = $this->crear_los_dos_disenos();

        $antes_minorista = $this->getJson('api/pdf-column-profiles/'.$ids['minorista'])->json('model');

        $response = $this->putJson('api/pdf-column-profiles/'.$ids['mayorista'], [
            'pdf_column_options' => [
                $this->columna('article_first_image', 1, 40),
                $this->columna('article_name', 2, 110),
                $this->columna('article_final_price', 3, 50),
            ],
        ]);
        $response->assertStatus(200);

        $mayorista = $this->getJson('api/pdf-column-profiles/'.$ids['mayorista'])->json('model');
        $this->assertSame($this->listas['Mayorista']->id, (int) ($mayorista['price_type_id'] ?? 0), 'Un PUT sin price_type_id no puede borrar la lista.');
        $this->assertSame([
            ['resolver' => 'article_first_image', 'order' => 1, 'width' => 40.0],
            ['resolver' => 'article_name', 'order' => 2, 'width' => 110.0],
            ['resolver' => 'article_final_price', 'order' => 3, 'width' => 50.0],
        ], $this->columnas_visibles($mayorista));

        $despues_minorista = $this->getJson('api/pdf-column-profiles/'.$ids['minorista'])->json('model');
        $this->assertSame($this->listas['Minorista']->id, (int) ($despues_minorista['price_type_id'] ?? 0));
        $this->assertSame($this->columnas_visibles($antes_minorista), $this->columnas_visibles($despues_minorista), 'El otro diseño tiene que quedar idéntico.');
    }

    /**
     * `price_type_id` vacío o 0 en un PUT desata la lista (vuelve a "elegir al imprimir").
     *
     * @test
     */
    public function price_type_id_vacio_o_cero_lo_borra()
    {
        $ids = $this->crear_los_dos_disenos();
        $this->assertSame($this->listas['Mayorista']->id, (int) PdfColumnProfile::find($ids['mayorista'])->price_type_id, 'Punto de partida: el diseño tiene su lista.');

        foreach (['', 0, '0', null] as $vacio) {
            /** Se le vuelve a poner la lista antes de cada intento, directo en la base. */
            PdfColumnProfile::where('id', $ids['mayorista'])->update(['price_type_id' => $this->listas['Mayorista']->id]);

            $this->putJson('api/pdf-column-profiles/'.$ids['mayorista'], ['price_type_id' => $vacio])->assertStatus(200);

            $this->assertNull(
                PdfColumnProfile::find($ids['mayorista'])->price_type_id,
                'price_type_id '.var_export($vacio, true).' tiene que dejar el diseño sin lista.'
            );
        }
    }

    // ── CA3 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Una lista de otro dueño, una que no existe o basura se guarda NULL, sin error (es un select,
     * no hay texto que corregir): el diseño nunca queda apuntando a una lista que no es del dueño.
     *
     * @test
     */
    public function una_lista_ajena_inexistente_o_basura_se_guarda_null()
    {
        $otro_dueno = $this->crear_dueno('Otro dueno ajeno');
        $lista_ajena = $this->crear_listas($otro_dueno)['Mayorista'];

        /** Control positivo: una lista PROPIA sí se guarda (sin esto, "guarda null" pasaría con la clave ignorada). */
        $propia = $this->postJson('api/pdf-column-profiles', $this->cuerpo_de_catalogo('Catálogo propio', [
            $this->columna('article_name', 1, 150),
            $this->columna('article_final_price', 2, 50),
        ], ['price_type_id' => $this->listas['Mayorista']->id]));
        $propia->assertStatus(201);
        $this->assertSame($this->listas['Mayorista']->id, (int) $propia->json('model.price_type_id'), 'Una lista propia tiene que guardarse.');

        foreach ([$lista_ajena->id, 999999999, 'abc'] as $invalido) {
            $response = $this->postJson('api/pdf-column-profiles', $this->cuerpo_de_catalogo('Catálogo inválido '.uniqid(), [
                $this->columna('article_name', 1, 150),
                $this->columna('article_final_price', 2, 50),
            ], ['price_type_id' => $invalido]));

            $response->assertStatus(201);
            $this->assertNull($response->json('model.price_type_id'), 'POST con '.var_export($invalido, true).' tiene que guardar null.');
            $this->assertNull(PdfColumnProfile::find($response->json('model.id'))->price_type_id);
        }

        /** Lo mismo en el PUT: un diseño con lista válida pasa a null si le mandan una ajena. */
        $ids = $this->crear_los_dos_disenos();
        $this->assertSame($this->listas['Mayorista']->id, (int) PdfColumnProfile::find($ids['mayorista'])->price_type_id, 'Punto de partida: el diseño tiene su lista.');

        $this->putJson('api/pdf-column-profiles/'.$ids['mayorista'], ['price_type_id' => $lista_ajena->id])->assertStatus(200);
        $this->assertNull(PdfColumnProfile::find($ids['mayorista'])->price_type_id, 'PUT con una lista ajena tiene que guardar null.');
    }

    /**
     * La lista sólo tiene sentido en un diseño de artículo: en uno de venta se guarda NULL.
     *
     * @test
     */
    public function un_diseno_de_venta_no_guarda_lista()
    {
        /** El catálogo de columnas de venta se siembra desde el código al pedirlo. */
        PdfColumnService::get_options('sale');

        $opcion_de_venta = PdfColumnOption::where('model_name', 'sale')->orderBy('id')->first();

        $this->assertNotNull($opcion_de_venta, 'No se pudo sembrar el catálogo de columnas de venta.');

        $response = $this->postJson('api/pdf-column-profiles', [
            'model_name'         => 'sale',
            'name'               => 'Remito con lista inútil',
            'paper_width_mm'     => 210,
            'printable_width_mm' => 210,
            'margin_mm'          => 5,
            'price_type_id'      => $this->listas['Mayorista']->id,
            'pdf_column_options' => [
                ['id' => $opcion_de_venta->id, 'pivot' => ['visible' => true, 'order' => 0, 'width' => 50, 'wrap_content' => false]],
            ],
        ]);

        $response->assertStatus(201);
        $this->assertNull(PdfColumnProfile::find($response->json('model.id'))->price_type_id, 'Un diseño de venta no guarda lista.');

        /** Control positivo: la misma lista en un diseño de ARTÍCULO sí se guarda (sin esto el test pasaría con la clave ignorada). */
        $de_articulo = $this->postJson('api/pdf-column-profiles', $this->cuerpo_de_catalogo('Catálogo de control', [
            $this->columna('article_name', 1, 150),
            $this->columna('article_final_price', 2, 50),
        ], ['price_type_id' => $this->listas['Mayorista']->id]));
        $de_articulo->assertStatus(201);
        $this->assertSame($this->listas['Mayorista']->id, (int) $de_articulo->json('model.price_type_id'), 'La lista sí se guarda en un diseño de artículo.');
    }

    /**
     * Duplicar un diseño copia también su lista.
     *
     * @test
     */
    public function duplicar_copia_la_lista()
    {
        $ids = $this->crear_los_dos_disenos();

        $response = $this->postJson('api/pdf-column-profiles/'.$ids['mayorista'].'/duplicate');
        $response->assertStatus(201);

        $copia = PdfColumnProfile::find($response->json('model.id'));

        $this->assertNotNull($copia);
        $this->assertNotSame($ids['mayorista'], $copia->id);
        $this->assertSame($this->listas['Mayorista']->id, (int) $copia->price_type_id, 'La copia tiene que quedar con la lista del original.');
    }
}
