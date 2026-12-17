<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\ArticleEquivalenceHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * VINCULAR ARTÍCULOS COMO EQUIVALENTES desde el asistente (extensión Autopartes), con una tarjeta que dice TODO lo que va a quedar equivalente (misión
 * asistente-diario-20261217, tanda B, unidad B5, problema W19).
 *
 * 🔴 EL CASO REAL. Un dueño de autopartes pidió «sumá estas fichas como equivalentes del MH214». Vincular se puede por la pantalla, pero el asistente no lo usó y
 * contestó que no sabía. La relación es por CÓDIGO COMPARTIDO: sumar un artículo a otro le da el PRIMER código de la base, y con eso queda equivalente a TODOS
 * los que ya tienen ese código, no sólo a la base. Por eso la tarjeta los nombra.
 *
 * 🔴 NUNCA SE VINCULA UN ARTÍCULO QUE LA PERSONA NO NOMBRÓ O NO ELIGIÓ. Cada texto se resuelve por su código exacto (de barras o de proveedor, normalizado) y
 * después por su nombre; un texto que encaja con más de un artículo (las dos fichas «AKX-35323») no se elige ni se vinculan todas por las suyas: se preguntan
 * TODAS juntas con su id. Un artículo que sólo nombra el código en su descripción no se ofrece como equivalente.
 *
 * ORDEN FIJO: si la base no tiene código, va primero el equivalente que sí tiene, para que todos compartan el MISMO código y no se invente un «EQ-» aparte.
 *
 * Se ejecuta por `ArticleEquivalenceHelper::link()` —el mismo de la pantalla— adentro de la transacción del ejecutor, con los artículos bloqueados en orden de id.
 * Siempre espera el sí (NUNCA_AUTO_CONFIRMABLES): cambia a qué artículo se le ofrece qué.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class PropuestaEquivalenciaIaHelper
{
    /** El permiso de la pantalla para vincular. */
    const PERMISO = 'article.update';

    /** Cuántos equivalentes admite una tarjeta. */
    const MAX_EQUIVALENTES = 20;

    /** Cuántos candidatos se ofrecen cuando un texto encaja con varios. */
    const TOPE_CANDIDATOS = 10;

    /** Cuántos de «los demás que también quedan equivalentes» se nombran en la tarjeta. */
    const TOPE_DE_LOS_DEMAS = 10;

    /**
     * Herramienta proponer_equivalencia.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  articulo o articulo_id (la base), equivalentes* (1 a 20, texto o id), reemplaza_a
     * @return array  Respuesta de la herramienta.
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input)
    {
        $guarda = self::guardas($contexto);

        if (!is_null($guarda)) {

            return $guarda;
        }

        $pedidos = EntradaDeCargaIa::valor($input, 'equivalentes');

        if (!is_array($pedidos) || !count($pedidos)) {

            return RespuestaDeCargaIa::faltan(['qué artículos se suman como equivalentes (el nombre, el código o el id de cada uno)']);
        }

        if (count($pedidos) > self::MAX_EQUIVALENTES) {

            return RespuestaDeCargaIa::error('Una tarjeta suma hasta ' . self::MAX_EQUIVALENTES . ' equivalentes. Armalo en partes.');
        }

        $faltan = [];
        $candidatos = [];

        // La base.
        // El id sólo entra por su propio campo (`articulo_id`): `articulo` es siempre un código o un nombre.
        $base_dicha = EntradaDeCargaIa::valor($input, 'articulo_id');
        $base_dicha = !EntradaDeCargaIa::vacio($base_dicha) && is_numeric($base_dicha) ? (int) $base_dicha : EntradaDeCargaIa::texto($input, 'articulo');

        $base = self::resolver($contexto, $base_dicha, 'el artículo al que se le suman los equivalentes');

        if (RespuestaDeCargaIa::es_negativa($base)) {

            if (empty($base['faltan'])) {

                return $base;
            }

            $faltan = array_merge($faltan, $base['faltan']);
            $candidatos = array_merge($candidatos, self::candidatos_de($base));
            $base = null;
        }

        // Los equivalentes: todos se leen aunque falle uno, y se pregunta todo junto.
        $elegidos = [];

        foreach (array_values($pedidos) as $pedido) {

            $uno = self::resolver($contexto, $pedido, 'el equivalente "' . (is_scalar($pedido) ? $pedido : '') . '"');

            if (RespuestaDeCargaIa::es_negativa($uno)) {

                if (empty($uno['faltan'])) {

                    return $uno;
                }

                $faltan = array_merge($faltan, $uno['faltan']);
                $candidatos = array_merge($candidatos, self::candidatos_de($uno));

                continue;
            }

            $elegidos[(int) $uno->id] = $uno;
        }

        if (count($faltan)) {

            return RespuestaDeCargaIa::faltan($faltan, count($candidatos) ? ['articulos' => $candidatos] : []);
        }

        if (isset($elegidos[(int) $base->id])) {

            return RespuestaDeCargaIa::error('No podés vincular un artículo consigo mismo: «' . $base->name . '» es la base.');
        }

        $dueno = (int) $contexto->owner_id;

        // Los que ya eran equivalentes a la base no se vuelven a vincular.
        $ya_eran_ids = ArticleEquivalenceHelper::equivalent_article_ids($dueno, (int) $base->id);
        $a_sumar = [];
        $ya_eran = [];

        foreach ($elegidos as $id => $articulo) {

            if (in_array($id, $ya_eran_ids, true)) {

                $ya_eran[] = $articulo;

            } else {

                $a_sumar[] = $articulo;
            }
        }

        if (!count($a_sumar)) {

            return RespuestaDeCargaIa::error('Todos esos artículos ya son equivalentes de «' . $base->name . '»: no hay nada que vincular.');
        }

        // Orden fijo: con la base sin código, primero el equivalente que sí tiene uno.
        $a_sumar = self::ordenar($dueno, $base, $a_sumar);

        $codigo = self::codigo_a_compartir($dueno, $base, $a_sumar);

        // Un artículo en el tope de códigos no puede recibir el de la base: se dice antes de armar la tarjeta.
        foreach ($a_sumar as $articulo) {

            if (self::cantidad_de_codigos($dueno, (int) $articulo->id) >= ArticleEquivalenceHelper::MAX_CODES) {

                return RespuestaDeCargaIa::error('«' . $articulo->name . '» ya tiene ' . ArticleEquivalenceHelper::MAX_CODES . ' códigos de referencia, el máximo: no admite más. No se vinculó nada.');
            }
        }

        $excluir = array_merge([(int) $base->id], array_keys($elegidos));
        $demas = self::los_demas_que_quedan_equivalentes($dueno, $codigo, $excluir);

        $filas = [
            ['etiqueta' => 'Artículo base', 'valor' => $base->name],
            ['etiqueta' => 'Se suman como equivalentes', 'valor' => implode('; ', array_map([self::class, 'nombre_con_id'], $a_sumar))],
        ];

        if (count($ya_eran)) {

            $filas[] = ['etiqueta' => 'Ya eran equivalentes', 'valor' => implode('; ', array_map([self::class, 'nombre_con_id'], $ya_eran))];
        }

        $filas[] = ['etiqueta' => 'Código que van a compartir', 'valor' => $codigo === '' ? 'Uno nuevo (EQ-…), porque ninguno tiene código' : $codigo];

        if (count($demas['lista'])) {

            $filas[] = [
                'etiqueta' => 'También quedan equivalentes',
                'valor'    => implode('; ', $demas['lista']) . ($demas['total'] > count($demas['lista']) ? ' y ' . ($demas['total'] - count($demas['lista'])) . ' más (' . $demas['total'] . ' en total)' : ''),
            ];
        }

        $ids = array_map(function ($articulo) {
            return (int) $articulo->id;
        }, $a_sumar);

        $orden = $ids;
        sort($ids);

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_EQUIVALENCIA,
            'equivalencia:' . (int) $base->id . ':' . substr(md5(implode(',', $ids)), 0, 16),
            [
                'base_id'      => (int) $base->id,
                'base'         => (string) $base->name,
                'equivalentes' => $orden,
                'codigo'       => $codigo,
                // TODOS los que quedan equivalentes (la tarjeta muestra hasta 10 y el total): al ejecutar se vuelve a calcular y tiene que dar exactamente esto.
                'excluir'      => array_map('intval', $excluir),
                'demas_ids'    => $demas['ids'],
            ],
            [
                'titulo'    => 'Equivalencias de ' . $base->name,
                'renglones' => $filas,
                'aviso'     => 'Sumar un artículo lo hace equivalente a TODOS los que ya comparten ese código, no sólo a la base.',
            ],
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        return AccionesIaHelper::respuesta_de_propuesta($creada, count($a_sumar) . ' equivalente' . (count($a_sumar) === 1 ? '' : 's') . ' para ' . $base->name . ($codigo === '' ? '' : ' · código ' . $codigo));
    }

    /**
     * Vincula los equivalentes de la tarjeta a la base, en el orden guardado. Corre adentro de la transacción de EjecutorAccionesIaHelper: un error de datos
     * (el tope de 50 códigos) revierte todo.
     *
     * 🔴 Se vuelve a verificar la extensión, el permiso y que TODOS los artículos sigan siendo del dueño; se bloquean en orden de id, como la pantalla.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageAction  $accion
     * @return array  resultado {texto, base_id, equivalentes}
     *
     * @throws AccionIaException  422 si ya no se puede hacer.
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion)
    {
        $guarda = self::guardas($contexto);

        if (!is_null($guarda)) {

            throw new AccionIaException(422, (string) $guarda['error']);
        }

        $datos = is_array($accion->datos) ? $accion->datos : [];
        $dueno = (int) $contexto->owner_id;

        $base_id = isset($datos['base_id']) ? (int) $datos['base_id'] : 0;
        $otros = isset($datos['equivalentes']) && is_array($datos['equivalentes']) ? array_map('intval', $datos['equivalentes']) : [];

        if ($base_id <= 0 || !count($otros)) {

            throw new AccionIaException(422, 'La tarjeta de equivalencias no tiene artículos. Pedímela de nuevo.');
        }

        $todos = array_values(array_unique(array_merge([$base_id], $otros)));
        $ordenados = $todos;
        sort($ordenados);

        $bloqueados = [];

        try {

            foreach ($ordenados as $id) {

                $bloqueados[$id] = VehicleCompatibilityHelper::owned_article((int) $id, $dueno, true);
            }

            // Con las filas bloqueadas se recalcula el código y el conjunto COMPLETO que va a quedar equivalente: tiene que ser exactamente lo que mostró la tarjeta.
            $en_orden = [];

            foreach ($otros as $id) {

                $en_orden[] = $bloqueados[$id];
            }

            $codigo = self::codigo_a_compartir($dueno, $bloqueados[$base_id], $en_orden);
            $demas = self::los_demas_que_quedan_equivalentes($dueno, $codigo, isset($datos['excluir']) && is_array($datos['excluir']) ? array_map('intval', $datos['excluir']) : $todos);

            $guardados = isset($datos['demas_ids']) && is_array($datos['demas_ids']) ? array_map('intval', $datos['demas_ids']) : [];
            sort($guardados);

            if ($codigo !== (isset($datos['codigo']) ? (string) $datos['codigo'] : '') || $demas['ids'] !== $guardados) {

                throw new AccionIaException(422, 'Desde que armé la tarjeta cambió lo que va a quedar equivalente (el código o los artículos que ya lo comparten). No se vinculó nada: pedime una tarjeta nueva.');
            }

            foreach ($otros as $id) {

                ArticleEquivalenceHelper::link($bloqueados[$base_id], $bloqueados[$id]);
            }

        } catch (ModelNotFoundException $e) {

            throw new AccionIaException(422, 'Alguno de los artículos ya no existe entre los tuyos. Pedímelo de nuevo.');

        } catch (InvalidArgumentException $e) {

            throw new AccionIaException(422, 'No se pudo vincular: ' . $e->getMessage() . ' No se vinculó nada.');
        }

        $nombres = [];

        foreach ($otros as $id) {

            $nombres[] = $bloqueados[$id]->name;
        }

        return [
            'texto'        => 'Dejé como equivalentes de «' . $bloqueados[$base_id]->name . '»: ' . implode(', ', $nombres) . '.',
            'base_id'      => $base_id,
            'equivalentes' => $otros,
        ];
    }

    // ------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Las guardas comunes de proponer y ejecutar: la extensión Autopartes del dueño y el permiso de editar artículos de la persona.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @return array|null  La respuesta de error, o null si puede seguir.
     */
    protected static function guardas(ContextoDeCargaIa $contexto)
    {
        if (!UserHelper::hasExtencion(VehicleCompatibilityHelper::EXTENSION, $contexto->owner)) {

            return RespuestaDeCargaIa::error('Este negocio no tiene la extensión Autopartes, así que no hay equivalencias entre artículos. Si la necesita, pedísela a soporte.');
        }

        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('equivalencias de artículos'));
        }

        return null;
    }

    /**
     * Un artículo del dueño a partir de un id EXPLÍCITO (un número, o un objeto con `id`) o de un texto: por código exacto propio (de barras o de proveedor,
     * normalizado) y después por nombre. Un texto —aunque sea numérico— se lee siempre como código o nombre, nunca como un id: si además es el id de otro
     * artículo, o si no encaja con nada pero sí con un id, se pregunta. Si el texto encaja con más de uno vuelve `faltan` con todos (nunca se elige uno), y un
     * número dicho que no figura entero en el nombre elegido (la medida) también se pregunta.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $dicho  Un id (int), un objeto {id} o un texto.
     * @param  string  $que  Qué se está buscando, para preguntar.
     * @return \App\Models\Article|array
     */
    protected static function resolver(ContextoDeCargaIa $contexto, $dicho, $que)
    {
        $dueno = (int) $contexto->owner_id;

        if (is_array($dicho) && isset($dicho['id']) && is_numeric($dicho['id'])) {

            $dicho = (int) $dicho['id'];
        }

        if (is_int($dicho)) {

            $articulo = Article::where('user_id', $dueno)->where('id', $dicho)->first(['id', 'name', 'bar_code', 'provider_code']);

            return is_null($articulo)
                ? RespuestaDeCargaIa::error('El artículo ' . $dicho . ' no existe entre tus artículos.')
                : $articulo;
        }

        $texto = trim((string) (is_scalar($dicho) ? $dicho : ''));

        if ($texto === '') {

            return RespuestaDeCargaIa::faltan(['cuál es ' . $que]);
        }

        // 1) Código exacto propio, normalizado (sin espacios ni guiones, sin mayúsculas).
        $normalizado = ArticleEquivalenceHelper::normalized($texto);

        $por_codigo = Article::where('user_id', $dueno)
            ->where('status', 'active')
            ->where(function ($sub) use ($normalizado) {
                foreach (['bar_code', 'provider_code'] as $columna) {
                    $sub->orWhereRaw("LOWER(REPLACE(REPLACE(`" . $columna . "`, ' ', ''), '-', '')) = ?", [$normalizado]);
                }
            })
            ->orderBy('id')
            ->limit(self::TOPE_CANDIDATOS + 1)
            ->get(['id', 'name', 'bar_code', 'provider_code']);

        $unico = null;
        $varios = collect();
        $motivo = '';

        if (count($por_codigo) === 1) {

            $unico = $por_codigo[0];

        } elseif (count($por_codigo) > 1) {

            $varios = $por_codigo;

        } else {

            // 2) Por nombre.
            $por_nombre = Article::where('user_id', $dueno)
                ->where('status', 'active')
                ->where(function ($sub) use ($texto) {
                    BusquedaPorPalabrasIaHelper::filtrar($sub, $texto, ['name']);
                });

            $por_nombre = BusquedaPorPalabrasIaHelper::ordenar_por_frase($por_nombre, $texto, ['name'])
                ->orderBy('name')
                ->limit(self::TOPE_CANDIDATOS + 1)
                ->get(['id', 'name', 'bar_code', 'provider_code']);

            $con_la_frase = BusquedaPorPalabrasIaHelper::por_frase($por_nombre, $texto, ['name']);

            if (count($por_nombre) === 1 && (count($con_la_frase) || BusquedaPorPalabrasIaHelper::es_seguro((string) $por_nombre[0]->name, $texto))) {

                // La medida dicha tiene que figurar entera en el nombre: «correa dentada 10» no es «CORREA DENTADA 1050».
                $no_figuran = MedidaDichaIaHelper::numeros_que_no_figuran($texto, [(string) $por_nombre[0]->name]);

                if (count($no_figuran)) {

                    $varios = $por_nombre;
                    $motivo = 'el número ' . implode(', ', $no_figuran) . ' que dijiste no figura como medida entera en "' . $por_nombre[0]->name . '": confirmá si es ése';

                } else {

                    $unico = $por_nombre[0];
                }

            } else {

                $varios = $por_nombre;
            }
        }

        // Un texto numérico que además es el id de otro artículo tiene dos lecturas: se pregunta, nunca se elige en silencio.
        if (ctype_digit($texto) && strlen($texto) <= 9 && (int) $texto > 0) {

            $por_id = Article::where('user_id', $dueno)->where('id', (int) $texto)->first(['id', 'name', 'bar_code', 'provider_code']);

            if (!is_null($por_id)) {

                if (!is_null($unico) && (int) $unico->id === (int) $por_id->id) {

                    return $unico;
                }

                $lecturas = !is_null($unico) ? collect([$unico]) : $varios;

                if (!$lecturas->contains('id', $por_id->id)) {

                    $lecturas = $lecturas->concat([$por_id]);
                }

                return self::pregunta_por_varios($que, $texto, $lecturas, '"' . $texto . '" puede ser un código, un nombre o el id de un artículo: no elijo por mi cuenta');
            }
        }

        if (!is_null($unico)) {

            return $unico;
        }

        if (!count($varios)) {

            return RespuestaDeCargaIa::faltan(['qué artículo es "' . $texto . '" (no encontré ninguno con ese código ni con ese nombre)']);
        }

        return self::pregunta_por_varios($que, $texto, $varios, $motivo);
    }

    /**
     * La respuesta `faltan` de un texto que encaja con varios artículos: todos, con su id, nombre y códigos.
     *
     * @param  string  $que
     * @param  string  $texto
     * @param  \Illuminate\Support\Collection  $articulos
     * @param  string  $motivo  Por qué se pregunta (si no, «hay N que encajan»).
     * @return array
     */
    protected static function pregunta_por_varios($que, $texto, $articulos, $motivo = '')
    {
        $opciones = [];

        foreach ($articulos->take(self::TOPE_CANDIDATOS) as $articulo) {

            $opciones[] = [
                'articulo_id'   => (int) $articulo->id,
                'nombre'        => (string) $articulo->name,
                'codigo_barras' => (string) $articulo->bar_code,
                'codigo_prov'   => (string) $articulo->provider_code,
            ];
        }

        return RespuestaDeCargaIa::faltan(['cuál de estos artículos es "' . $texto . '" (' . ($motivo !== '' ? $motivo : 'hay ' . count($opciones) . ' que encajan: no elijo uno por mi cuenta') . ')'], ['articulos' => $opciones]);
    }

    /**
     * Las opciones de artículos de una respuesta `faltan`.
     *
     * @param  array  $respuesta
     * @return array
     */
    protected static function candidatos_de(array $respuesta)
    {
        return is_array($respuesta['opciones']) && isset($respuesta['opciones']['articulos']) ? $respuesta['opciones']['articulos'] : [];
    }

    /**
     * Pone primero al equivalente que tiene código cuando la base no tiene ninguno (el resto conserva el orden en que se nombraron).
     *
     * @param  int  $dueno
     * @param  \App\Models\Article  $base
     * @param  array<int,\App\Models\Article>  $a_sumar
     * @return array<int,\App\Models\Article>
     */
    protected static function ordenar($dueno, Article $base, array $a_sumar)
    {
        if (self::cantidad_de_codigos($dueno, (int) $base->id) > 0) {

            return $a_sumar;
        }

        $con_codigo = [];
        $sin_codigo = [];

        foreach ($a_sumar as $articulo) {

            if (self::cantidad_de_codigos($dueno, (int) $articulo->id) > 0) {

                $con_codigo[] = $articulo;

            } else {

                $sin_codigo[] = $articulo;
            }
        }

        return array_merge($con_codigo, $sin_codigo);
    }

    /**
     * El código que van a compartir: el primero de la base o, si no tiene, el primero del primer equivalente que tenga. '' si ninguno tiene (se crea un EQ-).
     *
     * @param  int  $dueno
     * @param  \App\Models\Article  $base
     * @param  array<int,\App\Models\Article>  $a_sumar  Ya en el orden de vinculación.
     * @return string
     */
    protected static function codigo_a_compartir($dueno, Article $base, array $a_sumar)
    {
        foreach (array_merge([$base], $a_sumar) as $articulo) {

            $codigo = DB::table('article_reference_codes')->where('user_id', $dueno)->where('article_id', (int) $articulo->id)->orderBy('id')->value('code');

            if (!is_null($codigo)) {

                return (string) $codigo;
            }
        }

        return '';
    }

    /**
     * Los demás artículos que ya tienen ese código y por lo tanto también quedan equivalentes (hasta TOPE_DE_LOS_DEMAS, más el total).
     *
     * @param  int  $dueno
     * @param  string  $codigo
     * @param  array<int,int>  $excluir  La base y los que se suman.
     * @return array{lista: array<int,string>, total: int, ids: array<int,int>}  `ids` son TODOS (ordenados), no sólo los que muestra la tarjeta.
     */
    protected static function los_demas_que_quedan_equivalentes($dueno, $codigo, array $excluir)
    {
        if ($codigo === '') {

            return ['lista' => [], 'total' => 0, 'ids' => []];
        }

        $consulta = DB::table('article_reference_codes as c')
            ->join('articles as a', function ($join) {
                $join->on('a.id', '=', 'c.article_id')->on('a.user_id', '=', 'c.user_id');
            })
            ->whereNull('a.deleted_at')
            ->where('c.user_id', $dueno)
            ->where('c.normalized_code', ArticleEquivalenceHelper::normalized($codigo))
            ->whereNotIn('c.article_id', $excluir)
            ->groupBy('a.id', 'a.name');

        $total = (int) DB::table(DB::raw('(' . (clone $consulta)->select('a.id')->toSql() . ') as t'))->mergeBindings((clone $consulta)->select('a.id'))->count();

        $lista = [];

        foreach ((clone $consulta)->orderBy('a.id')->limit(self::TOPE_DE_LOS_DEMAS)->get(['a.id', 'a.name']) as $fila) {

            $lista[] = $fila->name . ' (' . $fila->id . ')';
        }

        // Todos los ids, ordenados: es lo que se compara al ejecutar.
        $ids = array_map('intval', (clone $consulta)->orderBy('a.id')->pluck('a.id')->all());

        return ['lista' => $lista, 'total' => $total, 'ids' => $ids];
    }

    /**
     * Cuántos códigos de referencia tiene un artículo.
     *
     * @param  int  $dueno
     * @param  int  $articulo_id
     * @return int
     */
    protected static function cantidad_de_codigos($dueno, $articulo_id)
    {
        return (int) DB::table('article_reference_codes')->where('user_id', $dueno)->where('article_id', $articulo_id)->count();
    }

    /**
     * «NOMBRE (id)» de un artículo, para la tarjeta.
     *
     * @param  \App\Models\Article  $articulo
     * @return string
     */
    public static function nombre_con_id($articulo)
    {
        return $articulo->name . ' (' . $articulo->id . ')';
    }
}
