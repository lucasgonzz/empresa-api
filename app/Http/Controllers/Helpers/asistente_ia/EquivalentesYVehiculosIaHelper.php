<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\ArticleEquivalenceHelper;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Http\Controllers\Helpers\VehicleFitmentHelper;
use App\Models\Article;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * EQUIVALENTES, DESCRIPCIÓN COMPLETA Y VEHÍCULOS PARA EL ASISTENTE (misión asistente-diario-20261216, T3, S2 y S3).
 *
 * 🔴 Servian Repuestos (conversaciones 22 y 24, 15/12/2026): «Necesito encontrar mh214 y su equivalente» → «No tengo un equivalente asociado en
 * el sistema» (y no leyó la descripción del otro artículo); «busca por vehiculos compatibles?» → «No hay búsqueda por vehículos compatibles».
 * Los códigos de referencia, las equivalencias y la compatibilidad por vehículo (Autopartes) existían; ninguna herramienta los consultaba.
 *
 * Herramienta de LECTURA (`article.index`) con dos entradas: por artículo (precio, stock, descripción completa, códigos, equivalentes,
 * «sirve para» y `lo_mencionan`: quién nombra el código en su descripción, que NO es un equivalente) y por vehículo (los artículos de un
 * modelo, con año o en todos). Reutiliza VehicleFitmentHelper y ArticleEquivalenceHelper, siempre acotada al dueño. Distingue «el negocio no
 * tiene Autopartes» de «la tiene pero no cargó datos»: nunca dice «el sistema no lo tiene».
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class EquivalentesYVehiculosIaHelper
{
    /** Permiso de editar artículos: el que exige vincular dos artículos. */
    const PERMISO_DE_VINCULAR = 'article.update';

    /** Topes: artículos de la entrada por artículo / por vehículo, largo de la descripción (y de la de cada mencionado), menciones y equivalentes. */
    const TOPE_DE_ARTICULOS = 5;

    const TOPE_POR_VEHICULO = 30;

    const LARGO_DE_LA_DESCRIPCION = 1500;

    const LARGO_DE_LA_DESCRIPCION_DEL_MENCIONADO = 500;

    const TOPE_DE_MENCIONES = 10;

    const TOPE_DE_EQUIVALENTES = 20;

    /** Largo mínimo de un código (con al menos un número) para buscar quién lo menciona: evita que «ZX9» o «ABCDEF» traigan medio catálogo. */
    const LARGO_MINIMO_PARA_MENCIONES = 4;

    /**
     * La herramienta consultar_equivalentes_y_vehiculos.
     *
     * @param  int  $owner_id  El dueño del negocio: todo se acota a él.
     * @param  array  $input  articulo|articulo_id, modelo, marca, anio, version, busqueda, con_stock
     * @param  \App\Models\User|null  $persona  Quien pregunta (para ofrecer vincular sólo a quien puede editar artículos).
     * @return array
     */
    public static function consultar(int $owner_id, array $input, $persona = null): array
    {
        $owner = User::find($owner_id);

        $con_extension = PermisosIaHelper::tiene_extencion($owner, VehicleCompatibilityHelper::EXTENSION);

        if (trim((string) ($input['modelo'] ?? '')) !== '') {
            return self::por_vehiculo($owner_id, $input, $con_extension);
        }

        $texto = trim((string) ($input['articulo'] ?? ''));

        $articulo_id = isset($input['articulo_id']) && is_numeric($input['articulo_id']) ? (int) $input['articulo_id'] : 0;

        if ($texto === '' && $articulo_id <= 0) {
            return RespuestaDeCargaIa::faltan(['el artículo (su nombre o código) o el modelo del vehículo que buscás']);
        }

        return self::por_articulo($owner_id, $texto, $articulo_id, $con_extension, PermisosIaHelper::puede($persona, self::PERMISO_DE_VINCULAR));
    }

    // =====================================================================================
    // Por artículo
    // =====================================================================================

    /**
     * La entrada por artículo: hasta TOPE_DE_ARTICULOS que coinciden, cada uno con todo lo que sabe el sistema.
     *
     * @param  int  $owner_id
     * @param  string  $texto
     * @param  int  $articulo_id
     * @param  bool  $con_extension
     * @param  bool  $puede_vincular
     * @return array
     */
    protected static function por_articulo(int $owner_id, string $texto, int $articulo_id, bool $con_extension, bool $puede_vincular): array
    {
        $encontrados = self::articulos_que_coinciden($owner_id, $texto, $articulo_id);

        if (!count($encontrados)) {
            return RespuestaDeCargaIa::error('No encontré ningún artículo de este negocio con «' . $texto . '». Probá con el código tal como está en la ficha o con parte del nombre.');
        }

        $hay_mas = count($encontrados) > self::TOPE_DE_ARTICULOS;

        $filas = [];

        foreach (array_slice($encontrados, 0, self::TOPE_DE_ARTICULOS) as $articulo) {
            $filas[] = self::ficha_del_articulo($owner_id, $articulo, $con_extension, $puede_vincular);
        }

        $respuesta = [
            'ok'                   => true,
            'modo'                 => 'articulo',
            'extension_autopartes' => $con_extension,
            'hay_mas'              => $hay_mas,
            'articulos'            => $filas,
        ];

        if (!$con_extension) {
            $respuesta['autopartes'] = self::TEXTO_SIN_LA_EXTENSION;
        }

        return $respuesta;
    }

    /** Lo que se dice cuando el negocio no tiene la extensión: existe, no está activada, y se pide a soporte. */
    const TEXTO_SIN_LA_EXTENSION = 'El sistema tiene equivalentes y compatibilidad por vehículo con la extensión Autopartes, pero este negocio no lo tiene activado: ofrecé pedirlo a soporte. La descripción y los artículos que nombran el código sí se leen igual.';

    /**
     * Los artículos activos del negocio que coinciden con lo que dijo la persona: primero los de CÓDIGO exacto propio (de barras o de
     * proveedor), después los de código de referencia, siempre sin espacios ni guiones (para que «mh214» no traiga a «Mhale»); si no
     * hay, por nombre.
     *
     * @param  int  $owner_id
     * @param  string  $texto
     * @param  int  $articulo_id
     * @return array<int, \App\Models\Article>  Hasta TOPE_DE_ARTICULOS + 1 (el de más sirve para saber si hay más).
     */
    protected static function articulos_que_coinciden(int $owner_id, string $texto, int $articulo_id): array
    {
        $columnas = ['id', 'name', 'bar_code', 'provider_code', 'price', 'final_price', 'stock'];

        if ($articulo_id > 0) {
            $articulo = Article::where('user_id', $owner_id)->where('id', $articulo_id)->first($columnas);

            return is_null($articulo) ? [] : [$articulo];
        }

        $normalizado = ArticleEquivalenceHelper::normalized($texto);

        // Primero el código del propio artículo (de barras o de proveedor); después el código de referencia compartido; recién después el nombre.
        $por_codigo = Article::query()->where('user_id', $owner_id)->where('status', 'active')
            ->where(function ($sub) use ($texto, $normalizado) {
                $sub->where('bar_code', $texto)->orWhere('provider_code', $texto);

                if ($normalizado !== '') {
                    $sub->orWhereRaw("LOWER(REPLACE(REPLACE(provider_code, ' ', ''), '-', '')) = ?", [$normalizado])
                        ->orWhereRaw("LOWER(REPLACE(REPLACE(bar_code, ' ', ''), '-', '')) = ?", [$normalizado]);
                }
            })
            ->orderBy('name')->orderBy('id')->limit(self::TOPE_DE_ARTICULOS + 1)->get($columnas);

        if (!count($por_codigo) && $normalizado !== '') {
            $por_codigo = Article::query()->where('user_id', $owner_id)->where('status', 'active')
                ->whereExists(function ($codigos) use ($normalizado, $owner_id) {
                    $codigos->selectRaw('1')->from('article_reference_codes as r')
                        ->whereColumn('r.article_id', 'articles.id')
                        ->where('r.user_id', $owner_id)->where('r.normalized_code', $normalizado);
                })
                ->orderBy('name')->orderBy('id')->limit(self::TOPE_DE_ARTICULOS + 1)->get($columnas);
        }

        if (count($por_codigo)) {
            return $por_codigo->all();
        }

        $consulta = Article::query()->where('user_id', $owner_id)->where('status', 'active');

        BusquedaPorPalabrasIaHelper::filtrar($consulta, $texto, ['name', 'bar_code', 'provider_code']);

        return $consulta->orderBy('name')->orderBy('id')->limit(self::TOPE_DE_ARTICULOS + 1)->get($columnas)->all();
    }

    /**
     * Todo lo que el sistema sabe de un artículo, para contestar sin ofrecer «leerlo después».
     *
     * @param  int  $owner_id
     * @param  \App\Models\Article  $articulo
     * @param  bool  $con_extension
     * @param  bool  $puede_vincular
     * @return array
     */
    protected static function ficha_del_articulo(int $owner_id, Article $articulo, bool $con_extension, bool $puede_vincular): array
    {
        list($descripcion, $recortada) = self::descripcion_de((int) $articulo->id, self::LARGO_DE_LA_DESCRIPCION);

        $codigos = [];
        $equivalentes = [];
        $sirve_para = [];

        if ($con_extension) {
            $codigos = DB::table('article_reference_codes')->where('user_id', $owner_id)->where('article_id', $articulo->id)
                ->orderBy('id')->limit(ArticleEquivalenceHelper::MAX_CODES)->pluck('code')->all();

            $equivalentes = self::equivalentes_de($owner_id, (int) $articulo->id);

            foreach (array_slice(VehicleFitmentHelper::article_fitments($owner_id, (int) $articulo->id), 0, self::TOPE_DE_EQUIVALENTES) as $fila) {
                $sirve_para[] = [
                    'marca'        => $fila['brand'],
                    'modelo'       => $fila['model'],
                    'version'      => $fila['version'],
                    'desde'        => $fila['year_from'],
                    'hasta'        => $fila['year_to'],
                    'observacion'  => $fila['observation'],
                    'heredado_de'  => $fila['inherited_from_article_id'],
                ];
            }
        }

        $ficha = [
            'id'                      => (int) $articulo->id,
            'nombre'                  => (string) $articulo->name,
            'codigo_de_barras'        => $articulo->bar_code,
            'codigo_de_proveedor'     => $articulo->provider_code,
            'precio'                  => $articulo->final_price !== null ? (float) $articulo->final_price : (float) $articulo->price,
            'stock'                   => $articulo->stock !== null ? (float) $articulo->stock : null,
            'descripcion'             => $descripcion,
            'descripcion_recortada'   => $recortada,
            'codigos_de_referencia'   => $codigos,
            'equivalentes'            => $equivalentes,
            'sirve_para'              => $sirve_para,
            'lo_mencionan'            => self::quien_lo_menciona($owner_id, $articulo, $codigos, array_column($equivalentes, 'id'), $con_extension && $puede_vincular),
            'nota_de_menciones'       => 'Una mención en la descripción NO es un equivalente: sólo quiere decir que el texto nombra el código. Si la persona confirma que lo es, se vinculan (como_vincular) y recién entonces lo son; no lo des por hecho.',
        ];

        if ($descripcion === '') {
            $ficha['descripcion'] = null;
            $ficha['sin_descripcion'] = true;
        }

        if ($con_extension && !count($equivalentes) && !count($sirve_para)) {
            $ficha['sin_datos'] = 'Sin datos de Autopartes: todavía no hay equivalentes ni vehículos cargados para este artículo (los equivalentes salen de los códigos de referencia que comparten dos artículos): se cargan en la ficha del artículo o por Excel.';
        }

        return $ficha;
    }

    /**
     * Los equivalentes directos de un artículo, con su precio, su stock y los códigos que comparten.
     *
     * @param  int  $owner_id
     * @param  int  $article_id
     * @return array<int, array<string, mixed>>
     */
    protected static function equivalentes_de(int $owner_id, int $article_id): array
    {
        $compartidos = ArticleEquivalenceHelper::equivalents_query($owner_id, $article_id)->pluck('shared_codes', 'article_id')->all();

        if (!count($compartidos)) {
            return [];
        }

        $filas = [];

        $articulos = DB::table('articles')->where('user_id', $owner_id)->whereNull('deleted_at')->whereIn('id', array_keys($compartidos))
            ->orderBy('name')->orderBy('id')->limit(self::TOPE_DE_EQUIVALENTES)->get(['id', 'name', 'provider_code', 'price', 'final_price', 'stock']);

        foreach ($articulos as $equivalente) {
            $filas[] = [
                'id'                   => (int) $equivalente->id,
                'nombre'               => $equivalente->name,
                'codigo_de_proveedor'  => $equivalente->provider_code,
                'precio'               => $equivalente->final_price !== null ? (float) $equivalente->final_price : (float) $equivalente->price,
                'stock'                => $equivalente->stock !== null ? (float) $equivalente->stock : null,
                'codigos_compartidos'  => explode("\n", (string) $compartidos[$equivalente->id]),
            ];
        }

        return $filas;
    }

    /**
     * Los artículos del negocio cuya descripción nombra algún código de este artículo (el de proveedor, el de barras o los de
     * referencia), con su descripción. Sólo si el código tiene LARGO_MINIMO_PARA_MENCIONES caracteres o más y algún número.
     *
     * @param  int  $owner_id
     * @param  \App\Models\Article  $articulo
     * @param  array<int, string>  $codigos_de_referencia
     * @param  array<int, int>  $ya_equivalentes  No se repiten: ya son equivalentes.
     * @param  bool  $ofrecer_vincular  Con la extensión y el permiso de editar: cada mención trae `como_vincular`.
     * @return array<int, array<string, mixed>>
     */
    protected static function quien_lo_menciona(int $owner_id, Article $articulo, array $codigos_de_referencia, array $ya_equivalentes, bool $ofrecer_vincular): array
    {
        $buscar = [];

        foreach (array_merge([$articulo->provider_code, $articulo->bar_code], $codigos_de_referencia) as $codigo) {
            $codigo = trim((string) $codigo);

            $compacto = str_replace([' ', '-'], '', $codigo);

            if (mb_strlen($compacto) < self::LARGO_MINIMO_PARA_MENCIONES || !preg_match('/\d/', $compacto)) {
                continue;
            }

            $buscar[$codigo] = true;
            $buscar[$compacto] = true;
        }

        if (!count($buscar)) {
            return [];
        }

        $mencionados = DB::table('descriptions as d')->join('articles as a', 'a.id', '=', 'd.article_id')
            ->where('a.user_id', $owner_id)->whereNull('a.deleted_at')
            ->where('a.id', '<>', $articulo->id)->whereNotIn('a.id', array_map('intval', $ya_equivalentes))
            ->where(function ($sub) use ($buscar) {
                foreach (array_keys($buscar) as $codigo) {
                    $sub->orWhere('d.content', 'like', '%' . addcslashes((string) $codigo, '\\%_') . '%');
                }
            })
            ->groupBy('a.id', 'a.name', 'a.provider_code', 'a.price', 'a.final_price', 'a.stock')
            ->orderBy('a.name')->orderBy('a.id')->limit(self::TOPE_DE_MENCIONES)
            ->get(['a.id', 'a.name', 'a.provider_code', 'a.price', 'a.final_price', 'a.stock']);

        $filas = [];

        foreach ($mencionados as $mencionado) {
            list($descripcion) = self::descripcion_de((int) $mencionado->id, self::LARGO_DE_LA_DESCRIPCION_DEL_MENCIONADO);

            $fila = [
                'id'                   => (int) $mencionado->id,
                'nombre'               => $mencionado->name,
                'codigo_de_proveedor'  => $mencionado->provider_code,
                'precio'               => $mencionado->final_price !== null ? (float) $mencionado->final_price : (float) $mencionado->price,
                'stock'                => $mencionado->stock !== null ? (float) $mencionado->stock : null,
                'descripcion'          => $descripcion,
            ];

            if ($ofrecer_vincular) {
                // La acción de pantalla EXACTA (POST api/article/{id}/equivalents): proponer_accion_de_pantalla la convierte en tarjeta.
                $fila['como_vincular'] = [
                    'metodo'      => 'POST',
                    'ruta'        => 'api/article/{id}/equivalents',
                    'parametros'  => ['id' => (int) $articulo->id],
                    'cuerpo'      => ['article_id' => (int) $mencionado->id],
                    'descripcion' => 'Vincular «' . $articulo->name . '» con «' . $mencionado->name . '» como equivalentes',
                ];
            }

            $filas[] = $fila;
        }

        return $filas;
    }

    /**
     * La descripción de un artículo (todas sus filas de `descriptions`, con el título si lo tienen), recortada a `$largo`.
     *
     * @param  int  $article_id
     * @param  int  $largo
     * @return array{0: string, 1: bool}  [texto, si se recortó]
     */
    protected static function descripcion_de(int $article_id, int $largo): array
    {
        $partes = [];

        foreach (DB::table('descriptions')->where('article_id', $article_id)->orderBy('id')->get(['title', 'content']) as $fila) {
            $contenido = trim((string) $fila->content);

            if ($contenido === '') {
                continue;
            }

            $partes[] = trim((string) $fila->title) !== '' ? trim((string) $fila->title) . ': ' . $contenido : $contenido;
        }

        $texto = implode("\n", $partes);

        return mb_strlen($texto) > $largo ? [mb_substr($texto, 0, $largo), true] : [$texto, false];
    }

    // =====================================================================================
    // Por vehículo
    // =====================================================================================

    /**
     * La entrada por vehículo: los artículos que sirven para un modelo (con año, o en todos los años).
     *
     * @param  int  $owner_id
     * @param  array  $input  modelo*, marca, anio, version, busqueda, con_stock
     * @param  bool  $con_extension
     * @return array
     */
    protected static function por_vehiculo(int $owner_id, array $input, bool $con_extension): array
    {
        if (!$con_extension) {
            return RespuestaDeCargaIa::error(self::TEXTO_SIN_LA_EXTENSION . ' Por vehículo no hay nada para buscar sin esa extensión.');
        }

        if (!DB::table('vehicle_models')->where('user_id', $owner_id)->exists()) {
            return RespuestaDeCargaIa::error('Sin vehículos para buscar: todavía no hay vehículos cargados en este negocio: se cargan en la ficha del artículo (la compatibilidad con vehículos) o por Excel. Cuando los haya, esta búsqueda los usa.');
        }

        $modelo = self::resolver_modelo($owner_id, trim((string) $input['modelo']), trim((string) ($input['marca'] ?? '')));

        if (RespuestaDeCargaIa::es_negativa($modelo)) {
            return $modelo;
        }

        $version_id = null;

        if (trim((string) ($input['version'] ?? '')) !== '') {
            $version = self::resolver_version($owner_id, (int) $modelo->id, trim((string) $input['version']));

            if (RespuestaDeCargaIa::es_negativa($version)) {
                return $version;
            }

            $version_id = (int) $version->id;
        }

        $anio = isset($input['anio']) && is_numeric($input['anio']) && (int) $input['anio'] >= 1900 && (int) $input['anio'] <= 2100 ? (int) $input['anio'] : null;

        $consulta = VehicleFitmentHelper::apply_to_articles(
            Article::query()->where('articles.user_id', $owner_id)->where('articles.status', 'active'),
            $owner_id, (int) $modelo->id, $anio, $version_id
        );

        if (trim((string) ($input['busqueda'] ?? '')) !== '') {
            BusquedaPorPalabrasIaHelper::filtrar($consulta, trim((string) $input['busqueda']), ['name', 'bar_code', 'provider_code']);
        }

        if (!empty($input['con_stock'])) {
            $consulta->where('articles.stock', '>', 0);
        }

        $total = (int) (clone $consulta)->count();

        $articulos = $consulta->orderBy('articles.name')->orderBy('articles.id')->limit(self::TOPE_POR_VEHICULO)
            ->get(['articles.id', 'articles.name', 'articles.provider_code', 'articles.price', 'articles.final_price', 'articles.stock']);

        // Los que no tienen vehículos propios llegan por un equivalente: se dice.
        $con_propios = array_map('intval', DB::table('article_vehicle_compatibilities')->where('user_id', $owner_id)
            ->whereIn('article_id', $articulos->pluck('id')->all())->distinct()->pluck('article_id')->all());

        $filas = [];

        foreach ($articulos as $articulo) {
            $filas[] = [
                'id'                   => (int) $articulo->id,
                'nombre'               => $articulo->name,
                'codigo_de_proveedor'  => $articulo->provider_code,
                'precio'               => $articulo->final_price !== null ? (float) $articulo->final_price : (float) $articulo->price,
                'stock'                => $articulo->stock !== null ? (float) $articulo->stock : null,
                'por_equivalencia'     => !in_array((int) $articulo->id, $con_propios, true),
            ];
        }

        $nota = null;

        if (is_null($anio)) {
            $nota = 'Sin año: busqué en todos los años cargados. Si la persona sabe el año del vehículo, pedíselo y volvé a llamar con anio para afinar.';
        }

        if (!$total) {
            $nota = trim((string) $nota . ' Ningún artículo tiene cargado ese vehículo: puede que sus compatibilidades todavía no estén completas (se cargan en la ficha del artículo o por Excel).');
        }

        return [
            'ok'                   => true,
            'modo'                 => 'vehiculo',
            'extension_autopartes' => true,
            'vehiculo'             => ['marca' => $modelo->brand_name, 'modelo' => $modelo->name, 'version' => isset($version) ? $version->name : null, 'anio' => $anio],
            'total'                => $total,
            'hay_mas'              => $total > self::TOPE_POR_VEHICULO,
            'articulos'            => $filas,
            'nota'                 => $nota,
        ];
    }

    /**
     * El modelo de vehículo que dijo la persona: por nombre normalizado exacto y, si no, por pedazo. Con varios candidatos
     * (o el mismo modelo en dos marcas) devuelve `faltan` con las opciones: nunca elige por ella.
     *
     * @param  int  $owner_id
     * @param  string  $modelo
     * @param  string  $marca
     * @return object|array  La fila del modelo (id, name, brand_name) o una respuesta negativa.
     */
    protected static function resolver_modelo(int $owner_id, string $modelo, string $marca)
    {
        $normalizado = VehicleCompatibilityHelper::normalize_name($modelo);

        $base = function () use ($owner_id, $marca) {
            $consulta = DB::table('vehicle_models as m')->join('vehicle_brands as b', function ($join) {
                $join->on('b.id', '=', 'm.vehicle_brand_id')->on('b.user_id', '=', 'm.user_id');
            })->where('m.user_id', $owner_id);

            if ($marca !== '') {
                $consulta->where('b.normalized_name', 'like', '%' . addcslashes(VehicleCompatibilityHelper::normalize_name($marca), '\\%_') . '%');
            }

            return $consulta->orderBy('b.name')->orderBy('m.name')->limit(10)->select('m.id', 'm.name', 'b.name as brand_name');
        };

        $candidatos = $base()->where('m.normalized_name', $normalizado)->get();

        if (!count($candidatos)) {
            $candidatos = $base()->where('m.normalized_name', 'like', '%' . addcslashes($normalizado, '\\%_') . '%')->get();
        }

        if (count($candidatos) === 1) {
            return $candidatos[0];
        }

        if (!count($candidatos)) {
            $hay = $base()->limit(10)->get();

            return RespuestaDeCargaIa::error('No encontré el modelo «' . $modelo . '» en los vehículos cargados.' . (count($hay) ? ' Hay, por ejemplo: ' . implode(', ', $hay->map(function ($fila) {
                return $fila->brand_name . ' ' . $fila->name;
            })->all()) . '.' : ''));
        }

        $nombres = $candidatos->map(function ($fila) {
            return $fila->brand_name . ' ' . $fila->name;
        })->all();

        return RespuestaDeCargaIa::faltan(['cuál de estos vehículos es: ' . implode(', ', $nombres)], ['modelos' => $nombres]);
    }

    /**
     * La versión (motor) de un modelo por nombre; con varias o ninguna, `faltan` con las que hay.
     *
     * @param  int  $owner_id
     * @param  int  $modelo_id
     * @param  string  $version
     * @return object|array  La fila de la versión (id, name) o una respuesta negativa.
     */
    protected static function resolver_version(int $owner_id, int $modelo_id, string $version)
    {
        $normalizado = VehicleCompatibilityHelper::normalize_name($version);

        $todas = DB::table('vehicle_versions')->where('user_id', $owner_id)->where('vehicle_model_id', $modelo_id)->orderBy('name')->limit(20)->get(['id', 'name', 'normalized_name']);

        $coinciden = $todas->filter(function ($fila) use ($normalizado) {
            return $fila->normalized_name === $normalizado;
        })->values();

        if (!count($coinciden)) {
            $coinciden = $todas->filter(function ($fila) use ($normalizado) {
                return strpos((string) $fila->normalized_name, $normalizado) !== false;
            })->values();
        }

        if (count($coinciden) === 1) {
            return $coinciden[0];
        }

        $opciones = $todas->pluck('name')->all();

        return RespuestaDeCargaIa::faltan(['cuál versión de ese modelo' . (count($opciones) ? ': ' . implode(', ', $opciones) : ' (no tiene versiones cargadas: buscá sin versión)')], ['versiones' => $opciones]);
    }
}
