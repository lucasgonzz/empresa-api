<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\providerOrder\ModoFacturacionHelper;
use App\Http\Controllers\Helpers\providerOrder\ProviderOrderAltaHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Provider;
use Illuminate\Support\Facades\DB;

/**
 * LA COMPRA CON ARTÍCULOS DICTADA: el PEDIDO a un proveedor con todos sus renglones, en UNA llamada y UNA tarjeta (misión asistente-diario-20261217, tanda B,
 * unidad B1, problema W9).
 *
 * 🔴 EL CASO REAL. Un dueño dictó por audio un pedido a su proveedor de pinturas con once artículos. El asistente sólo sabía armar la compra SIN artículos y la compra
 * con la foto de la factura, así que fue buscando los artículos de a uno, el turno se cortó («attempted too many times or run too long») y no quedó nada cargado.
 *
 * 🔴 ES UN PEDIDO, NO UNA RECEPCIÓN. Qué mueve una compra no lo decide su estado sino tres banderas de la compra: `update_stock` (stock), `generate_current_acount`
 * (deuda) y `update_prices` (costos y precios). Acá nacen las tres en 0, en estado «En proceso», como el pedido que arma `PurchaseSuggestionController::
 * create_provider_order()` (el precedente exacto), y el costo estimado NO se registra como oferta del proveedor (clave `catalogar_costo_del_proveedor` = false de
 * `ProviderOrderAltaHelper::crear()`): un costo que dictó la persona o salió del sistema no es una oferta del proveedor.
 *
 * 🔴 NUNCA SE ADIVINA. Se leen TODOS los renglones aunque falte el proveedor. Si algo no se pudo resolver (renglón ambiguo o inexistente, cantidad ausente, un mismo
 * artículo con dos costos dictados, proveedor que no existe) NO hay tarjeta: una sola respuesta `faltan` con todo junto, más `lectura` y `ya_resueltos` con el formato
 * del presupuesto, y los renglones quedan guardados en el mensaje para el turno siguiente (HerramientasDeCarga::ejecutar()). Un proveedor que no existe NO se da de
 * alta desde un pedido. Un texto ambiguo en el catálogo se resuelve solo si es único entre los artículos de ESE proveedor.
 *
 * 🔴 SIEMPRE ESPERA EL SÍ, en todos los modos (HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES): son cantidades dictadas por audio. Un solo sí para todo el pedido.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class PropuestaCompraConArticulosIaHelper
{
    /** Cuántos renglones admite un pedido. */
    const MAX_RENGLONES = 50;

    /** Cuántos candidatos se ofrecen por renglón dudoso. */
    const CANDIDATOS_POR_RENGLON = 3;

    /** Las columnas con las que se leen los artículos (las mismas de PropuestaVentaIaHelper::resolver_articulo()). */
    const COLUMNAS = ['id', 'user_id', 'name', 'bar_code', 'provider_code', 'stock', 'price', 'final_price', 'cost', 'costo_real', 'cost_in_dollars', 'presentacion', 'unidades_individuales', 'iva_id', 'status'];

    /**
     * Herramienta proponer_compra_con_articulos.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  proveedor*, items* (articulo o articulo_id, cantidad*, costo), sucursal, reemplaza_a
     * @return array  Respuesta de la herramienta (propuesta creada o respuesta de negocio).
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input)
    {
        if (!PermisosIaHelper::puede($contexto->persona, PermisosIaHelper::COMPRAS)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('compras'));
        }

        $items = EntradaDeCargaIa::valor($input, 'items');

        if (!is_array($items) || !count($items)) {

            return RespuestaDeCargaIa::faltan(['los artículos del pedido, cada uno con su cantidad']);
        }

        if (count($items) > self::MAX_RENGLONES) {

            return RespuestaDeCargaIa::error('Un pedido admite hasta ' . self::MAX_RENGLONES . ' artículos por tarjeta. Armalo en partes.');
        }

        // Lo que hay que preguntar (todo junto) y las opciones para ofrecer.
        $faltan = [];
        $opciones = [];

        /* El proveedor: se lee primero, pero los renglones se leen igual aunque falte. */
        $texto_proveedor = EntradaDeCargaIa::texto($input, 'proveedor');

        $proveedor = ProveedorDeLaFacturaIaHelper::resolver(
            $contexto,
            $texto_proveedor,
            '',
            $mensaje,
            ProveedorDeLaFacturaIaHelper::pidio_proveedor_nuevo($input)
        );

        $proveedor_ok = null;

        if (RespuestaDeCargaIa::es_negativa($proveedor)) {

            if (empty($proveedor['faltan'])) {

                return $proveedor;
            }

            $faltan[] = 'de qué proveedor es el pedido "' . $texto_proveedor . '" (' . implode('; ', $proveedor['faltan']) . ')';

            if (is_array($proveedor['opciones'])) {

                $opciones = array_merge($opciones, $proveedor['opciones']);
            }

        } elseif (is_array($proveedor)) {

            // Un pedido no da de alta proveedores: es un dato más que falta.
            $faltan[] = 'de qué proveedor es el pedido: "' . $texto_proveedor . '" no es ninguno de tus proveedores (un pedido no da de alta proveedores nuevos)';

        } else {

            $proveedor_ok = $proveedor;
        }

        /* Los renglones: todos, uno por uno. */
        $lectura = [];
        $leidos = [];

        foreach (array_values($items) as $indice => $item) {

            $leido = self::leer_renglon($contexto, $proveedor_ok, is_array($item) ? $item : [], $indice);

            $leidos[] = $leido;
            $lectura[] = $leido['lectura'];
        }

        /* Lo seguro se junta por artículo: el mismo artículo dos veces es un renglón con la suma (con dos costos dictados distintos, se pregunta). */
        $unidos = [];
        $articulos_ofrecidos = [];

        foreach ($leidos as $leido) {

            $renglon = $leido['lectura'];

            if ($renglon['estado'] !== 'seguro') {

                $faltan[] = self::pregunta_del_renglon($renglon);

                foreach ($renglon['candidatos'] as $candidato) {

                    $articulos_ofrecidos[] = $candidato;
                }

                continue;
            }

            $id = (int) $renglon['articulo_id'];

            if (!isset($unidos[$id])) {

                $unidos[$id] = ['article' => $leido['article'], 'pedido' => $renglon['pedido'], 'cantidad' => 0.0, 'costos' => []];
            }

            $unidos[$id]['cantidad'] += (float) $renglon['cantidad'];

            if (!is_null($leido['costo'])) {

                // La moneda dicha entra en la identidad del costo: el mismo número en monedas distintas son dos costos distintos.
                $moneda_dicha = isset($leido['moneda']) ? $leido['moneda'] : null;
                $llave = (string) round($leido['costo'], 4) . '|' . (string) $moneda_dicha;

                $unidos[$id]['costos'][$llave] = $leido['costo'];
                $unidos[$id]['monedas'][$llave] = $moneda_dicha;
            }
        }

        foreach ($unidos as $junto) {

            if (count($junto['costos']) > 1) {

                // Cada costo con su moneda («$ 95 y USD 95»): la dicha o, si no la dijo, la del artículo.
                $dichos = [];

                foreach ($junto['costos'] as $llave => $costo_dicho) {

                    $en_usd = isset($junto['monedas'][$llave]) && !is_null($junto['monedas'][$llave])
                        ? $junto['monedas'][$llave] === 'dolares'
                        : !empty($junto['article']->cost_in_dollars);

                    $dichos[] = $en_usd ? 'USD ' . number_format((float) $costo_dicho, 2, ',', '.') : FormatoIaHelper::monto($costo_dicho);
                }

                $faltan[] = 'qué costo va para "' . $junto['article']->name . '": lo dictaste más de una vez con costos distintos (' . implode(' y ', $dichos) . ')';
            }
        }

        if (count($faltan)) {

            return self::respuesta_de_la_lectura($faltan, $opciones, $articulos_ofrecidos, $lectura);
        }

        // ------------------------------------------------------------------ todo resuelto: la tarjeta
        $sucursal = PropuestaCompraConFacturaIaHelper::resolver_sucursal($contexto, EntradaDeCargaIa::texto($input, 'sucursal'));

        $renglones = [];
        $ids = [];
        $total = 0.0;
        $motivo_sin_total = '';

        /* Una bonificación del proveedor la aplica la compra al crearse: el total lo calcula Compras y la tarjeta no da uno que después no coincide. */
        $bonificaciones = self::bonificaciones_del_proveedor($proveedor_ok);

        if (count($bonificaciones)) {

            $motivo_sin_total = 'el proveedor tiene bonificaciones cargadas (' . implode(', ', $bonificaciones) . ') que la compra aplica al crearse: el total lo calcula Compras';
        }

        $avisos_de_moneda = [];

        foreach ($unidos as $id => $junto) {

            $article = $junto['article'];

            $dictado = count($junto['costos']) ? array_values($junto['costos'])[0] : null;
            // La moneda dicha se respeta en este renglón; si la persona no la dijo, es la del artículo, como la pantalla.
            $dicha = count($junto['costos']) && isset($junto['monedas']) ? array_values($junto['monedas'])[0] : null;
            $del_articulo_en_dolares = !empty($article->cost_in_dollars);
            $en_dolares = is_null($dicha) ? $del_articulo_en_dolares : $dicha === 'dolares';

            if ($en_dolares !== $del_articulo_en_dolares) {

                $avisos_de_moneda[] = $article->name . ' está cargado en ' . ($del_articulo_en_dolares ? 'dólares' : 'pesos') . ': si al recibir la compra actualizás precios, pasa a ' . ($en_dolares ? 'dólares' : 'pesos');
            }

            $costo = !is_null($dictado) ? (float) $dictado : (((float) $article->cost) > 0 ? (float) $article->cost : null);
            $presentacion = is_null($article->presentacion) ? 1.0 : (float) $article->presentacion;

            if (is_null($costo)) {

                $motivo_sin_total = $motivo_sin_total === '' ? 'a "' . $article->name . '" le falta el costo' : $motivo_sin_total;

            } elseif ($en_dolares) {

                $motivo_sin_total = $motivo_sin_total === '' ? 'el costo de "' . $article->name . '" está en dólares' : $motivo_sin_total;

            } else {

                // La misma cuenta que la compra (NewProviderOrderHelper::get_total_article): cantidad × costo × presentación.
                $total += $junto['cantidad'] * $costo * $presentacion;
            }

            $ids[] = (int) $id;

            $renglones[] = [
                'presentacion' => $presentacion,
                'article_id' => (int) $id,
                'nombre'     => (string) $article->name,
                'cantidad'   => round($junto['cantidad'], 2),
                'costo'      => $costo,
                'en_dolares' => $en_dolares,
            ];
        }

        $total = $motivo_sin_total === '' ? round($total, 2) : null;

        $nombre_proveedor = (string) $proveedor_ok->name;

        $filas = [['etiqueta' => 'Proveedor', 'valor' => $nombre_proveedor]];

        foreach ($renglones as $renglon) {

            $filas[] = ['etiqueta' => 'Artículo', 'valor' => self::numero($renglon['cantidad']) . ' × ' . $renglon['nombre'] . ' — ' . self::costo_para_la_tarjeta($renglon)];
        }

        $filas[] = [
            'etiqueta' => 'Costo estimado (sin IVA)',
            'valor'    => is_null($total) ? 'No lo calculo: ' . $motivo_sin_total : FormatoIaHelper::monto($total),
        ];

        if (!is_null($sucursal)) {

            $filas[] = ['etiqueta' => 'Sucursal', 'valor' => PropuestaCompraConFacturaIaHelper::nombre_de_sucursal($sucursal)];
        }

        $filas[] = ['etiqueta' => 'Qué se hace', 'valor' => 'Se crea un pedido «En proceso» con estos artículos'];

        sort($ids);

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_COMPRA_CON_ARTICULOS,
            self::clave((int) $proveedor_ok->id, $ids),
            [
                'provider_id' => (int) $proveedor_ok->id,
                'proveedor'   => $nombre_proveedor,
                'renglones'   => $renglones,
                'total'       => $total,
                'address_id'  => is_null($sucursal) ? null : (int) $sucursal->id,
            ],
            [
                'titulo'    => 'Pedido a ' . $nombre_proveedor,
                'renglones' => $filas,
                'aviso'     => 'Es un pedido: no suma stock ni deuda hasta que lo recibas en Compras.'
                    . (count($bonificaciones) ? ' Ojo: el proveedor tiene bonificaciones cargadas (' . implode(', ', $bonificaciones) . ') y la compra las aplica al crearse.' : '')
                    . (count($avisos_de_moneda) ? ' ' . implode('. ', $avisos_de_moneda) . '.' : ''),
            ],
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        $resumen = 'Pedido a ' . $nombre_proveedor . ' · ' . count($renglones) . ' artículo' . (count($renglones) === 1 ? '' : 's')
            . (is_null($total) ? ' · sin total estimado' : ' · costo estimado ' . FormatoIaHelper::monto($total) . ' sin IVA');

        return AccionesIaHelper::respuesta_de_propuesta($creada, $resumen);
    }

    /**
     * Identidad de la carga para el reemplazo: el proveedor más los ids de los artículos, ordenados. Una corrección de cantidad o de costo del mismo pedido
     * reemplaza la tarjeta; otro pedido al mismo proveedor, con otros artículos, convive con ella.
     *
     * @param  int  $provider_id
     * @param  array<int,int>  $ids  Ids de los artículos, ordenados.
     * @return string  Entra en los 100 caracteres de la columna.
     */
    public static function clave($provider_id, array $ids)
    {
        return 'compra_con_articulos:' . (int) $provider_id . ':' . substr(md5(implode(',', $ids)), 0, 16);
    }

    /**
     * Crea el pedido por el alta de la pantalla de Compras. Corre adentro de la transacción de EjecutorAccionesIaHelper, con la persona ya autenticada.
     *
     * 🔴 TODO SE RE-VERIFICA ACÁ: el permiso, que el proveedor y TODOS los artículos sigan siendo del dueño. Nace «En proceso» con update_stock, update_prices y
     * generate_current_acount en 0 y sin registrar ofertas del proveedor.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageAction  $accion
     * @return array  resultado {texto, ruta, provider_id, provider_order_id}
     *
     * @throws AccionIaException  422 si la carga ya no se puede hacer.
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion)
    {
        if (!PermisosIaHelper::puede($contexto->persona, PermisosIaHelper::COMPRAS)) {

            throw new AccionIaException(422, PermisosIaHelper::mensaje_sin_permiso('compras'));
        }

        $datos = is_array($accion->datos) ? $accion->datos : [];

        $proveedor = Provider::where('user_id', $contexto->owner_id)->where('id', isset($datos['provider_id']) ? (int) $datos['provider_id'] : 0)->first();

        if (is_null($proveedor)) {

            throw new AccionIaException(422, 'Ese proveedor ya no existe entre los tuyos. Pedímelo de nuevo.');
        }

        $renglones = isset($datos['renglones']) && is_array($datos['renglones']) ? $datos['renglones'] : [];

        if (!count($renglones)) {

            throw new AccionIaException(422, 'El pedido no tiene artículos. Pedímelo de nuevo.');
        }

        $ids = [];

        foreach ($renglones as $renglon) {

            $ids[] = (int) $renglon['article_id'];
        }

        $articulos = Article::where('user_id', $contexto->owner_id)->whereIn('id', $ids)->get()->keyBy('id');

        if (count($articulos) !== count(array_unique($ids))) {

            throw new AccionIaException(422, 'Alguno de los artículos ya no existe entre los tuyos. Pedímelo de nuevo.');
        }

        $payload = [];

        foreach ($renglones as $renglon) {

            $article = $articulos[(int) $renglon['article_id']];

            $payload[] = [
                'id'            => (int) $article->id,
                // update_article_data() lee estas dos claves: tienen que existir siempre.
                'bar_code'      => $article->bar_code,
                'provider_code' => $article->provider_code,
                'pivot'         => [
                    'amount'          => $renglon['cantidad'],
                    'amount_pedida'   => $renglon['cantidad'],
                    'cost'            => $renglon['costo'],
                    'cost_in_dollars' => !empty($renglon['en_dolares']) ? 1 : 0,
                    'iva_id'          => $article->iva_id,
                ],
            ];
        }

        $orden = ProviderOrderAltaHelper::crear([
            'user_id'                      => $contexto->owner_id,
            'provider_id'                  => (int) $proveedor->id,
            'provider_order_status_id'     => PropuestaCompraConFacturaIaHelper::estado_en_proceso_id(),
            'address_id'                   => isset($datos['address_id']) ? $datos['address_id'] : null,
            'modo_facturacion'             => ModoFacturacionHelper::MANUAL,
            // Un PEDIDO: nada de stock, deuda, costos ni precios hasta que se lo reciba en Compras.
            'update_prices'                => 0,
            'update_stock'                 => 0,
            'generate_current_acount'      => 0,
            'total_with_iva'               => 1,
            'precios_incluyen_iva'         => 0,
            'moneda_id'                    => 1,
            // Un costo estimado no es una oferta del proveedor.
            'catalogar_costo_del_proveedor' => false,
            'articles'                     => $payload,
        ]);

        $orden->refresh();

        $texto = 'Creé el pedido (Compra N° ' . $orden->num . ') a ' . $proveedor->name . ' con ' . count($payload) . ' artículo' . (count($payload) === 1 ? '' : 's')
            . ', en estado «En proceso». No sumó stock ni deuda: cuando llegue la mercadería, recibilo desde Compras.';

        // Si la compra calculó otro total que la tarjeta, se dice tal cual (sin inventar la causa).
        if (isset($datos['total']) && !is_null($datos['total']) && abs((float) $orden->total - (float) $datos['total']) > 0.01) {

            $texto .= ' La compra calculó su total en ' . FormatoIaHelper::monto((float) $orden->total) . ' y la tarjeta decía ' . FormatoIaHelper::monto((float) $datos['total']) . '.';
        }

        return [
            'texto'             => $texto,
            'ruta'              => [
                'name'   => 'provider',
                'params' => ['view' => 'compras'],
                'texto'  => 'Ver en Compras',
                'fecha'  => $orden->created_at->format('Y-m-d'),
            ],
            'provider_id'       => (int) $proveedor->id,
            'provider_order_id' => (int) $orden->id,
        ];
    }

    // ------------------------------------------------------------------------------------------------------------------------------------------------
    // Lectura de los renglones
    // ------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Lee UN renglón del pedido y dice en qué estado quedó (seguro, dudoso, no_encontrado o con_problema).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\Provider|null  $proveedor  El proveedor ya resuelto, o null si falta.
     * @param  array  $item  articulo o articulo_id, cantidad, costo.
     * @param  int  $indice  Posición (desde 0).
     * @return array{lectura: array, article: \App\Models\Article|null, costo: float|null}
     */
    protected static function leer_renglon(ContextoDeCargaIa $contexto, $proveedor, array $item, $indice)
    {
        $texto = EntradaDeCargaIa::texto($item, 'articulo');
        $cantidad = EntradaDeCargaIa::valor($item, 'cantidad');

        // Una cantidad vacía o ilegible NO es un 1 callado: el renglón queda dudoso.
        $sin_cantidad = EntradaDeCargaIa::vacio($cantidad) || !is_numeric($cantidad) || (float) $cantidad <= 0;

        $lectura = [
            'n'          => $indice + 1,
            'pedido'     => $texto !== '' ? $texto : 'renglón ' . ($indice + 1),
            'cantidad'   => $sin_cantidad ? null : round((float) $cantidad, 2),
            'estado'     => 'no_encontrado',
            'candidatos' => [],
        ];

        $costo = null;
        $valor_costo = EntradaDeCargaIa::valor($item, 'costo');

        if (!EntradaDeCargaIa::vacio($valor_costo)) {

            $dictado = PropuestaCompraSinArticulosIaHelper::monto_dictado($valor_costo);

            if (RespuestaDeCargaIa::es_negativa($dictado) || !is_numeric($dictado) || (float) $dictado <= 0) {

                $lectura['estado'] = 'con_problema';
                $lectura['motivo'] = 'el costo dictado no es un número mayor a 0';

                return ['lectura' => $lectura, 'article' => null, 'costo' => null];
            }

            $costo = (float) $dictado;
        }

        $resuelto = PropuestaVentaIaHelper::resolver_articulo($contexto, $item, null);

        $article = null;

        if ($resuelto instanceof Article) {

            $article = $resuelto;

        } elseif (RespuestaDeCargaIa::es_negativa($resuelto) && !empty($resuelto['faltan']) && is_array($resuelto['opciones']) && isset($resuelto['opciones']['articulos'])) {

            // Varios encajan: entre los artículos de ESE proveedor, si hay uno solo se toma.
            $candidatos = [];

            foreach ($resuelto['opciones']['articulos'] as $opcion) {

                $candidatos[] = ['articulo_id' => (int) $opcion['articulo_id'], 'nombre' => (string) $opcion['nombre'], 'precio' => null];
            }

            if (!empty($resuelto['opciones']['por_igualdad'])) {

                /*
                 * Hubo coincidencias EXACTAS (de código o de nombre): el proveedor sólo desempata ENTRE ESAS opciones (si una sola es suya,
                 * ésa) y, si no desempata, la pregunta ofrece ésas. La búsqueda por contenido entre los del proveedor no corre (A9 × B1).
                 */
                if (!is_null($proveedor)) {

                    $article = self::unico_del_proveedor_entre($contexto, $proveedor, array_column($candidatos, 'articulo_id'));
                }

            } elseif (!is_null($proveedor) && $texto !== '') {

                $entre = self::entre_los_del_proveedor($contexto, $proveedor, $texto);

                if ($entre['unico'] instanceof Article) {

                    $article = $entre['unico'];

                } elseif (count($entre['candidatos'])) {

                    $candidatos = $entre['candidatos'];
                }
            }

            if (is_null($article)) {

                $lectura['estado'] = 'dudoso';
                $lectura['motivo'] = 'hay varios artículos que encajan';
                $lectura['candidatos'] = array_slice($candidatos, 0, self::CANDIDATOS_POR_RENGLON);

                return ['lectura' => $lectura, 'article' => null, 'costo' => $costo];
            }

        } else {

            // No hay ninguno que encaje: los más parecidos (otro nombre, mal escrito o dictado).
            $lectura['motivo'] = 'no lo encontré entre los artículos activos';

            if ($texto !== '') {

                foreach (BusquedaPorPalabrasIaHelper::parecidos_de_articulos((int) $contexto->owner_id, $texto, self::CANDIDATOS_POR_RENGLON) as $parecido) {

                    if (isset($parecido['tipo']) && $parecido['tipo'] === 'articulo') {

                        $lectura['candidatos'][] = ['articulo_id' => (int) $parecido['id'], 'nombre' => (string) $parecido['nombre'], 'precio' => null];
                    }
                }
            }

            return ['lectura' => $lectura, 'article' => null, 'costo' => $costo];
        }

        // Con artículo único: variantes y cantidad.
        $lectura['articulo_id'] = (int) $article->id;
        $lectura['articulo'] = (string) $article->name;

        if (UserHelper::hasExtencion('article_variants', $contexto->owner) && $article->article_variants()->exists()) {

            $lectura['estado'] = 'con_problema';
            $lectura['motivo'] = 'se vende por variante (talle, color): el pedido de ese artículo se carga desde Compras';

            return ['lectura' => $lectura, 'article' => null, 'costo' => $costo];
        }

        // Un número dicho que no figura entero en el nombre (o el código) elegido: «barniz marino 4» no es «BARNIZ MARINO 40L».
        if ($texto !== '' && EntradaDeCargaIa::vacio(EntradaDeCargaIa::valor($item, 'articulo_id'))) {

            $no_figuran = MedidaDichaIaHelper::numeros_que_no_figuran($texto, [(string) $article->name, (string) $article->bar_code, (string) $article->provider_code]);

            if (count($no_figuran)) {

                $lectura['estado'] = 'dudoso';
                $lectura['motivo'] = 'el número ' . implode(', ', $no_figuran) . ' que dijiste no figura como medida entera en "' . $article->name . '": confirmá si es ése';
                $lectura['candidatos'] = [['articulo_id' => (int) $article->id, 'nombre' => (string) $article->name, 'precio' => null]];

                return ['lectura' => $lectura, 'article' => null, 'costo' => $costo];
            }
        }

        if ($sin_cantidad) {

            $lectura['estado'] = 'dudoso';
            $lectura['motivo'] = 'falta la cantidad (vacía o ilegible)';
            $lectura['candidatos'] = [['articulo_id' => (int) $article->id, 'nombre' => (string) $article->name, 'precio' => null]];

            return ['lectura' => $lectura, 'article' => null, 'costo' => $costo];
        }

        $lectura['estado'] = 'seguro';

        // La moneda sólo cuenta junto con un costo dictado: se respeta en ESE renglón.
        return ['lectura' => $lectura, 'article' => $article, 'costo' => $costo, 'moneda' => is_null($costo) ? null : self::moneda_dicha(EntradaDeCargaIa::valor($item, 'moneda'))];
    }

    /**
     * La moneda que dijo la persona para un costo: 'pesos', 'dolares' o null si no dijo ninguna.
     *
     * @param  mixed  $valor
     * @return string|null
     */
    protected static function moneda_dicha($valor)
    {
        if (EntradaDeCargaIa::vacio($valor)) {

            return null;
        }

        $texto = mb_strtolower(trim((string) $valor), 'UTF-8');

        // Sólo estas formas cuentan; «u$d» es dólares y cualquier otro texto es como si no se hubiera dicho.
        if (preg_match('/^(?:u\$d|u\$s|usd|us\$|d[oó]lar(?:es)?)$/u', $texto)) {

            return 'dolares';
        }

        return preg_match('/^(?:pesos?|\$|ars)$/u', $texto) ? 'pesos' : null;
    }

    /**
     * De las opciones EXACTAS dadas, el artículo del proveedor (titular o con oferta cargada) SI hay uno solo; null si ninguno o varios.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\Provider  $proveedor
     * @param  array<int, int>  $ids  Los ids de las coincidencias exactas.
     * @return \App\Models\Article|null
     */
    protected static function unico_del_proveedor_entre(ContextoDeCargaIa $contexto, Provider $proveedor, array $ids)
    {
        if (!count($ids)) {

            return null;
        }

        $vinculados = DB::table('article_provider')->where('provider_id', (int) $proveedor->id)->pluck('article_id')->all();

        $suyos = Article::query()
            ->where('user_id', (int) $contexto->owner_id)
            ->where('status', 'active')
            ->whereIn('id', array_map('intval', $ids))
            ->where(function ($sub) use ($proveedor, $vinculados) {
                $sub->where('provider_id', (int) $proveedor->id)->orWhereIn('id', $vinculados);
            })
            ->limit(2)
            ->get(self::COLUMNAS);

        return count($suyos) === 1 ? $suyos[0] : null;
    }

    /**
     * Busca el texto entre los artículos ACTIVOS de un proveedor (titular o con oferta cargada) y dice si hay uno solo seguro.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\Provider  $proveedor
     * @param  string  $texto
     * @return array{unico: \App\Models\Article|null, candidatos: array}
     */
    protected static function entre_los_del_proveedor(ContextoDeCargaIa $contexto, Provider $proveedor, $texto)
    {
        $vinculados = DB::table('article_provider')->where('provider_id', (int) $proveedor->id)->pluck('article_id')->all();

        $consulta = Article::query()
            ->where('user_id', (int) $contexto->owner_id)
            ->where('status', 'active')
            ->where(function ($sub) use ($proveedor, $vinculados) {
                $sub->where('provider_id', (int) $proveedor->id)->orWhereIn('id', $vinculados);
            })
            ->where(function ($sub) use ($texto) {
                BusquedaPorPalabrasIaHelper::filtrar($sub, $texto, ['name', 'bar_code', 'provider_code']);
            });

        $candidatos = BusquedaPorPalabrasIaHelper::ordenar_por_frase($consulta, $texto, ['name', 'bar_code', 'provider_code'])
            ->orderBy('name')
            ->limit(self::CANDIDATOS_POR_RENGLON + 1)
            ->get(self::COLUMNAS);

        if (!count($candidatos)) {

            return ['unico' => null, 'candidatos' => []];
        }

        $con_la_frase = BusquedaPorPalabrasIaHelper::por_frase($candidatos, $texto, ['name', 'bar_code', 'provider_code']);

        if (count($candidatos) === 1 && (count($con_la_frase) || BusquedaPorPalabrasIaHelper::es_seguro((string) $candidatos[0]->name, $texto))) {

            return ['unico' => $candidatos[0], 'candidatos' => []];
        }

        $lista = [];

        foreach ($candidatos as $candidato) {

            $lista[] = ['articulo_id' => (int) $candidato->id, 'nombre' => (string) $candidato->name, 'precio' => null];
        }

        return ['unico' => null, 'candidatos' => $lista];
    }

    /**
     * Las bonificaciones porcentuales del proveedor («10 %»): las que la compra precarga como descuentos al crearse.
     *
     * @param  \App\Models\Provider  $proveedor
     * @return array<int,string>
     */
    protected static function bonificaciones_del_proveedor(Provider $proveedor)
    {
        $lista = [];

        foreach ($proveedor->provider_discounts as $descuento) {

            if (!is_null($descuento->percentage) && $descuento->percentage !== '') {

                $lista[] = rtrim(rtrim(number_format((float) $descuento->percentage, 2, ',', '.'), '0'), ',') . ' %';
            }
        }

        return $lista;
    }

    /**
     * La pregunta que corresponde a un renglón que no quedó seguro.
     *
     * @param  array  $renglon  Una entrada de `lectura`.
     * @return string
     */
    protected static function pregunta_del_renglon(array $renglon)
    {
        $pedido = (string) $renglon['pedido'];
        $motivo = isset($renglon['motivo']) ? (string) $renglon['motivo'] : '';

        if ($renglon['estado'] === 'dudoso' && strpos($motivo, 'falta la cantidad') === 0) {

            return 'cuántas unidades de "' . $pedido . '" (la cantidad vino vacía o ilegible)';
        }

        if ($renglon['estado'] === 'dudoso') {

            return 'cuál de estos artículos es "' . $pedido . '" (' . $motivo . ')';
        }

        if ($renglon['estado'] === 'no_encontrado') {

            return 'qué artículo es "' . $pedido . '" (no lo encontré)';
        }

        return 'qué hacer con "' . $pedido . '": ' . $motivo;
    }

    /**
     * La respuesta `faltan` de un pedido con algo sin resolver: todo junto, la lectura completa y lo ya resuelto.
     *
     * @param  array<int,string>  $faltan
     * @param  array  $opciones  Opciones ya reunidas (proveedores).
     * @param  array  $articulos  Candidatos de los renglones dudosos.
     * @param  array  $lectura
     * @return array
     */
    protected static function respuesta_de_la_lectura(array $faltan, array $opciones, array $articulos, array $lectura)
    {
        if (count($articulos)) {

            $opciones['articulos'] = $articulos;
        }

        $respuesta = RespuestaDeCargaIa::faltan($faltan, $opciones);

        $respuesta['lectura'] = $lectura;
        $respuesta['nota_de_lectura'] = 'Mostrale a la persona lo que se leyó, renglón por renglón (el pedido, la cantidad y el artículo o los candidatos de cada uno), y preguntá TODO junto: '
            . 'el proveedor y los renglones dudosos o no encontrados. Los seguros ya están resueltos y no se vuelven a preguntar: mandalos con su articulo_id.';

        $ya_resueltos = [];

        foreach ($lectura as $renglon) {

            if ($renglon['estado'] === 'seguro') {

                $ya_resueltos[] = [
                    'renglon'     => $renglon['pedido'],
                    'articulo_id' => $renglon['articulo_id'],
                    'articulo'    => $renglon['articulo'],
                    'cantidad'    => $renglon['cantidad'],
                ];
            }
        }

        if (count($ya_resueltos)) {

            $respuesta['ya_resueltos'] = $ya_resueltos;
            $respuesta['nota_ya_resueltos'] = 'Estos renglones ya están resueltos: en la próxima llamada mandá estos renglones con su articulo_id tal cual y no le vuelvas a preguntar por ellos.';
        }

        return $respuesta;
    }

    // ------------------------------------------------------------------------------------------------------------------------------------------------
    // Formato
    // ------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Una cantidad sin ceros de más («18», «2,5»).
     *
     * @param  float  $cantidad
     * @return string
     */
    protected static function numero($cantidad)
    {
        return rtrim(rtrim(number_format((float) $cantidad, 2, ',', '.'), '0'), ',');
    }

    /**
     * El costo unitario de un renglón para la tarjeta («$ 1.000 c/u», «sin costo», «US$ 10,00 c/u»).
     *
     * @param  array  $renglon
     * @return string
     */
    protected static function costo_para_la_tarjeta(array $renglon)
    {
        if (is_null($renglon['costo'])) {

            return 'sin costo';
        }

        $unitario = !empty($renglon['en_dolares'])
            ? 'USD ' . number_format((float) $renglon['costo'], 2, ',', '.')
            : FormatoIaHelper::monto($renglon['costo']);

        $presentacion = isset($renglon['presentacion']) ? (float) $renglon['presentacion'] : 1.0;

        return $unitario . ' c/u' . ($presentacion != 1.0 ? ', por presentación de ' . self::numero($presentacion) : '');
    }
}
