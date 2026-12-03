<?php

namespace Tests\Feature\ApiDatos;

use Illuminate\Support\Facades\DB;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2) - CA8, CA9 y CA10: paginacion por cursor,
 * CSV igual al JSON (y sin inyeccion de formulas) y filtros de fecha con sus limites.
 *
 * Lo que protege este archivo: que recorrer un historial largo por `siguiente` devuelva TODO, sin repetir ni
 * saltear filas y sin partir una venta entre dos paginas; que `siguiente_url` nunca lleve la clave (la clave de
 * `?clave=` no puede quedar en los links que el cliente guarda); que el CSV sea el mismo dato que el JSON campo a
 * campo y que un texto que empieza con `=`, `+`, `-`, `@`, tab o CR salga neutralizado (inyeccion de formulas en
 * Excel) SIN tocar los numeros; que `hasta` incluya el dia completo; que una fecha mal escrita sea un 422 claro y
 * que el limite del JSON no se pueda pasar de 1000.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Paginacion_filtros_y_formatos_Test extends ApiDatosTestCase
{
    /**
     * Una URL absoluta (`siguiente_url`) a la ruta relativa que entiende el cliente de pruebas.
     *
     * @param string $url
     * @return string
     */
    protected function ruta_de($url)
    {
        $partes = parse_url($url);

        return ltrim($partes['path'], '/') . (isset($partes['query']) ? '?' . $partes['query'] : '');
    }

    /**
     * Siembra 250 ventas de UN renglon de articulo cada una para el dueño A y devuelve la clave de A.
     *
     * @return string
     */
    protected function sembrar_250_renglones()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas', 'ventas_renglones'])['clave'];

        $articulo = $this->nuevo_articulo($this->dueno_a, 'Articulo de volumen');

        $this->un_renglon_por_venta($this->ventas_en_lote($this->dueno_a, 250), $articulo);

        return $clave;
    }

    /**
     * CA8: 250 ventas de un renglon, `ventas_renglones?limite=100` -> paginas de 100, 100 y 50 siguiendo
     * `siguiente`; la tercera con `siguiente` null; la union son 250 `renglon_id` sin repetidos; y `siguiente_url`
     * no contiene la clave aunque la primera request la haya mandado por `?clave=`.
     *
     * @group api_datos
     * @test
     */
    public function test_250_renglones_en_3_paginas()
    {
        $clave = $this->sembrar_250_renglones();

        /* Pagina 1, con la clave por la URL (el camino de Google Sheets). */
        $p1 = $this->datos('ventas_renglones', ['limite' => 100, 'clave' => $clave]);

        $p1->assertStatus(200);
        $this->assertSame(100, $p1->json('cantidad'));
        $this->assertCount(100, $p1->json('filas'));
        $this->assertNotNull($p1->json('siguiente'), 'Faltan filas: hay cursor.');
        $this->assertNotEmpty($p1->json('siguiente_url'));

        foreach ([$p1->json('siguiente_url'), json_encode($p1->json())] as $texto) {
            $this->assertStringNotContainsString($clave, $texto, 'La clave no aparece ni en siguiente_url ni en ninguna parte de la respuesta.');
            $this->assertStringNotContainsString('clave=', $texto, 'siguiente_url no lleva el parametro clave.');
        }

        $this->assertStringContainsString('despues_de=' . $p1->json('siguiente'), $p1->json('siguiente_url'));
        $this->assertStringContainsString('limite=100', $p1->json('siguiente_url'), 'siguiente_url repite el limite.');

        /* Pagina 2: se sigue el link tal cual, con la clave por header (el link no la trae). */
        $this->sin_sesion();

        $p2 = $this->get($this->ruta_de($p1->json('siguiente_url')), ['Authorization' => 'Bearer ' . $clave]);

        $p2->assertStatus(200);
        $this->assertSame(100, $p2->json('cantidad'));
        $this->assertNotNull($p2->json('siguiente'));
        $this->assertStringNotContainsString($clave, $p2->json('siguiente_url'));

        /* Pagina 3: las 50 que quedan y sin cursor. */
        $this->sin_sesion();

        $p3 = $this->get($this->ruta_de($p2->json('siguiente_url')), ['Authorization' => 'Bearer ' . $clave]);

        $p3->assertStatus(200);
        $this->assertSame(50, $p3->json('cantidad'));
        $this->assertNull($p3->json('siguiente'), 'La ultima pagina no tiene cursor.');
        $this->assertTrue(is_null($p3->json('siguiente_url')) || $p3->json('siguiente_url') === '', 'La ultima pagina no tiene siguiente_url.');

        /* La union: 250 renglones distintos, ninguno repetido. */
        $ids = [];

        foreach ([$p1, $p2, $p3] as $pagina) {
            foreach ($pagina->json('filas') as $fila) {
                $ids[] = $fila['renglon_id'];
            }
        }

        $this->assertCount(250, $ids);
        $this->assertCount(250, array_unique($ids), 'Ningun renglon se repite entre paginas.');

        /* El mismo recorrido con la ayuda del test coincide. */
        $this->assertCount(250, $this->todas_las_filas('ventas_renglones', $clave, ['limite' => 100]));
    }

    /**
     * CA8 (borde): una venta nunca se parte entre dos paginas. La pagina se arma con documentos completos hasta que
     * sumar el siguiente pase el limite, y siempre lleva al menos uno: una venta de 30 renglones con `limite=25` sale
     * entera en la primera pagina y la venta chica en la segunda.
     *
     * @group api_datos
     * @test
     */
    public function test_una_venta_no_se_parte_entre_paginas()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas_renglones'])['clave'];

        $grande = $this->nueva_venta($this->dueno_a, '2026-10-01 08:00:00');
        $chica = $this->nueva_venta($this->dueno_a, '2026-10-01 09:00:00');

        for ($i = 1; $i <= 30; $i++) {
            $this->renglon_de_articulo($grande, $this->nuevo_articulo($this->dueno_a, 'Art grande ' . $i), 1, 10);
        }

        for ($i = 1; $i <= 5; $i++) {
            $this->renglon_de_articulo($chica, $this->nuevo_articulo($this->dueno_a, 'Art chico ' . $i), 1, 10);
        }

        $p1 = $this->datos('ventas_renglones', ['limite' => 25], $clave);

        $p1->assertStatus(200);
        $this->assertSame(30, $p1->json('cantidad'), 'La venta de 30 renglones sale entera aunque pase el limite (siempre al menos un documento).');
        $this->assertSame([(string) $grande], $this->valores_de($p1->json('filas'), 'venta_id'));
        $this->assertNotNull($p1->json('siguiente'));

        $p2 = $this->datos('ventas_renglones', ['limite' => 25, 'despues_de' => $p1->json('siguiente')], $clave);

        $p2->assertStatus(200);
        $this->assertSame(5, $p2->json('cantidad'));
        $this->assertSame([(string) $chica], $this->valores_de($p2->json('filas'), 'venta_id'));
        $this->assertNull($p2->json('siguiente'));

        /* Con un limite que alcanza para las dos juntas, salen en una sola pagina. */
        $junto = $this->datos('ventas_renglones', ['limite' => 100], $clave);

        $this->assertSame(35, $junto->json('cantidad'));
        $this->assertNull($junto->json('siguiente'));
    }

    /**
     * Un cursor que no es un entero >= 0 es un error del pedido (422 `parametro_invalido`), nunca un 500 ni
     * una consulta armada con el texto.
     *
     * @group api_datos
     * @test
     */
    public function test_cursor_invalido_422()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $this->ventas_en_lote($this->dueno_a, 2);

        foreach (['-1', 'abc', '1.5', '1 OR 1=1', "1; DROP TABLE sales", '1e3'] as $cursor) {
            $r = $this->datos('ventas', ['despues_de' => $cursor], $clave);

            $r->assertStatus(422);
            $this->assertSame('parametro_invalido', $r->json('code'), 'despues_de=' . $cursor);
        }

        $this->assertSame(2, DB::table('sales')->where('user_id', $this->dueno_a->id)->count(), 'Nada se rompio.');

        /* El cursor 0 es el principio. */
        $this->datos('ventas', ['despues_de' => 0], $clave)->assertStatus(200)->assertJsonPath('cantidad', 2);
    }

    /**
     * CA9: el CSV de esas 250 filas es el mismo dato que el JSON campo a campo; 251 lineas (encabezado + 250);
     * UTF-8 sin BOM; el encabezado son los nombres de columna del JSON; y si quedan filas despues del limite, el
     * header `X-Datos-Siguiente` trae el cursor.
     *
     * @group api_datos
     * @test
     */
    public function test_csv_igual_al_json()
    {
        $clave = $this->sembrar_250_renglones();

        $json = $this->datos('ventas_renglones', ['limite' => 1000], $clave);

        $json->assertStatus(200);
        $this->assertSame(250, $json->json('cantidad'));

        $csv = $this->datos('ventas_renglones', ['formato' => 'csv'], $clave);

        $csv->assertStatus(200);

        $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('utf-8', strtolower((string) $csv->headers->get('Content-Type')));

        $cuerpo = $this->cuerpo_de($csv);

        $this->assertStringStartsNotWith("\xEF\xBB\xBF", $cuerpo, 'UTF-8 sin BOM.');
        $this->assertSame(251, count($this->parsear_csv($cuerpo)), 'Encabezado + 250 filas.');

        $filas_csv = $this->parsear_csv($cuerpo);
        $encabezado = array_shift($filas_csv);

        $this->assertSame(array_column($json->json('columnas'), 'nombre'), $encabezado, 'El encabezado son los nombres de columna.');
        $this->assertSame(self::COLUMNAS['ventas_renglones'], $encabezado);

        foreach ($json->json('filas') as $indice => $fila_json) {
            $this->assertSame(count($encabezado), count($filas_csv[$indice]), 'La fila ' . $indice . ' tiene todas las columnas.');

            foreach ($encabezado as $posicion => $columna) {
                $this->assertCsvIgualAlJson($fila_json[$columna], $filas_csv[$indice][$posicion], 'fila ' . $indice . ' columna ' . $columna);
            }
        }

        /* Con un limite menor al total, el cursor viaja en el header y es el mismo que da el JSON. */
        $corto = $this->datos('ventas_renglones', ['formato' => 'csv', 'limite' => 100], $clave);

        $corto->assertStatus(200);
        $this->assertSame(101, count($this->parsear_csv($this->cuerpo_de($corto))), 'El CSV con limite=100 trae 100 filas.');

        $pagina_json = $this->datos('ventas_renglones', ['limite' => 100], $clave);

        $this->assertSame((string) $pagina_json->json('siguiente'), (string) $corto->headers->get('X-Datos-Siguiente'), 'X-Datos-Siguiente = el cursor del JSON.');

        /* Si entra todo, no hay cursor. */
        $this->assertNull($csv->headers->get('X-Datos-Siguiente'), 'Sin filas pendientes no hay X-Datos-Siguiente.');
    }

    /**
     * Compara un valor del JSON con su celda del CSV: null = vacio, numeros iguales al centavo, textos iguales salvo
     * la comilla simple que neutraliza una formula.
     *
     * @param mixed $valor_json
     * @param string $celda
     * @param string $contexto
     * @return void
     */
    protected function assertCsvIgualAlJson($valor_json, $celda, $contexto)
    {
        if (is_null($valor_json)) {
            $this->assertSame('', $celda, $contexto . ': null es una celda vacia.');

            return;
        }

        if (is_bool($valor_json)) {
            $this->assertSame($valor_json ? '1' : '0', $celda, $contexto);

            return;
        }

        if (is_int($valor_json) || is_float($valor_json)) {
            $this->assertTrue(is_numeric($celda), $contexto . ': el numero sale como numero (sin comillas ni texto): "' . $celda . '"');
            $this->assertEqualsWithDelta((float) $valor_json, (float) $celda, 0.0051, $contexto);

            return;
        }

        $texto = (string) $valor_json;

        if ($texto !== '' && strpos("=+-@\t\r", $texto[0]) !== false) {
            $this->assertSame("'" . $texto, $celda, $contexto . ': un texto que empieza con = + - @ tab o CR sale con una comilla delante.');

            return;
        }

        $this->assertSame($texto, $celda, $contexto);
    }

    /**
     * CA9 (seguridad): inyeccion de formulas. Un cliente llamado `=HYPERLINK("x")` sale como `'=HYPERLINK("x")` en el
     * CSV (y sin cambios en el JSON); lo mismo para `+`, `-`, `@`, tab y CR; un numero negativo (-50.00) sale
     * `-50.00` sin comilla; un nombre comun no se toca; y las comas, comillas y la letra `ñ` del RFC 4180 vuelven
     * intactas.
     *
     * @group api_datos
     * @test
     */
    public function test_csv_sin_inyeccion_de_formulas()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $nombres = [
            '=HYPERLINK("x")',
            '+cmd|calc',
            '-2+3',
            '@SUM(1+1)',
            "\tcon tab",
            "\rcon retorno",
            'Normal SA',
            'Pérez, "Juan" Ñandú',
            'Con = en el medio',
        ];

        $venta_por_nombre = [];

        foreach ($nombres as $i => $nombre) {
            $cliente = $this->nuevo_cliente($this->dueno_a, $nombre);
            $venta_por_nombre[$nombre] = $this->nueva_venta($this->dueno_a, '2026-10-0' . ($i + 1) . ' 10:00:00', ['client_id' => $cliente, 'total' => 100 + $i]);
        }

        /* Un total negativo: sale como numero, sin comilla. */
        $negativa = $this->nueva_venta($this->dueno_a, '2026-10-20 10:00:00', ['total' => -50, 'sub_total' => -50, 'client_id' => $this->nuevo_cliente($this->dueno_a, 'Con devolucion')]);

        $json = $this->datos('ventas', [], $clave)->assertStatus(200);

        $cliente_en_json = [];

        foreach ($json->json('filas') as $fila) {
            $cliente_en_json[(int) $fila['venta_id']] = $fila['cliente'];
        }

        /* En el JSON el nombre queda tal cual. */
        foreach ($venta_por_nombre as $nombre => $venta_id) {
            $this->assertSame($nombre, $cliente_en_json[$venta_id], 'El JSON no se toca.');
        }

        $csv = $this->datos('ventas', ['formato' => 'csv'], $clave);

        $csv->assertStatus(200);

        /* El cuerpo en streaming se lee UNA sola vez (una segunda lectura devolveria vacio). */
        $cuerpo_csv = $this->cuerpo_de($csv);

        $filas = $this->parsear_csv($cuerpo_csv);
        $encabezado = array_shift($filas);

        $columna_cliente = array_search('cliente', $encabezado, true);
        $columna_venta = array_search('venta_id', $encabezado, true);
        $columna_total = array_search('total', $encabezado, true);

        $this->assertNotFalse($columna_cliente);

        $celdas = [];
        $totales = [];

        foreach ($filas as $fila) {
            $celdas[(int) $fila[$columna_venta]] = $fila[$columna_cliente];
            $totales[(int) $fila[$columna_venta]] = $fila[$columna_total];
        }

        foreach ($venta_por_nombre as $nombre => $venta_id) {
            $esperado = strpos("=+-@\t\r", $nombre[0]) !== false ? "'" . $nombre : $nombre;

            $this->assertSame($esperado, $celdas[$venta_id], 'CSV de "' . addcslashes($nombre, "\t\r") . '".');
        }

        $this->assertSame('\'=HYPERLINK("x")', $celdas[$venta_por_nombre['=HYPERLINK("x")']], 'El caso del plan, literal.');
        $this->assertSame('-50.00', $totales[$negativa], 'Un numero negativo sale -50.00 sin comilla.');
        $this->assertSame('Con devolucion', $celdas[$negativa], 'Un nombre comun no se toca.');

        /* Y en la linea cruda, la celda con comillas esta escapada como pide RFC 4180. */
        $this->assertStringContainsString('"Pérez, ""Juan"" Ñandú"', $cuerpo_csv, 'Comas y comillas: RFC 4180.');
    }

    /**
     * CA10: filtros de fecha. Ventas el 01/11, 15/11 y 01/12 de 2026: `desde=2026-11-01&hasta=2026-11-30` da 2.
     * `hasta` incluye el dia COMPLETO (hasta las 23:59:59) y deja afuera las 00:00:00 del dia siguiente.
     *
     * @group api_datos
     * @test
     */
    public function test_filtro_de_fechas_inclusivo_y_dia_completo()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $uno = $this->nueva_venta($this->dueno_a, '2026-11-01 00:00:00');
        $quince = $this->nueva_venta($this->dueno_a, '2026-11-15 12:00:00');
        $diciembre = $this->nueva_venta($this->dueno_a, '2026-12-01 00:00:00');

        $r = $this->datos('ventas', ['desde' => '2026-11-01', 'hasta' => '2026-11-30'], $clave);

        $r->assertStatus(200);
        $this->assertSame(2, $r->json('cantidad'));
        $this->assertEqualsCanonicalizing([(string) $uno, (string) $quince], $this->valores_de($r->json('filas'), 'venta_id'));
        $this->assertSame('fecha', $r->json('filtro_fecha'), 'El JSON dice por que columna se filtro.');

        /* Solo desde / solo hasta. */
        $this->assertSame(2, $this->datos('ventas', ['desde' => '2026-11-15'], $clave)->json('cantidad'));
        $this->assertSame(2, $this->datos('ventas', ['hasta' => '2026-11-15'], $clave)->json('cantidad'));

        /* Un dia suelto, de punta a punta. */
        $this->assertSame(1, $this->datos('ventas', ['desde' => '2026-12-01', 'hasta' => '2026-12-01'], $clave)->json('cantidad'));

        /* El ultimo segundo del dia 30 entra; las 00:00:00 del 1/12 no. */
        $ultimo = $this->nueva_venta($this->dueno_a, '2026-11-30 23:59:59');

        $r = $this->datos('ventas', ['desde' => '2026-11-30', 'hasta' => '2026-11-30'], $clave);

        $this->assertSame([(string) $ultimo], $this->valores_de($r->json('filas'), 'venta_id'), 'hasta incluye el dia completo y no se pasa al dia siguiente.');

        /* El filtro tambien viaja en siguiente_url. */
        $this->ventas_en_lote($this->dueno_a, 3, '2026-11-20 10:00:00');

        $r = $this->datos('ventas', ['desde' => '2026-11-20', 'hasta' => '2026-11-20', 'limite' => 2], $clave);

        $this->assertSame(2, $r->json('cantidad'));
        $this->assertStringContainsString('desde=2026-11-20', $r->json('siguiente_url'));
        $this->assertStringContainsString('hasta=2026-11-20', $r->json('siguiente_url'));
    }

    /**
     * CA10: fechas mal escritas o invertidas son un 422 claro (nunca un 500 ni un resultado silencioso); y los
     * datasets sin fecha (`stock`, `saldos`) ignoran `desde` y `hasta` y lo dicen con `filtro_fecha` null.
     *
     * @group api_datos
     * @test
     */
    public function test_fechas_invalidas_422_y_datasets_sin_fecha()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas', 'stock', 'saldos'])['clave'];

        $this->ventas_en_lote($this->dueno_a, 2);

        foreach ([['desde' => '2026-13-01'], ['hasta' => '2026-13-01'], ['desde' => 'ayer'], ['desde' => '2026-02-30'], ['desde' => '01/11/2026'], ['hasta' => '2026-11-1']] as $query) {
            $r = $this->datos('ventas', $query, $clave);

            $r->assertStatus(422);
            $this->assertSame('parametro_invalido', $r->json('code'), json_encode($query));
            $this->assertStringContainsString('AAAA-MM-DD', $this->texto_de_error($r), json_encode($query));
        }

        $r = $this->datos('ventas', ['desde' => '2026-13-01'], $clave);

        $this->assertStringContainsString("La fecha 'desde' tiene que tener el formato AAAA-MM-DD", $this->texto_de_error($r));

        $r = $this->datos('ventas', ['hasta' => '2026-99-01'], $clave);

        $this->assertStringContainsString("La fecha 'hasta' tiene que tener el formato AAAA-MM-DD", $this->texto_de_error($r));

        /* desde > hasta. */
        $r = $this->datos('ventas', ['desde' => '2026-12-01', 'hasta' => '2026-11-01'], $clave);

        $r->assertStatus(422);
        $this->assertSame('parametro_invalido', $r->json('code'));
        $this->assertStringContainsString("'desde' no puede ser posterior a 'hasta'", $this->texto_de_error($r));

        /* Un dia igual en los dos extremos no es "posterior". */
        $this->datos('ventas', ['desde' => '2026-11-01', 'hasta' => '2026-11-01'], $clave)->assertStatus(200);

        /* Datasets sin fecha: se ignoran los filtros y se dice. */
        $this->nuevo_articulo($this->dueno_a, 'Con stock', ['stock' => 3]);

        $sin_filtro = $this->datos('stock', [], $clave);
        $con_filtro = $this->datos('stock', ['desde' => '2099-01-01', 'hasta' => '2099-01-02'], $clave);

        $sin_filtro->assertStatus(200);
        $con_filtro->assertStatus(200);

        $this->assertNull($con_filtro->json('filtro_fecha'), 'stock no tiene columna de fecha.');
        $this->assertNull($sin_filtro->json('filtro_fecha'));
        $this->assertSame($sin_filtro->json('cantidad'), $con_filtro->json('cantidad'), 'El filtro de fechas se ignora en stock.');

        $this->assertNull($this->datos('saldos', ['desde' => '2099-01-01'], $clave)->assertStatus(200)->json('filtro_fecha'));
    }

    /**
     * CA10: el limite del JSON se recorta a 1000 (`limite=5000` -> `cantidad` <= 1000), el default es 500 y un
     * limite menor se respeta.
     *
     * @group api_datos
     * @test
     */
    public function test_limites_del_json()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $this->ventas_en_lote($this->dueno_a, 1100);

        $grande = $this->datos('ventas', ['limite' => 5000], $clave);

        $grande->assertStatus(200);
        $this->assertLessThanOrEqual(1000, $grande->json('cantidad'), 'El JSON se recorta a 1000.');
        $this->assertSame(1000, $grande->json('cantidad'), 'Hay 1100: la pagina trae el maximo.');
        $this->assertNotNull($grande->json('siguiente'));

        $por_defecto = $this->datos('ventas', [], $clave);

        $this->assertSame(500, $por_defecto->json('cantidad'), 'El default del JSON es 500.');

        $this->assertSame(7, $this->datos('ventas', ['limite' => 7], $clave)->json('cantidad'));

        /* Recorrido completo con el maximo: 1100 filas sin repetir. */
        $todas = $this->todas_las_filas('ventas', $clave, ['limite' => 5000]);

        $this->assertCount(1100, $todas);
        $this->assertCount(1100, $this->valores_de($todas, 'venta_id'));
    }
}
