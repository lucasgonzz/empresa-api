<?php

namespace Tests\Feature\Autopartes;

use Illuminate\Support\Facades\DB;

/**
 * CA4, CA5 y CA6 — equivalencias por códigos de referencia: equivalentes por código normalizado (en los dos
 * sentidos), sin transitividad, vincular y desvincular a mano, y el alta/baja de códigos con sus límites.
 *
 * Endpoints (PLAN §2.7): GET article/{id}/equivalences, POST/DELETE article/{id}/reference-codes[/{code_id}],
 * POST/DELETE article/{id}/equivalents[/{other_id}].
 *
 * Antes de implementar fallan por ruta inexistente (404) y tabla inexistente (article_reference_codes).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class ArticleEquivalenceTest extends AutopartesTestCase
{
    /**
     * Habilita la extensión: los endpoints viven en el grupo protegido por ella.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enable_extension();
    }

    /**
     * Pide el detalle de equivalencias de un artículo.
     *
     * @param int $article_id
     * @return array
     */
    private function equivalences(int $article_id): array
    {
        return $this->getJson("/api/article/{$article_id}/equivalences")->assertOk()->json();
    }

    /**
     * Ids de los equivalentes de un artículo, en el orden devuelto.
     *
     * @param int $article_id
     * @return array
     */
    private function equivalent_ids(int $article_id): array
    {
        return array_map('intval', array_column($this->equivalences($article_id)['equivalents'], 'article_id'));
    }

    /**
     * CA4 — A (Monroe) con «5U0 413 031» y B (Corven) con «5U0413031»: A lista a B con sus datos y el código que
     * B tiene cargado, B lista a A, y un tercero sin relación, uno de otro comercio y uno borrado no aparecen.
     *
     * @return void
     */
    public function test_equivalentes_por_codigo_normalizado_en_los_dos_sentidos(): void
    {
        $monroe = $this->make_article_brand('Monroe');
        $corven = $this->make_article_brand('Corven');
        $a = $this->make_article('Amortiguador Monroe', ['brand_id' => $monroe, 'provider_code' => 'MON-1', 'final_price' => 200, 'stock' => 3]);
        $b = $this->make_article('Amortiguador Corven', ['brand_id' => $corven, 'provider_code' => 'COR-9', 'final_price' => 150.5, 'stock' => 7]);
        $unrelated = $this->make_article('Amortiguador sin relación');
        $deleted = $this->make_article('Amortiguador borrado');
        $other_owner = $this->make_other_owner();
        $foreign = $this->make_article('Amortiguador de otro comercio', ['user_id' => $other_owner->id]);

        $this->postJson("/api/article/{$a->id}/reference-codes", ['code' => ' 5U0  413 031 '])->assertCreated();
        $this->postJson("/api/article/{$b->id}/reference-codes", ['code' => '5U0413031'])->assertCreated();
        $this->add_code($unrelated->id, '5U0-413-032');
        $this->add_code($deleted->id, '5U0 413 031');
        $this->add_code($foreign->id, '5U0413031', 'manual', $other_owner->id);
        $deleted->delete();

        $from_a = $this->equivalences($a->id);
        $this->assertSame([['code' => '5U0 413 031', 'source' => 'manual']], array_map(function ($code) {
            return ['code' => $code['code'], 'source' => $code['source']];
        }, $from_a['reference_codes']));
        $this->assertCount(1, $from_a['equivalents']);
        $equivalent = $from_a['equivalents'][0];
        $this->assertSame($b->id, (int) $equivalent['article_id']);
        $this->assertSame('Amortiguador Corven', $equivalent['name']);
        $this->assertSame('Corven', $equivalent['brand']);
        $this->assertSame('COR-9', $equivalent['provider_code']);
        $this->assertEquals(150.5, $equivalent['final_price']);
        $this->assertEquals(7, $equivalent['stock']);
        $this->assertSame(['5U0413031'], $equivalent['shared_codes']);

        $from_b = $this->equivalences($b->id);
        $this->assertSame([$a->id], array_map('intval', array_column($from_b['equivalents'], 'article_id')));
        $this->assertSame('Monroe', $from_b['equivalents'][0]['brand']);
        $this->assertSame(['5U0 413 031'], $from_b['equivalents'][0]['shared_codes']);

        $this->assertSame([], $this->equivalent_ids($unrelated->id));
    }

    /**
     * CA5 — A–B comparten «X1» y B–C comparten «Y2»: los equivalentes de A son [B], los de C [B] y los de B [A, C].
     * La equivalencia no se encadena.
     *
     * @return void
     */
    public function test_no_hay_transitividad(): void
    {
        $a = $this->make_article('Pieza A');
        $b = $this->make_article('Pieza B');
        $c = $this->make_article('Pieza C');
        $this->add_code($a->id, 'X1');
        $this->add_code($b->id, 'X1');
        $this->add_code($b->id, 'Y2');
        $this->add_code($c->id, 'Y2');

        $this->assertSame([$b->id], $this->equivalent_ids($a->id));
        $this->assertSame([$b->id], $this->equivalent_ids($c->id));
        $this->assertSame([$a->id, $c->id], $this->equivalent_ids($b->id));
    }

    /**
     * CA6 — A y B sin códigos: vincular deja en los dos un código EQ-<n> idéntico (source link) y son
     * equivalentes; quitar el vínculo deja a B sin códigos, a A sin el EQ huérfano, y ninguno lista al otro.
     *
     * @return void
     */
    public function test_vincular_sin_codigos_genera_eq_y_quitar_desvincula(): void
    {
        $a = $this->make_article('Filtro A');
        $b = $this->make_article('Filtro B');

        $linked = $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => $b->id])->assertOk()->json();
        $this->assertSame([$b->id], array_map('intval', array_column($linked['equivalents'], 'article_id')));

        $a_rows = DB::table('article_reference_codes')->where('article_id', $a->id)->get();
        $b_rows = DB::table('article_reference_codes')->where('article_id', $b->id)->get();
        $this->assertCount(1, $a_rows);
        $this->assertCount(1, $b_rows);
        $this->assertSame('link', $a_rows[0]->source);
        $this->assertSame('link', $b_rows[0]->source);
        $this->assertSame($a_rows[0]->code, $b_rows[0]->code);
        $this->assertSame($a_rows[0]->normalized_code, $b_rows[0]->normalized_code);
        $this->assertSame(1, preg_match('/^EQ-\d+$/', $a_rows[0]->code));
        $this->assertSame('eq' . substr($a_rows[0]->code, 3), $a_rows[0]->normalized_code);
        $this->assertSame($this->owner_id(), (int) $a_rows[0]->user_id);

        $this->assertSame([$b->id], $this->equivalent_ids($a->id));
        $this->assertSame([$a->id], $this->equivalent_ids($b->id));

        // Vincular otra vez lo que ya está vinculado no agrega nada.
        $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => $b->id])->assertOk();
        $this->assertSame(1, DB::table('article_reference_codes')->where('article_id', $a->id)->count());
        $this->assertSame(1, DB::table('article_reference_codes')->where('article_id', $b->id)->count());

        $this->deleteJson("/api/article/{$a->id}/equivalents/{$b->id}")->assertOk();

        $this->assertSame(0, DB::table('article_reference_codes')->where('article_id', $b->id)->count());
        $this->assertSame(0, DB::table('article_reference_codes')->where('article_id', $a->id)->count(), 'El EQ huérfano se limpia.');
        $this->assertSame([], $this->equivalent_ids($a->id));
        $this->assertSame([], $this->equivalent_ids($b->id));
    }

    /**
     * CA6 — A con «5U0 413 031» y C sin códigos: vincular deja a C con «5U0 413 031» (link) y A sin cambios.
     *
     * @return void
     */
    public function test_vincular_copia_el_codigo_existente(): void
    {
        $a = $this->make_article('Pastilla A');
        $c = $this->make_article('Pastilla C');
        $this->add_code($a->id, '5U0 413 031');

        $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => $c->id])->assertOk();

        $c_rows = DB::table('article_reference_codes')->where('article_id', $c->id)->get();
        $this->assertCount(1, $c_rows);
        $this->assertSame('5U0 413 031', $c_rows[0]->code);
        $this->assertSame('5u0413031', $c_rows[0]->normalized_code);
        $this->assertSame('link', $c_rows[0]->source);
        $a_rows = DB::table('article_reference_codes')->where('article_id', $a->id)->get();
        $this->assertCount(1, $a_rows);
        $this->assertSame('manual', $a_rows[0]->source);
        $this->assertSame([$c->id], $this->equivalent_ids($a->id));
    }

    /**
     * Vincular elige el código indicado (de A) o, sin indicar, el primero de A por id; si A no tiene y B sí, A
     * recibe el primero de B.
     *
     * @return void
     */
    public function test_vincular_elige_el_codigo_indicado_o_el_primero(): void
    {
        $a = $this->make_article('Correa A');
        $b = $this->make_article('Correa B');
        $c = $this->make_article('Correa C');
        $first = $this->add_code($a->id, 'PRIMERO-1');
        $second = $this->add_code($a->id, 'SEGUNDO-2');

        $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => $b->id, 'reference_code_id' => $second])->assertOk();
        $this->assertSame(['segundo2'], $this->normalized_codes($b->id));

        $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => $c->id])->assertOk();
        $this->assertSame(['primero1'], $this->normalized_codes($c->id));
        $this->assertGreaterThan(0, $first);

        // A sin códigos y B con códigos: A recibe el primero de B.
        $empty = $this->make_article('Correa sin códigos');
        $holder = $this->make_article('Correa con códigos');
        $this->add_code($holder->id, 'HOLDER-1');
        $this->add_code($holder->id, 'HOLDER-2');
        $this->postJson("/api/article/{$empty->id}/equivalents", ['article_id' => $holder->id])->assertOk();
        $this->assertSame(['holder1'], $this->normalized_codes($empty->id));
        $this->assertSame(['holder1', 'holder2'], $this->normalized_codes($holder->id));
    }

    /**
     * Desvincular borra de B los códigos de A y conserva los de A (los manuales no se tocan); B queda sin
     * ese código y ya no es equivalente.
     *
     * @return void
     */
    public function test_desvincular_borra_de_b_los_codigos_de_a_y_conserva_los_manuales_de_a(): void
    {
        $a = $this->make_article('Bomba A');
        $b = $this->make_article('Bomba B');
        $this->add_code($a->id, '5U0 413 031');
        $this->add_code($b->id, '5U0413031');
        $this->add_code($b->id, 'PROPIO-B');

        $this->deleteJson("/api/article/{$a->id}/equivalents/{$b->id}")->assertOk();

        $this->assertSame(['5u0413031'], $this->normalized_codes($a->id));
        $this->assertSame(['propiob'], $this->normalized_codes($b->id));
        $this->assertSame([], $this->equivalent_ids($a->id));
    }

    /**
     * Vincular un artículo consigo mismo es 422; con uno de otro comercio, o inexistente, 404; y el artículo de
     * la URL de otro comercio también es 404.
     *
     * @return void
     */
    public function test_vincular_valida_el_otro_articulo_y_el_dueno(): void
    {
        $a = $this->make_article('Resorte A');
        $other_owner = $this->make_other_owner();
        $foreign = $this->make_article('Resorte ajeno', ['user_id' => $other_owner->id]);

        $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => $a->id])->assertStatus(422);
        $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => $foreign->id])->assertNotFound();
        $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => 987654321])->assertNotFound();
        $this->getJson("/api/article/{$foreign->id}/equivalences")->assertNotFound();
        $this->postJson("/api/article/{$foreign->id}/reference-codes", ['code' => 'AJENO-1'])->assertNotFound();
        $this->assertSame(0, DB::table('article_reference_codes')->count());
    }

    /**
     * Alta de códigos: se guarda como lo cargaron (sin espacios de más), responde 201 con el detalle, rechaza
     * vacío, largo y duplicado (aunque difiera en espacios, guiones o mayúsculas) con 422, y tope de 50 por artículo.
     *
     * @return void
     */
    public function test_alta_de_codigos_valida_y_limita(): void
    {
        $a = $this->make_article('Rotula A');

        $created = $this->postJson("/api/article/{$a->id}/reference-codes", ['code' => '  5U0   413 031 '])->assertCreated();
        $created->assertJsonPath('reference_codes.0.code', '5U0 413 031');
        $created->assertJsonPath('reference_codes.0.source', 'manual');
        $this->assertSame('5u0413031', DB::table('article_reference_codes')->where('article_id', $a->id)->value('normalized_code'));

        $this->postJson("/api/article/{$a->id}/reference-codes", ['code' => ''])->assertStatus(422);
        $this->postJson("/api/article/{$a->id}/reference-codes", ['code' => ' - - '])->assertStatus(422);
        $this->postJson("/api/article/{$a->id}/reference-codes", ['code' => str_repeat('A', 81)])->assertStatus(422);
        $duplicate = $this->postJson("/api/article/{$a->id}/reference-codes", ['code' => '5u0-413-031'])->assertStatus(422);
        $this->assertStringContainsString('El artículo ya tiene ese código', json_encode($duplicate->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, DB::table('article_reference_codes')->where('article_id', $a->id)->count());

        // Hasta 50 códigos por artículo.
        for ($position = 2; $position <= 50; $position++) {
            $this->add_code($a->id, 'CODIGO-' . $position);
        }
        $this->assertSame(50, DB::table('article_reference_codes')->where('article_id', $a->id)->count());
        $this->postJson("/api/article/{$a->id}/reference-codes", ['code' => 'CODIGO-51'])->assertStatus(422);
        $this->assertSame(50, DB::table('article_reference_codes')->where('article_id', $a->id)->count());
    }

    /**
     * Quitar un código lo borra y responde con el detalle actualizado; un código de otro artículo es 404.
     *
     * @return void
     */
    public function test_quitar_un_codigo(): void
    {
        $a = $this->make_article('Disco A');
        $b = $this->make_article('Disco B');
        $keep = $this->add_code($a->id, 'GUARDAR-1');
        $drop = $this->add_code($a->id, 'QUITAR-2');
        $other = $this->add_code($b->id, 'DE-B');

        $this->deleteJson("/api/article/{$a->id}/reference-codes/{$other}")->assertNotFound();
        $this->assertSame(1, DB::table('article_reference_codes')->where('id', $other)->count());

        $response = $this->deleteJson("/api/article/{$a->id}/reference-codes/{$drop}")->assertOk();
        $this->assertSame([$keep], array_map('intval', array_column($response->json('reference_codes'), 'id')));
        $this->assertSame(['guardar1'], $this->normalized_codes($a->id));
    }

    /**
     * Desvincular desde el artículo que RECIBIÓ la copia (B) no puede borrar el código original manual de A:
     * se borra la copia `link` de B, A conserva su código y ya no son equivalentes.
     *
     * @return void
     */
    public function test_desvincular_desde_el_que_recibio_la_copia_conserva_el_codigo_manual_del_otro(): void
    {
        $a = $this->make_article('Embrague A');
        $b = $this->make_article('Embrague B');
        $this->add_code($a->id, '5U0 413 031');
        $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => $b->id])->assertOk();
        $this->assertSame(['5u0413031'], $this->normalized_codes($b->id));

        $this->deleteJson("/api/article/{$b->id}/equivalents/{$a->id}")->assertOk();

        $this->assertSame(['5u0413031'], $this->normalized_codes($a->id));
        $this->assertSame('manual', DB::table('article_reference_codes')->where('article_id', $a->id)->value('source'));
        $this->assertSame([], $this->normalized_codes($b->id));
        $this->assertSame([], $this->equivalent_ids($a->id));
        $this->assertSame([], $this->equivalent_ids($b->id));
    }

    /**
     * Mismo escenario desvinculando desde A (el dueño del código original): se borra la copia `link` de B y A
     * conserva el suyo.
     *
     * @return void
     */
    public function test_desvincular_desde_el_dueno_del_codigo_borra_la_copia_del_otro(): void
    {
        $a = $this->make_article('Embrague A');
        $b = $this->make_article('Embrague B');
        $this->add_code($a->id, '5U0 413 031');
        $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => $b->id])->assertOk();

        $this->deleteJson("/api/article/{$a->id}/equivalents/{$b->id}")->assertOk();

        $this->assertSame(['5u0413031'], $this->normalized_codes($a->id));
        $this->assertSame('manual', DB::table('article_reference_codes')->where('article_id', $a->id)->value('source'));
        $this->assertSame([], $this->normalized_codes($b->id));
        $this->assertSame([], $this->equivalent_ids($a->id));
    }

    /**
     * CA1 (misión equivalencias-columnas-ver) — cada equivalente trae la clave `article` con el modelo completo
     * (el mismo que devuelve `withAll`: id, nombre, precios, marca) y conserva intactas las claves viejas.
     *
     * @return void
     */
    public function test_cada_equivalente_trae_el_articulo_completo_y_conserva_las_claves_viejas(): void
    {
        $monroe = $this->make_article_brand('Monroe');
        $corven = $this->make_article_brand('Corven');
        $a = $this->make_article('Amortiguador Monroe', ['brand_id' => $monroe, 'provider_code' => 'MON-1']);
        $b = $this->make_article('Amortiguador Corven', ['brand_id' => $corven, 'provider_code' => 'COR-9', 'final_price' => 150.5, 'stock' => 7]);
        $c = $this->make_article('Amortiguador Gabriel', ['provider_code' => 'GAB-3', 'final_price' => 90, 'stock' => 2]);
        $this->add_code($a->id, '5U0 413 031');
        $this->add_code($b->id, '5U0413031');
        $this->add_code($c->id, '5u0-413-031');

        $equivalents = $this->equivalences($a->id)['equivalents'];

        $this->assertCount(2, $equivalents);
        // Orden actual (por nombre): Corven antes que Gabriel.
        $this->assertSame([$b->id, $c->id], array_map('intval', array_column($equivalents, 'article_id')));

        foreach ($equivalents as $equivalent) {
            // Claves viejas intactas.
            foreach (['article_id', 'name', 'brand', 'provider_code', 'final_price', 'stock', 'shared_codes'] as $old_key) {
                $this->assertArrayHasKey($old_key, $equivalent);
            }
            // Clave nueva con el modelo completo.
            $this->assertArrayHasKey('article', $equivalent);
            $this->assertIsArray($equivalent['article']);
            $this->assertSame((int) $equivalent['article_id'], (int) $equivalent['article']['id']);
            $this->assertSame($equivalent['name'], $equivalent['article']['name']);
            $this->assertSame($equivalent['provider_code'], $equivalent['article']['provider_code']);
            $this->assertEquals($equivalent['final_price'], $equivalent['article']['final_price']);
            // Relaciones del withAll: la marca viene como objeto y el modelo trae user_id del dueño.
            $this->assertArrayHasKey('brand', $equivalent['article']);
            $this->assertSame($this->owner_id(), (int) $equivalent['article']['user_id']);
        }

        $this->assertSame('Corven', $equivalents[0]['article']['brand']['name']);
        $this->assertNull($equivalents[1]['article']['brand']);
    }

    /**
     * CA2 (misión equivalencias-columnas-ver) — `article` nunca trae artículos de otro dueño ni borrados: el
     * detalle sólo lista al equivalente válido, con su modelo, y nada de lo ajeno se filtra en la respuesta.
     *
     * @return void
     */
    public function test_el_articulo_embebido_no_incluye_otro_dueno_ni_borrados(): void
    {
        $a = $this->make_article('Filtro de aceite A');
        $valid = $this->make_article('Filtro de aceite válido');
        $deleted = $this->make_article('Filtro de aceite BORRADO');
        $other_owner = $this->make_other_owner();
        $foreign = $this->make_article('Filtro de aceite AJENO', ['user_id' => $other_owner->id]);
        $this->add_code($a->id, 'FIL-100');
        $this->add_code($valid->id, 'fil 100');
        $this->add_code($deleted->id, 'FIL-100');
        $this->add_code($foreign->id, 'FIL-100', 'manual', $other_owner->id);
        $deleted->delete();

        $response = $this->getJson("/api/article/{$a->id}/equivalences")->assertOk();
        $equivalents = $response->json('equivalents');

        $this->assertCount(1, $equivalents);
        $this->assertSame($valid->id, (int) $equivalents[0]['article_id']);
        $this->assertArrayHasKey('article', $equivalents[0]);
        $this->assertSame($valid->id, (int) $equivalents[0]['article']['id']);
        $this->assertSame($this->owner_id(), (int) $equivalents[0]['article']['user_id']);

        $body = $response->getContent();
        $this->assertStringNotContainsString('BORRADO', $body);
        $this->assertStringNotContainsString('AJENO', $body);
    }
}
