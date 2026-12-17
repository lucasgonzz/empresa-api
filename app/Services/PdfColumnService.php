<?php

namespace App\Services;

use App\Http\Controllers\Helpers\ArticleTablePdfPriceTypeHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\PdfColumnOption;
use App\Models\PdfColumnProfile;
use App\Http\Controllers\Helpers\PdfDocument\LineDiscountUnitPriceHelper;

class PdfColumnService
{
    /**
     * Asegura que el catálogo en BD coincida con default_options() (altas/actualizaciones de columnas).
     *
     * @param string $model_name sale|article|budget|order
     * @return void
     */
    public static function sync_catalog_options($model_name)
    {
        $defaults = self::default_options($model_name);
        if (! is_array($defaults) || ! count($defaults)) {
            return;
        }

        foreach ($defaults as $index => $item) {
            PdfColumnOption::updateOrCreate(
                [
                    'model_name' => $model_name,
                    'value_resolver' => $item['value_resolver'],
                ],
                [
                    'name' => $item['name'],
                    'label' => $item['label'],
                    'default_width' => $item['default_width'],
                    'allow_wrap_content' => $item['allow_wrap_content'],
                    'is_active' => true,
                    'order' => $index,
                ]
            );
        }

        self::remove_duplicate_catalog_options($model_name);
    }

    /**
     * Elimina filas duplicadas por value_resolver (legacy de upserts antiguos).
     *
     * @param string $model_name
     * @return void
     */
    protected static function remove_duplicate_catalog_options($model_name)
    {
        $resolvers_seen = [];
        $options = PdfColumnOption::where('model_name', $model_name)
            ->orderBy('id')
            ->get();

        foreach ($options as $option) {
            if (isset($resolvers_seen[$option->value_resolver])) {
                $option->delete();
                continue;
            }
            $resolvers_seen[$option->value_resolver] = true;
        }
    }

    /**
     * Obtiene opciones activas por model_name para selector y normalización.
     * Sincroniza el catálogo desde código antes de leer (no depende solo del seeder).
     */
    public static function get_options($model_name)
    {
        self::sync_catalog_options($model_name);

        return PdfColumnOption::where('model_name', $model_name)
            ->where('is_active', true)
            ->orderBy('order')
            ->get();
    }

    /**
     * Opciones base fijas por model_name.
     * `name`: texto en ABM / búsquedas en el front; `label`: encabezado en el PDF.
     */
    public static function default_options($model_name)
    {
        if ($model_name === 'sale') {
            return [
                [
                    'name' => 'Índice de fila',
                    'label'                => '#',
                    'value_resolver'               => 'row_index',
                    'default_width'                => 8,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Número de artículo',
                    'label'                => 'Num',
                    'value_resolver'               => 'item_id',
                    'default_width'                => 15,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Código de barras',
                    'label'                => 'Cod. barras',
                    'value_resolver'               => 'item_bar_code',
                    'default_width'                => 30,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Código de proveedor',
                    'label'                => 'Cod. prov',
                    'value_resolver'               => 'item_provider_code',
                    'default_width'                => 30,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Nombre del artículo',
                    'label'                => 'Nombre',
                    'value_resolver'               => 'item_name',
                    'default_width'                => 72,
                    'allow_wrap_content'               => true
                ],

                [
                    'name'              => 'Cantidad',
                    'label'                => 'Cant',
                    'value_resolver'               => 'item_amount',
                    'default_width'                => 15,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Costo',
                    'label'                => 'Costo',
                    'value_resolver'               => 'item_cost',
                    'default_width'                => 15,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Costo total',
                    'label'                => 'Costo tot',
                    'value_resolver'               => 'item_cost_total',
                    'default_width'                => 20,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Precio sin IVA',
                    'label'                => 'Pre s/IVA',
                    'value_resolver'               => 'item_price_without_iva',
                    'default_width'                => 20,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Subtotal sin IVA',
                    'label'                => 'SubT s/IVA',
                    'value_resolver'               => 'item_subtotal_without_iva',
                    'default_width'                => 25,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Importe IVA',
                    'label'                => 'Imp IVA',
                    'value_resolver'               => 'item_iva_amount',
                    'default_width'                => 20,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Precio con IVA',
                    'label'                => 'Pre c/IVA',
                    'value_resolver'               => 'item_price_with_iva',
                    'default_width'                => 20,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Total con IVA',
                    'label'                => 'Total c/IVA',
                    'value_resolver'               => 'item_subtotal_with_iva',
                    'default_width'                => 20,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Precio unitario',
                    'label'                => 'Precio',
                    'value_resolver'               => 'item_price',
                    'default_width'                => 22,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Descuento porcentaje',
                    'label'                => 'Des',
                    'value_resolver'               => 'item_discount_percentage',
                    'default_width'                => 13,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Total descuento',
                    'label'                => 'T Des',
                    'value_resolver'               => 'item_discount_total',
                    'default_width'                => 15,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Subtotal línea',
                    'label'                => 'Sub total',
                    'value_resolver'               => 'item_subtotal',
                    'default_width'                => 25,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Bonificación porcentaje',
                    'label'                => '% Bonif',
                    'value_resolver'               => 'item_discount_percentage',
                    'default_width'                => 15,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Marca del articulo',
                    'label'                => 'Marca',
                    'value_resolver'               => 'item_brand_name',
                    'default_width'                => 30,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Categoria del articulo',
                    'label'                => 'Categoria',
                    'value_resolver'               => 'item_category_name',
                    'default_width'                => 35,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Subcategoria del articulo',
                    'label'                => 'Subcategoria',
                    'value_resolver'               => 'item_sub_category_name',
                    'default_width'                => 35,
                    'allow_wrap_content'               => false
                ],

                [
                    'name'              => 'Proveedor del articulo',
                    'label'                => 'Proveedor',
                    'value_resolver'               => 'item_provider_name',
                    'default_width'                => 35,
                    'allow_wrap_content'               => false
                ],

            ];
        }

        if ($model_name === 'article') {
            return [
                [
                    'name' => 'Índice de fila',
                    'label' => '#',
                    'value_resolver' => 'row_index',
                    'default_width' => 8,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Imágenes',
                    'label' => 'Imagen',
                    'value_resolver' => 'article_first_image',
                    'default_width' => 40,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Nombre del artículo',
                    'label' => 'Nombre',
                    'value_resolver' => 'article_name',
                    'default_width' => 120,
                    'allow_wrap_content' => true,
                ],
                [
                    'name' => 'Precio final',
                    'label' => 'Precio',
                    'value_resolver' => 'article_final_price',
                    'default_width' => 40,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Número de artículo',
                    'label' => 'Num',
                    'value_resolver' => 'article_id',
                    'default_width' => 15,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Código de barras',
                    'label' => 'Cod. barras',
                    'value_resolver' => 'article_bar_code',
                    'default_width' => 30,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Código de proveedor',
                    'label' => 'Cod. prov',
                    'value_resolver' => 'article_provider_code',
                    'default_width' => 30,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Costo',
                    'label' => 'Costo',
                    'value_resolver' => 'article_cost',
                    'default_width' => 22,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Stock',
                    'label' => 'Stock',
                    'value_resolver' => 'article_stock',
                    'default_width' => 18,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Categoría',
                    'label' => 'Categoría',
                    'value_resolver' => 'article_category_name',
                    'default_width' => 35,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Subcategoria',
                    'label' => 'Subcategoria',
                    'value_resolver' => 'article_sub_category_name',
                    'default_width' => 35,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Marca',
                    'label' => 'Marca',
                    'value_resolver' => 'article_brand_name',
                    'default_width' => 30,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Proveedor',
                    'label' => 'Proveedor',
                    'value_resolver' => 'article_provider_name',
                    'default_width' => 35,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'IVA porcentaje',
                    'label' => 'IVA %',
                    'value_resolver' => 'article_iva_percentage',
                    'default_width' => 15,
                    'allow_wrap_content' => false,
                ],
                [
                    'name' => 'Unidad de medida',
                    'label' => 'Unidad',
                    'value_resolver' => 'article_unit_measure',
                    'default_width' => 22,
                    'allow_wrap_content' => false,
                ],
            ];
        }

        /**
         * Presupuesto y pedido online: mismo catálogo salvo una columna (ver document_default_options()).
         */
        if ($model_name === 'budget' || $model_name === 'order') {
            return self::document_default_options($model_name);
        }

        return [];
    }

    /**
     * Catálogo de columnas de los comprobantes que se imprimen con `ProfileDocumentPdf`
     * (presupuesto y pedido online).
     *
     * 🔴 Los resolvers son PROPIOS (`document_item_*`) y no reusan los de `sale`: aquellos leen
     * `pivot->discount` y la moneda de la venta, y el presupuesto guarda la bonificación en
     * `pivot->bonus`. Y los `name` tienen que ser ÚNICOS dentro del modelo: el catálogo se sincroniza
     * por (model_name, value_resolver) pero `PdfColumnProfileSeederHelper` asigna las columnas de un
     * perfil por `name`, así que un nombre repetido hace que una de las dos columnas se pierda
     * (le pasa a `item_discount_percentage` en `sale`, no repetir).
     *
     * La única diferencia entre los dos modelos: el presupuesto tiene bonificación por renglón y el
     * pedido tiene notas por renglón (`article_order.notes`).
     *
     * @param string $model_name budget|order
     * @return array<int, array<string, mixed>>
     */
    protected static function document_default_options($model_name)
    {
        $options = [
            ['Índice de fila', '#', 'row_index', 8, false],
            ['Imágenes', 'Imagen', 'document_item_image', 40, false],
            ['Número de artículo', 'Num', 'document_item_id', 15, false],
            ['Código de barras', 'Cod. barras', 'document_item_bar_code', 30, false],
            ['Código de proveedor', 'Cod. prov', 'document_item_provider_code', 30, false],
            ['Nombre del artículo', 'Nombre', 'document_item_name', 72, true],
            ['Cantidad', 'Cant', 'document_item_amount', 15, false],
            ['Precio unitario', 'Precio', 'document_item_price', 28, false],
        ];

        if ($model_name === 'budget') {
            $options[] = ['Bonificación porcentaje', 'Bonif', 'document_item_bonus', 15, false];
        } else {
            $options[] = ['Notas del renglón', 'Notas', 'document_item_notes', 28, true];
        }

        $options[] = ['Subtotal línea', 'Sub total', 'document_item_subtotal', 32, false];
        $options[] = ['Marca', 'Marca', 'document_item_brand_name', 30, false];
        $options[] = ['Categoría', 'Categoría', 'document_item_category_name', 35, false];
        $options[] = ['Subcategoría', 'Subcategoría', 'document_item_sub_category_name', 35, false];
        $options[] = ['Proveedor', 'Proveedor', 'document_item_provider_name', 35, false];

        $result = [];
        foreach ($options as $option) {
            $result[] = [
                'name' => $option[0],
                'label' => $option[1],
                'value_resolver' => $option[2],
                'default_width' => $option[3],
                'allow_wrap_content' => $option[4],
            ];
        }

        return $result;
    }

    public static function visible_width($columns)
    {
        $sum = 0;
        foreach ((array) $columns as $column) {
            if (! empty($column['visible'])) {
                $sum += (int) ($column['width'] ?? 0);
            }
        }
        return $sum;
    }

    /**
     * Resuelve perfil PDF para impresión.
     *
     * @param int $user_id
     * @param string $model_name
     * @param int|null $profile_id Id solicitado por query string.
     * @param bool|null $only_afip_ticket_profile true = solo factura ARCA; false = solo remito/venta; null = sin filtro.
     * @param string|null $prefer_default_column Nombre de columna boolean (ej: 'is_default_tienda') a priorizar antes del default general.
     * @return \App\Models\PdfColumnProfile|null
     */
    public static function get_profile_for_print($user_id, $model_name, $profile_id = null, $only_afip_ticket_profile = null, $prefer_default_column = null)
    {
        /**
         * 🔴 Solo perfiles de HOJA (misión diseno-ticket-comandera, 9/10/2026, decisión D4): un
         * perfil de ticket de comandera se imprime directo en la impresora (ESC/POS), nunca como
         * PDF. Con el filtro en la consulta base, un `?pdf_column_profile_id=` que apunta a un
         * ticket no se encuentra y cae al por defecto de hoja, igual que un id de otro dueño; y el
         * "por defecto" o el "Predeterminado Tienda" nunca puede ser un ticket. Lo usan todos los
         * PDF de venta (NewSalePdf, SaleLayoutPdf, SaleAfipTicketPdf) y los de presupuesto y
         * pedido online.
         */
        $query = PdfColumnProfile::where('user_id', $user_id)
            ->where('model_name', $model_name)
            ->deHoja();

        if ($only_afip_ticket_profile === true) {
            $query->where('is_afip_ticket', true);
        } elseif ($only_afip_ticket_profile === false) {
            $query->where('is_afip_ticket', false);
        }

        if ($profile_id) {
            $profile = (clone $query)->where('id', $profile_id)->first();
            if ($profile) {
                return $profile;
            }
        }

        if (! is_null($prefer_default_column)) {
            $preferred = (clone $query)->where($prefer_default_column, true)->first();
            if ($preferred) {
                return $preferred;
            }
        }

        $default = (clone $query)->where('is_default', true)->first();
        if ($default) {
            return $default;
        }

        return (clone $query)->orderBy('id', 'asc')->first();
    }

    /**
     * Precarga las relaciones de articulo que usan las columnas de venta de tipo relacion.
     *
     * Se llama sin condicionar al perfil: son 4 queries fijas por PDF, contra 4 queries por
     * renglon si se dejara resolver de forma perezosa. Es idempotente (loadMissing).
     *
     * @param \App\Models\Sale|null $sale
     * @return void
     */
    public static function eager_load_sale_article_relations($sale)
    {
        if (! $sale) {
            return;
        }

        $sale->loadMissing('articles');

        $articles = $sale->articles;

        if (! $articles || $articles->count() < 1) {
            return;
        }

        $articles->loadMissing(['brand', 'category', 'sub_category', 'provider']);
    }

    public static function resolve_value($resolver, $context)
    {
        $item = $context['item'] ?? null;
        $article = $context['article'] ?? null;
        $sale = $context['sale'] ?? null;
        $afip_helper = $context['afip_helper'] ?? null;
        $index = $context['index'] ?? null;
        $numbers = $context['numbers'] ?? null;
        $general_helper = $context['general_helper'] ?? null;

        /**
         * Misión soporte-t205-m77: opción del negocio «precio unitario con el descuento del renglón».
         * Con la clave ausente o en false (apagada) ninguna rama de abajo cambia su comportamiento.
         */
        $line_discount = ! empty($context['line_discount_in_unit_price']);

        /**
         * Presupuesto y pedido online: el contexto trae `document` (un PdfDocumentSource). Va PRIMERO
         * y con `return`, así que ninguna rama de `sale` ni de `article` de más abajo se toca.
         */
        $document = $context['document'] ?? null;
        if ($document && self::is_document_resolver($resolver)) {
            return self::resolve_document_value($resolver, $document, $item, $index, $numbers, $line_discount);
        }

        /**
         * Resolvers de listado de artículos (PDF tabla sin pivot de venta).
         */
        if ($article && strpos((string) $resolver, 'article_') === 0) {
            return self::resolve_article_value(
                $resolver,
                $article,
                $index,
                $numbers,
                $general_helper,
                $context['price_type_id'] ?? null,
                $context['user'] ?? null,
                $context['fixed_price_type'] ?? null
            );
        }

        if ($article && $resolver === 'row_index') {
            return $index;
        }

        if (! $item) {
            return '';
        }

        /**
         * Contexto de moneda: USD en pivot; conversión a pesos salvo factura de exportación (letra E).
         */
        $moneda_id = $sale ? (int) $sale->moneda_id : null;
        $es_usd = $moneda_id === 2;
        $cbte_letra = isset($context['afip_ticket']) ? (string) $context['afip_ticket']->cbte_letra : null;
        $es_exportacion = $cbte_letra === 'E';
        // `(float) > 0`: `sales.valor_dolar` es DECIMAL y un '0.00' es truthy en PHP (con el INT de antes un
        // 0 era falso y caia al 1); sin esto el PDF de una venta en USD con cotizacion 0 mostraria todo en 0.
        $valor_dolar = ($sale && (float) $sale->valor_dolar > 0) ? (float) $sale->valor_dolar : 1;

        switch ($resolver) {
            case 'row_index':
                return $index;
            case 'item_id':
                return $item->id;
            case 'item_bar_code':
                return $item->bar_code ?? '';
            case 'item_provider_code':
                return $item->provider_code ?? '';
            case 'item_name':
                if ($general_helper) {
                    return $general_helper::article_name($item);
                }
                return $item->name ?? '';
            case 'item_amount':
                return isset($item->pivot->amount) ? $numbers::price($item->pivot->amount) : '';
            case 'item_cost':
                if (! isset($item->pivot->cost)) {
                    return '';
                }
                return self::format_sale_monetary_value(
                    (float) $item->pivot->cost,
                    $numbers,
                    $es_usd,
                    $es_exportacion,
                    $valor_dolar,
                    $moneda_id,
                    false
                );
            case 'item_cost_total':
                /**
                 * Costo total del renglón = costo unitario congelado × cantidad vendida. Mismo
                 * formato (sin símbolo) y misma conversión de moneda que item_cost, para que las dos
                 * columnas se lean juntas. Sin costo en el pivot (renglones viejos o servicios) sale
                 * vacío, no 0: un costo desconocido no es un costo cero.
                 */
                if (! isset($item->pivot->cost) || ! isset($item->pivot->amount)) {
                    return '';
                }
                return self::format_sale_monetary_value(
                    (float) $item->pivot->cost * (float) $item->pivot->amount,
                    $numbers,
                    $es_usd,
                    $es_exportacion,
                    $valor_dolar,
                    $moneda_id,
                    false
                );
            case 'item_discount_percentage':
                return isset($item->pivot->discount) ? $item->pivot->discount : '';
            case 'item_discount_total':
                if (! isset($item->pivot->discount) || ! isset($item->pivot->price) || ! isset($item->pivot->amount) || ! $item->pivot->discount) {
                    return '';
                }
                $descuento_unitario = (float) $item->pivot->price * (float) $item->pivot->discount / 100;
                $descuento_total = $descuento_unitario * (float) $item->pivot->amount;
                return self::format_sale_monetary_value(
                    $descuento_total,
                    $numbers,
                    $es_usd,
                    $es_exportacion,
                    $valor_dolar,
                    $moneda_id
                );
            case 'item_price':
                if (! isset($item->pivot->price)) {
                    return '';
                }
                // Opción del negocio: el unitario con el descuento del propio renglón (el subtotal ya lo resta).
                if ($line_discount) {
                    return self::format_sale_monetary_value(
                        LineDiscountUnitPriceHelper::apply($item->pivot->price, $item->pivot->discount ?? null),
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                return self::format_sale_monetary_value(
                    (float) $item->pivot->price,
                    $numbers,
                    $es_usd,
                    $es_exportacion,
                    $valor_dolar,
                    $moneda_id
                );
            case 'item_subtotal':
                if (! isset($item->pivot->price) || ! isset($item->pivot->amount)) {
                    return '';
                }
                $total = (float) $item->pivot->price * (float) $item->pivot->amount;
                if (! is_null($item->pivot->discount ?? null)) {
                    $total -= $total * ((float) $item->pivot->discount / 100);
                }
                return self::format_sale_monetary_value(
                    $total,
                    $numbers,
                    $es_usd,
                    $es_exportacion,
                    $valor_dolar,
                    $moneda_id
                );
            case 'item_price_without_iva':
                /**
                 * Prioriza el cálculo dinámico vía $afip_helper: es el único que conoce los
                 * descuentos/recargos de VENTA (sale->discounts, sale->surchages), aplicados
                 * después de que el snapshot de abajo ya se persistió. Mismo criterio que ya
                 * usaban item_iva_amount/item_subtotal_with_iva, que por eso nunca tuvieron
                 * este bug.
                 *
                 * 🔴 Guarda `!$es_usd` (hallazgo de un chequeo adversarial, 8/9/2026, misión
                 * pdf-factura-neto-recargo): en una venta en moneda extranjera,
                 * AfipItemCalculator::get_article_price_raw() YA convierte a pesos por dentro
                 * (multiplica por sale->valor_dolar), y format_sale_monetary_value() de acá abajo
                 * vuelve a convertir para mostrar — doble conversión. Ese problema NO lo creó
                 * este archivo: item_iva_amount/item_subtotal_with_iva (dos casos más abajo) ya
                 * lo tenían de antes, siempre pasaron por $afip_helper sin esta guarda. Arreglarlo
                 * de raíz toca get_article_price_raw()/format_sale_monetary_value(), compartidos
                 * por columnas ajenas a este pedido — queda fuera de esta misión, documentado en
                 * el informe. Lo que sí es responsabilidad de ESTE fix puntual es no empeorar una
                 * venta en moneda extranjera respecto de cómo estaba antes de esta misión: por eso
                 * el camino dinámico se toma solo en la moneda del comercio, y en moneda
                 * extranjera se cae al snapshot de pivot, exactamente como se comportaba este
                 * código antes de esta misión (con el bug original de siempre: sin el recargo,
                 * pero sin la doble conversión tampoco).
                 */
                if ($afip_helper && $sale && ! $es_usd) {
                    /**
                     * Opción del negocio «precio unitario con el descuento del renglón»: cuando el helper
                     * devuelve el precio CRUDO (Factura C, exportación, renglón Exento / No Gravado / 0 % /
                     * sin alícuota), «Total c/IVA» de la misma fila ya resta el descuento del renglón y el
                     * unitario no. Se le aplica el descuento al valor que devolvió el helper, así se conserva
                     * el factor del total forzado. Con el neto fiscal (A/B gravado) ya viene descontado.
                     */
                    if ($line_discount && self::afip_unit_price_is_raw($afip_helper, $item)) {
                        return self::format_sale_monetary_value(
                            LineDiscountUnitPriceHelper::apply((float) $afip_helper->getArticlePrice($sale, $item), $item->pivot->discount ?? null),
                            $numbers,
                            $es_usd,
                            $es_exportacion,
                            $valor_dolar,
                            $moneda_id
                        );
                    }
                    return self::format_sale_monetary_value(
                        (float) $afip_helper->getArticlePrice($sale, $item),
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                /**
                 * Sin $afip_helper (remito no fiscal, sin ticket AFIP) no hay otro dato
                 * dinámico disponible: se cae al valor persistido en pivot, igual que siempre.
                 */
                if (isset($item->pivot->price_sin_iva) && ! is_null($item->pivot->price_sin_iva)) {
                    // Opción del negocio: el neto guardado con el descuento del propio renglón.
                    if ($line_discount) {
                        return self::format_sale_monetary_value(
                            LineDiscountUnitPriceHelper::apply($item->pivot->price_sin_iva, $item->pivot->discount ?? null),
                            $numbers,
                            $es_usd,
                            $es_exportacion,
                            $valor_dolar,
                            $moneda_id
                        );
                    }
                    return self::format_sale_monetary_value(
                        (float) $item->pivot->price_sin_iva,
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                /**
                 * Renglones viejos sin `price_sin_iva` congelado pero con su alícuota: se calcula el
                 * neto igual que lo hubiera guardado SaleHelper::get_price_sin_iva(). Antes caía directo
                 * al precio CON IVA y esta columna ("Precio sin IVA") salía con el IVA adentro.
                 */
                $neto_calculado = self::sale_item_price_sin_iva_calculado($item->pivot);
                if (! is_null($neto_calculado)) {
                    // Opción del negocio: el neto calculado con el descuento del propio renglón.
                    if ($line_discount) {
                        return self::format_sale_monetary_value(
                            LineDiscountUnitPriceHelper::apply($neto_calculado, $item->pivot->discount ?? null),
                            $numbers,
                            $es_usd,
                            $es_exportacion,
                            $valor_dolar,
                            $moneda_id
                        );
                    }
                    return self::format_sale_monetary_value(
                        $neto_calculado,
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                if (isset($item->pivot->price)) {
                    // Opción del negocio: el precio guardado con el descuento del propio renglón.
                    if ($line_discount) {
                        return self::format_sale_monetary_value(
                            LineDiscountUnitPriceHelper::apply($item->pivot->price, $item->pivot->discount ?? null),
                            $numbers,
                            $es_usd,
                            $es_exportacion,
                            $valor_dolar,
                            $moneda_id
                        );
                    }
                    return self::format_sale_monetary_value(
                        (float) $item->pivot->price,
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                return '';
            case 'item_subtotal_without_iva':
                /**
                 * Mismo criterio que item_price_without_iva: primero el cálculo dinámico vía
                 * $afip_helper, que sí conoce los descuentos/recargos de venta. Misma guarda
                 * `!$es_usd` y mismo motivo — ver el comentario largo en item_price_without_iva.
                 */
                if ($afip_helper && ! $es_usd) {
                    return self::format_sale_monetary_value(
                        (float) $afip_helper->subTotal($item),
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                /**
                 * Sin $afip_helper, se cae al snapshot unitario sin IVA del pivot × cantidad.
                 *
                 * Con el descuento de línea aplicado (misión columnas-costo-y-precio-en-articulos-de-
                 * venta, 1/10/2026): el camino de arriba (con comprobante ARCA) ya lo lleva adentro,
                 * y esta columna se ofrece ahora como "Precio sin IVA total" al lado de "Precio total"
                 * (item_subtotal), que SÍ descuenta. Sin esto, en un remito con un renglón bonificado
                 * los dos totales no coincidían (el neto salía sin el descuento).
                 */
                $neto_unitario = (isset($item->pivot->price_sin_iva) && ! is_null($item->pivot->price_sin_iva))
                    ? (float) $item->pivot->price_sin_iva
                    : self::sale_item_price_sin_iva_calculado($item->pivot);
                if (! is_null($neto_unitario) && isset($item->pivot->amount)) {
                    $subtotal_sin_iva = self::sale_item_line_total(
                        $neto_unitario,
                        $item->pivot->amount,
                        $item->pivot->discount ?? null
                    );
                    return self::format_sale_monetary_value(
                        $subtotal_sin_iva,
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                return '';
            case 'item_iva_amount':
                if ($afip_helper && isset($item->pivot->amount)) {
                    $afip_helper->article = $item;
                    $monto_iva = (float) $afip_helper->montoIvaDelPrecio() * (float) $item->pivot->amount;
                    return self::format_sale_monetary_value(
                        $monto_iva,
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                return '';
            case 'item_price_with_iva':
                /**
                 * Precio unitario CON IVA. `article_sale.price` ya es con IVA (SaleHelper::
                 * get_price_sin_iva() lo divide para sacar el neto), así que sin comprobante ARCA
                 * el valor es el del pivot tal cual se registró (el descuento de línea tiene su
                 * propia columna).
                 *
                 * Con comprobante: getArticlePriceWithDiscounts(), el mismo cálculo que ya usa
                 * item_subtotal_with_iva (= esta columna × cantidad), que sí lleva los descuentos y
                 * recargos de venta. Guarda `!$es_usd` por el mismo motivo que item_price_without_iva:
                 * en moneda extranjera get_article_price_raw() ya convierte a pesos y
                 * format_sale_monetary_value() volvería a convertir.
                 */
                if ($afip_helper && $sale && ! $es_usd && isset($item->pivot->price)) {
                    $afip_helper->article = $item;
                    return self::format_sale_monetary_value(
                        (float) $afip_helper->getArticlePriceWithDiscounts(),
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                if (isset($item->pivot->price)) {
                    // Opción del negocio: el precio con IVA guardado con el descuento del propio renglón.
                    if ($line_discount) {
                        return self::format_sale_monetary_value(
                            LineDiscountUnitPriceHelper::apply($item->pivot->price, $item->pivot->discount ?? null),
                            $numbers,
                            $es_usd,
                            $es_exportacion,
                            $valor_dolar,
                            $moneda_id
                        );
                    }
                    return self::format_sale_monetary_value(
                        (float) $item->pivot->price,
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                return '';
            case 'item_subtotal_with_iva':
                /**
                 * Guarda `!$es_usd` (misión columnas-costo-y-precio-en-articulos-de-venta, 1/10/2026):
                 * en una venta en dólares get_article_price_raw() YA convierte a pesos y
                 * format_sale_monetary_value() convertía de nuevo (USD 10 × 2, cotización 1000 salía
                 * $20.000.000 en vez de $20.000). Esta columna ahora se ofrece como "Precio con IVA
                 * total", y el unitario (item_price_with_iva) ya tenía la guarda: sin ella unitario ×
                 * cantidad no cerraba contra el total. En dólares cae al snapshot de abajo, que
                 * convierte una sola vez. item_iva_amount tiene el mismo defecto y NO se toca acá
                 * (no es una de las columnas pedidas): queda anotado en el informe.
                 */
                if ($afip_helper && ! $es_usd && isset($item->pivot->amount)) {
                    $afip_helper->article = $item;
                    $total = (float) $afip_helper->getArticlePriceWithDiscounts() * (float) $item->pivot->amount;
                    return self::format_sale_monetary_value(
                        $total,
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                /**
                 * Sin comprobante ARCA (remito, venta común) esta columna salía vacía. Como ahora se
                 * ofrece como "Precio con IVA total", se cae al snapshot: `price` ya es con IVA, así
                 * que el total es precio × cantidad menos el descuento de línea (el mismo cálculo
                 * que item_subtotal).
                 */
                if (isset($item->pivot->price) && isset($item->pivot->amount)) {
                    return self::format_sale_monetary_value(
                        self::sale_item_line_total(
                            $item->pivot->price,
                            $item->pivot->amount,
                            $item->pivot->discount ?? null
                        ),
                        $numbers,
                        $es_usd,
                        $es_exportacion,
                        $valor_dolar,
                        $moneda_id
                    );
                }
                return '';
            case 'item_brand_name':
                return self::sale_item_relation_name($item, 'brand');
            case 'item_category_name':
                return self::sale_item_relation_name($item, 'category');
            case 'item_sub_category_name':
                return self::sale_item_relation_name($item, 'sub_category');
            case 'item_provider_name':
                return self::sale_item_relation_name($item, 'provider');
            default:
                return '';
        }
    }

    /**
     * Neto unitario de un renglón calculado desde el precio con IVA y la alícuota congelada en el
     * pivot, para renglones que no traen `price_sin_iva`. Mismo criterio que
     * SaleHelper::get_price_sin_iva(): una alícuota no numérica (Exento / No Gravado) o 0 deja el
     * precio como está, y el resultado se redondea a 2 decimales.
     *
     * @param  object $pivot Pivot del renglón (price, iva_percentage).
     * @return float|null    null si falta el precio o la alícuota (no se inventa un IVA para restar).
     */
    protected static function sale_item_price_sin_iva_calculado($pivot)
    {
        if (! isset($pivot->price) || ! isset($pivot->iva_percentage) || $pivot->iva_percentage === '') {
            return null;
        }

        if (! is_numeric($pivot->iva_percentage) || (float) $pivot->iva_percentage == 0) {
            return (float) $pivot->price;
        }

        return round((float) $pivot->price / (((float) $pivot->iva_percentage / 100) + 1), 2);
    }

    /**
     * Total de un renglón de venta: unitario × cantidad menos el descuento de línea (porcentaje).
     *
     * @param float|string|int      $unitario  Importe unitario del pivot.
     * @param float|string|int      $cantidad  Cantidad vendida.
     * @param float|string|int|null $descuento Descuento de línea en %, null o '' = sin descuento.
     * @return float
     */
    protected static function sale_item_line_total($unitario, $cantidad, $descuento = null)
    {
        $total = (float) $unitario * (float) $cantidad;

        if (! is_null($descuento) && $descuento !== '') {
            $total -= $total * ((float) $descuento / 100);
        }

        return $total;
    }

    /**
     * ¿El resolver pertenece al catálogo de presupuesto / pedido online?
     *
     * @param string $resolver
     * @return bool
     */
    protected static function is_document_resolver($resolver)
    {
        return $resolver === 'row_index' || strpos((string) $resolver, 'document_item_') === 0;
    }

    /**
     * Indica si `AfipHelper::getArticlePrice()` va a devolver el precio CRUDO del renglón (sin los descuentos
     * fiscales) en vez del neto fiscal.
     *
     * Es un ESPEJO de la condición de `AfipItemCalculator::get_article_price()` (rama del neto fiscal): ahí se
     * devuelve el neto sólo si el comprobante NO es de exportación NI de monotributo y el renglón tiene IVA con
     * alícuota distinta de 'No Gravado', 'Exento' y 0; cualquier otro caso (Factura C, exportación, Exento /
     * No Gravado / 0 % o sin alícuota) cae a la rama cruda. Se replica acá, con la API pública existente, para no
     * modificar el calculador fiscal; si esa condición cambia, hay que cambiar esta también.
     *
     * @param \App\Http\Controllers\Helpers\AfipHelper $afip_helper Helper fiscal con el comprobante.
     * @param object $item Renglón del comprobante (con la relación `iva`).
     * @return bool true si el unitario del helper es el crudo.
     */
    protected static function afip_unit_price_is_raw($afip_helper, $item)
    {
        // Tipo de comprobante: 11, 12 y 13 son los de monotributo (Factura, Nota de Débito y Crédito C).
        $cbte_tipo = $afip_helper->afip_ticket->cbte_tipo;
        $es_monotributo = $cbte_tipo == 11 || $cbte_tipo == 12 || $cbte_tipo == 13;

        // Exportación o monotributo: el helper siempre devuelve el crudo.
        if ($afip_helper->exportacion() || $es_monotributo) {
            return true;
        }

        // Alícuota del renglón, igual que la lee el calculador.
        $iva = $item->iva;

        // Con alícuota gravada el helper devuelve el neto fiscal (ya con los descuentos).
        if (! is_null($iva)
            && $iva->percentage != 'No Gravado'
            && $iva->percentage != 'Exento'
            && $iva->percentage != 0) {
            return false;
        }

        // Sin alícuota, Exento, No Gravado o 0 %: crudo.
        return true;
    }

    /**
     * Valor de una columna para un renglón de presupuesto o pedido online.
     *
     * El nombre y el importe del renglón los arma el propio comprobante (`$document`, un
     * PdfDocumentSource): el presupuesto usa el nombre personalizado y la bonificación, el pedido
     * usa la variante y no tiene bonificación. Todo lo demás se lee del `pivot` con guardas: los
     * renglones no son solo artículos (también promociones, combos y servicios) y no todos
     * declaran los mismos campos.
     *
     * @param string $resolver
     * @param \App\Http\Controllers\Helpers\PdfDocument\PdfDocumentSource $document
     * @param object|null $item Renglón del comprobante (con `pivot`).
     * @param int|null $index Posición del renglón, desde 1.
     * @param mixed $numbers Clase Numbers.
     * @param bool $line_discount Opción del negocio: el precio unitario sale con la bonificación del renglón.
     * @return string|int
     */
    protected static function resolve_document_value($resolver, $document, $item, $index, $numbers, $line_discount = false)
    {
        if ($resolver === 'row_index') {
            return $index;
        }

        if (! $item) {
            return '';
        }

        $pivot = $item->pivot;

        switch ($resolver) {
            case 'document_item_id':
                return $item->id;
            case 'document_item_bar_code':
                return $item->bar_code ?? '';
            case 'document_item_provider_code':
                return $item->provider_code ?? '';
            case 'document_item_name':
                return $document->item_name($item);
            case 'document_item_amount':
                return isset($pivot->amount) ? $numbers::price($pivot->amount) : '';
            case 'document_item_price':
                // Opción del negocio: el unitario con la bonificación del propio renglón (el subtotal ya la resta).
                if ($line_discount) {
                    return isset($pivot->price)
                        ? '$'.$numbers::price(LineDiscountUnitPriceHelper::apply($pivot->price, $pivot->bonus ?? null))
                        : '';
                }
                return isset($pivot->price) ? '$'.$numbers::price($pivot->price) : '';
            case 'document_item_bonus':
                /** Sin bonificación (null o 0) la celda va vacía: "0%" en cada renglón es puro ruido. */
                return (isset($pivot->bonus) && (float) $pivot->bonus != 0)
                    ? $numbers::price($pivot->bonus).'%'
                    : '';
            case 'document_item_notes':
                return isset($pivot->notes) ? (string) $pivot->notes : '';
            case 'document_item_subtotal':
                return '$'.$numbers::price($document->item_subtotal($item));
            case 'document_item_brand_name':
                return self::sale_item_relation_name($item, 'brand');
            case 'document_item_category_name':
                return self::sale_item_relation_name($item, 'category');
            case 'document_item_sub_category_name':
                return self::sale_item_relation_name($item, 'sub_category');
            case 'document_item_provider_name':
                return self::sale_item_relation_name($item, 'provider');
            default:
                /** `document_item_image` cae acá a propósito: la imagen se dibuja, no se escribe. */
                return '';
        }
    }

    /**
     * Devuelve el `name` de una relacion del item de venta, o cadena vacia.
     *
     * Los renglones de una venta no son solo articulos: tambien hay combos, servicios y
     * promociones, que no declaran estas relaciones. Por eso se valida con method_exists()
     * antes de tocar el modelo.
     *
     * @param mixed  $item          Modelo del renglon (Article, Combo, Service, PromocionVinoteca).
     * @param string $relation_name Nombre de la relacion (brand, category, sub_category, provider).
     * @return string
     */
    protected static function sale_item_relation_name($item, $relation_name)
    {
        if (! $item || ! is_object($item)) {
            return '';
        }

        if (! method_exists($item, $relation_name)) {
            return '';
        }

        $related = $item->{$relation_name};

        if (! $related || ! isset($related->name)) {
            return '';
        }

        return (string) $related->name;
    }

    /**
     * Formatea un importe monetario de línea de venta según moneda y letra del comprobante AFIP.
     *
     * @param float $valor_original Importe en la moneda del pivot (USD si moneda_id=2).
     * @param mixed $numbers Clase Numbers.
     * @param bool $es_usd Venta en dólares.
     * @param bool $es_exportacion Factura letra E.
     * @param float $valor_dolar Cotización de la venta.
     * @param int|null $moneda_id Moneda de la venta.
     * @param bool $con_signo Antepone símbolo $ cuando no hay moneda_id explícita.
     * @return string
     */
    protected static function format_sale_monetary_value(
        $valor_original,
        $numbers,
        $es_usd,
        $es_exportacion,
        $valor_dolar,
        $moneda_id,
        $con_signo = true
    ) {
        if ($es_usd && ! $es_exportacion) {
            $valor_mostrar = $valor_original * $valor_dolar;
            $moneda_mostrar = null;
        } else {
            $valor_mostrar = $valor_original;
            $moneda_mostrar = $moneda_id;
        }

        return $numbers::price($valor_mostrar, $con_signo, $moneda_mostrar);
    }

    /**
     * Resuelve el valor de una columna para un artículo del listado (sin pivot de venta).
     *
     * @param string $resolver
     * @param \App\Models\Article $article
     * @param int|null $index
     * @param mixed $numbers Clase Numbers
     * @param mixed $general_helper
     * @param string|int|null $price_type_id Lista de precios para pivot de precio final.
     * @param mixed $user Usuario autenticado (owner) para reglas de listas de precio.
     * @param \App\Models\PriceType|null $fixed_price_type Lista fija del diseño (null = diseño sin lista).
     * @return mixed
     */
    protected static function resolve_article_value($resolver, $article, $index, $numbers, $general_helper, $price_type_id = null, $user = null, $fixed_price_type = null)
    {
        switch ($resolver) {
            case 'article_id':
                return $article->id;
            case 'article_bar_code':
                return $article->bar_code ?? '';
            case 'article_provider_code':
                return $article->provider_code ?? '';
            case 'article_name':
                if ($general_helper) {
                    return $general_helper::article_name($article);
                }
                return $article->name ?? '';
            case 'article_final_price':
                /**
                 * Diseño atado a una lista (misión pdf-articulos-listas-cc): solo el precio de esa
                 * lista; si el artículo no lo tiene la celda queda vacía (nunca final_price ni otra
                 * lista). Sin lista fija sigue la regla de siempre de más abajo.
                 */
                if ($fixed_price_type) {
                    $fixed_price = ArticleTablePdfPriceTypeHelper::final_price_for_fixed_list($article, $user, $fixed_price_type);

                    return is_null($fixed_price) ? '' : '$' . $numbers::price($fixed_price);
                }

                $final_price = self::article_final_price_for_list($article, $price_type_id, $user);

                return '$' . $numbers::price($final_price);
            case 'article_cost':
                if (is_null($article->cost)) {
                    return '';
                }
                return '$' . $numbers::price($article->cost);
            case 'article_stock':
                return $article->stock ?? '';
            case 'article_category_name':
                return $article->category ? $article->category->name : '';
            case 'article_sub_category_name':
                return $article->sub_category ? $article->sub_category->name : '';
            case 'article_brand_name':
                return $article->brand ? $article->brand->name : '';
            case 'article_provider_name':
                if ($article->provider) {
                    return $article->provider->name;
                }
                return '';
            case 'article_iva_percentage':
                if ($article->iva) {
                    return $article->iva->percentage;
                }
                return '';
            case 'article_unit_measure':
                $unit_label = $article->unidad_medida ? $article->unidad_medida->name : '';
                $measure = $article->medida ?? null;
                if ($unit_label && $measure) {
                    return $unit_label . ' ' . $measure;
                }
                return $unit_label ?: ($measure ?? '');
            case 'article_first_image':
                /**
                 * El valor textual va vacío; la imagen se dibuja en ArticleTablePdf.
                 */
                return '';
            default:
                return '';
        }
    }

    /**
     * Precio final de un artículo en PDF tabla: pivot de price_types si hay lista, si no columna general.
     *
     * @param \App\Models\Article $article
     * @param string|int|null   $price_type_id
     * @param mixed             $user
     * @return float
     */
    protected static function article_final_price_for_list($article, $price_type_id, $user)
    {
        if (UserHelper::uses_listas_de_precio($user)) {
            if (! is_null($price_type_id) && $price_type_id !== '') {
                $price_type = $article->relationLoaded('price_types')
                    ? $article->price_types->firstWhere('id', (int) $price_type_id)
                    : null;

                if (is_null($price_type)) {
                    $price_type = $article->price_types()
                        ->where('price_type_id', $price_type_id)
                        ->first();
                }

                if (! is_null($price_type) && isset($price_type->pivot->final_price)) {
                    return (float) $price_type->pivot->final_price;
                }
            }
        }

        return (float) $article->final_price;
    }

    /**
     * Indica si la columna del perfil corresponde a la primera imagen del artículo.
     *
     * @param string $resolver
     * @return bool
     */
    public static function is_article_image_column($resolver)
    {
        return $resolver === 'article_first_image';
    }

    /**
     * Ruta o URL usable por FPDF para la primera imagen del artículo (null si no hay).
     *
     * @param \App\Models\Article $article
     * @return string|null
     */
    public static function article_first_image_path($article)
    {
        if (! $article) {
            return null;
        }

        if (! $article->relationLoaded('images')) {
            $article->load(['images' => function ($query) {
                $query->orderBy('id', 'asc');
            }]);
        }

        $images = $article->images;
        if (! $images || $images->count() < 1) {
            return null;
        }

        $first_image = $images->first();
        /* Nombre de columna fijo (dejo de ser configurable, ver Prompt 01/02 grupo 215) */
        $img_url = $first_image->hosting_url ?? null;

        if (empty($img_url) && isset($first_image->hosting_url)) {
            $img_url = $first_image->hosting_url;
        }
        if (empty($img_url) && isset($first_image->image_url)) {
            $img_url = $first_image->image_url;
        }

        if (config('app.APP_ENV') == 'local' && empty($img_url)) {
            $img_url = 'https://api-colman-prueba.comerciocity.com/public/storage/171699179550596.webp';
        }

        if (empty($img_url)) {
            return null;
        }

        $general_helper = \App\Http\Controllers\Helpers\GeneralHelper::class;

        return $general_helper::pdf_image_path($img_url);
    }

    /**
     * Indica si la columna del perfil corresponde a la imagen del renglón de un comprobante
     * (presupuesto o pedido online).
     *
     * @param string $resolver
     * @return bool
     */
    public static function is_document_image_column($resolver)
    {
        return $resolver === 'document_item_image';
    }

    /**
     * Ruta LOCAL de la primera imagen del renglón de un comprobante (null si no hay o no se puede
     * resolver). Solo los artículos y las promociones de vinoteca tienen `images`; un combo o un
     * servicio devuelven null sin tocar la base.
     *
     * Va por `article_first_image_path()` (que usa GeneralHelper::pdf_image_path) y NUNCA por
     * `getJpgImage()`: esa puede abortar el PDF entero con una .webp que no se convierte.
     *
     * @param object|null $item
     * @return string|null
     */
    public static function document_first_image_path($item)
    {
        if (! $item || ! is_object($item) || ! method_exists($item, 'images')) {
            return null;
        }

        return self::article_first_image_path($item);
    }
}

