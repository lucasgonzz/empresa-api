<?php

namespace App\Services\AsistenteIa;

use App\Http\Controllers\Helpers\asistente_ia\CobroDichoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaVentaIaHelper;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Client;
use Illuminate\Support\Str;

/** Acota la excepción al escalado a una propuesta supervisada que coincide con el pedido. */
final class SimpleWriteRouting
{
    /** Herramientas que pueden resolver una carga ordinaria sin escalar. */
    private const TOOL_TYPES = [
        'proponer_presupuesto' => AiMessageAction::TIPO_PRESUPUESTO,
        'proponer_venta' => AiMessageAction::TIPO_VENTA,
        'proponer_movimiento_de_stock' => AiMessageAction::TIPO_MOVIMIENTO_STOCK,
        'proponer_stock_en_deposito' => AiMessageAction::TIPO_STOCK_DEPOSITO,
    ];

    /** Formas habituales de introducir cantidades pequeñas en voz. */
    private const NUMBER_WORDS = [
        1 => 'un|una|uno', 2 => 'dos', 3 => 'tres', 4 => 'cuatro', 5 => 'cinco',
        6 => 'seis', 7 => 'siete', 8 => 'ocho', 9 => 'nueve', 10 => 'diez',
    ];

    /** @var string Pedido de la persona en minúsculas, conservando medidas y signos. */
    private $original;

    /** @var string Texto normalizado para cotejar nombres y señales de intención. */
    private $request;

    /** @var int Cantidad de herramientas con efectos que se pidieron en el turno. */
    private $writes = 0;

    /** @var bool Si se pidió al menos una herramienta de carga en el turno. */
    private $has_load = false;

    /** @var array<int, bool> Artículos que una búsqueda por texto distinguió inequívocamente en este turno. */
    private $verified_articles = [];

    /**
     * Captura el pedido de la persona antes de que el sistema le agregue notas.
     *
     * @param string $request Texto del último mensaje de la persona.
     */
    public function __construct(string $request)
    {
        $this->original = Str::lower(Str::ascii($request));
        $this->request = CobroDichoIaHelper::normalizar($request);
    }

    /**
     * Identifica alternativas o segundos pedidos explícitos antes de la primera vuelta.
     *
     * @return bool
     */
    public function needs_pro_for_request(): bool
    {
        if (!$this->is_supported_request()) {
            return false;
        }

        // Un nombre como «Sol y Luna» no activa el escalado: requiere una acción o una cantidad nueva.
        return (bool) preg_match('/\b(?:y|tambien|ademas|despues|luego) (?:tambien |ademas |despues )?(?:factur\w*|emit\w*|pasame|mand\w*|envi\w*|export\w*|ajust\w*|sum\w*|rest\w*|carg\w*|registr\w*|vend\w*|presupuest\w*|mov\w*|traslad\w*|cre\w*|program\w*|haceme|generame)\b/', $this->request)
            || (bool) preg_match('/\b(?:y|tambien) (?:\d+|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez) [a-z]{3,}\b/', $this->request)
            || (bool) preg_match('/\b(?:o|cualquiera de|alguno de|entre los dos|no se cual)\b/', $this->request);
    }

    /**
     * Registra el uso de herramientas sin tratar una lectura auxiliar como una segunda carga.
     *
     * @param string $tool Nombre de la herramienta.
     * @param bool $is_read Si el servicio la reconoce como lectura sin efectos.
     * @return void
     */
    public function record_tool(string $tool, bool $is_read): void
    {
        if ($is_read || in_array($tool, ['consultar_opciones_de_carga', 'que_puedo_cargar'], true)) {
            return;
        }

        $this->writes++;
        $this->has_load = $this->has_load || HerramientasDeCarga::es_de_carga($tool);
    }

    /**
     * Evalúa los resultados del lote y decide si las vueltas restantes deben pasar a Pro.
     *
     * @param array $blocks Bloques solicitados por el modelo.
     * @param array $results Respuestas de las herramientas.
     * @param AiConversation $conversation Hilo que contiene la operación.
     * @param AiMessage $message Mensaje al que pertenece la tarjeta.
     * @return bool
     */
    public function needs_pro_after_tools(array $blocks, array $results, AiConversation $conversation, AiMessage $message): bool
    {
        if ($this->has_load && $this->writes > 1) {
            return true;
        }

        // Se vincula cada salida a su solicitud. No se da por válida una tarjeta sin resultado.
        $by_id = array_column($results, null, 'tool_use_id');
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') !== 'tool_use') {
                continue;
            }

            $name = (string) ($block['name'] ?? '');
            $result = $by_id[$block['id'] ?? ''] ?? [];
            $content = $result['content'] ?? null;
            $data = is_string($content) ? json_decode($content, true) : null;
            $input = isset($block['input']) && is_array($block['input']) ? $block['input'] : [];

            if (HerramientasDeCarga::es_de_carga($name)) {
                if (!empty($result['is_error']) || !$this->simple_proposal($name, $input, $data, $conversation, $message)) {
                    return true;
                }
            } elseif ($this->is_supported_request() && $this->has_ambiguous_read($name, $input, $result, $data)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reconoce la intención de carga sin inferir un pedido de escritura de una consulta común.
     *
     * @return bool
     */
    private function is_supported_request(): bool
    {
        return (bool) preg_match('/\b(?:presupuest\w*|vend\w*|venta|cuenta corriente|mov\w*|pas[áa](?:me|le|lo)?|traslad\w*|ajust\w*|sum\w*|rest\w*|quit\w*|fij\w*|dej\w*|carg\w*|poneme|ponel[oa])\b/', $this->request)
            && !preg_match('/^(?:cuanto|cual|como|cuando|donde|quien)\b/', $this->request);
    }

    /**
     * Distingue sugerencias de parecido de una lista común de productos o depósitos.
     *
     * @param string $name Herramienta usada.
     * @param array $input Argumentos que envió el modelo.
     * @param array $result Respuesta de la herramienta con su estado técnico.
     * @param mixed $data Datos de negocio, si hubo JSON.
     * @return bool
     */
    private function has_ambiguous_read(string $name, array $input, array $result, $data): bool
    {
        if (!in_array($name, ['consultar_stock_de_articulos', 'consultar_clientes', 'consultar_stock_por_deposito'], true)) {
            return false;
        }
        if (!empty($result['is_error']) || !empty($data['parecidos']) || !empty($data['faltan']) || !empty($data['error'])) {
            return true;
        }

        if ($name === 'consultar_clientes' && is_array($data) && count($data) > 1) {
            // Si lo escrito no identifica un único renglón, la lista ofrece alternativas reales.
            $matches = array_filter($data, function ($contact) {
                return is_array($contact) && $this->mentions_customer_name((string) ($contact['cliente'] ?? ''));
            });
            return count($matches) !== 1;
        }

        // Dos artículos que encajan con lo dicho siguen siendo ambiguos; otra medida no cuenta.
        if ($name === 'consultar_stock_de_articulos') {
            $compatible_id = null;
            foreach (($data['articulos'] ?? $data ?? []) as $item) {
                if (!is_array($item) || empty($item['id'])
                    || !$this->mentions_article($item['nombre'] ?? '', $item['codigo'] ?? null, $item['codigo_proveedor'] ?? null)) {
                    continue;
                }
                if ($compatible_id !== null) {
                    return true;
                }
                $compatible_id = (int) $item['id'];
            }
            // Un ID pedido por el propio modelo no demuestra por sí mismo que encontró lo que se dictó.
            if ($compatible_id !== null && !empty($input['busqueda']) && empty($input['articulo_id']) && empty($data['hay_mas'])) {
                $this->verified_articles[$compatible_id] = true;
            }

            return count($this->verified_articles) > 1;
        }

        return false;
    }

    /**
     * Verifica que la salida sea una tarjeta pendiente propia y de una carga simple.
     *
     * @param string $name Herramienta de carga.
     * @param array $input Argumentos que envió el modelo.
     * @param mixed $data Datos de negocio de la herramienta.
     * @param AiConversation $conversation Hilo que contiene la operación.
     * @param AiMessage $message Mensaje al que pertenece la tarjeta.
     * @return bool
     */
    private function simple_proposal(string $name, array $input, $data, AiConversation $conversation, AiMessage $message): bool
    {
        $type = self::TOOL_TYPES[$name] ?? null;
        if ($type === null || !$this->is_supported_request() || ($data['ok'] ?? null) !== true || empty($data['tarjeta_id'])
            || !empty($data['error']) || !empty($data['faltan']) || !empty($data['opciones'])
            || !empty($data['reemplazo']) || !empty($data['confirmada_parecida']) || !empty($data['articulo_elegido'])) {
            return false;
        }

        $action = AiMessageAction::query()
            ->whereKey((int) $data['tarjeta_id'])
            ->where('user_id', $conversation->user_id)
            ->where('ai_conversation_id', $conversation->id)
            ->where('ai_message_id', $message->id)
            ->where('tipo', $type)
            ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
            ->first();
        // El aviso fijo del presupuesto sólo describe qué efectos tendrá su confirmación.
        if (!$action || !empty($input['reemplaza_a'])
            || ($type !== AiMessageAction::TIPO_PRESUPUESTO && !empty($action->presentacion['aviso']))) {
            return false;
        }

        if ($type === AiMessageAction::TIPO_VENTA || $type === AiMessageAction::TIPO_PRESUPUESTO) {
            return $this->simple_sale_or_budget($action, $input);
        }

        return $this->simple_stock($action, $input);
    }

    /**
     * Acepta un renglón estándar con cliente, artículo, cantidad y sucursal reconocibles.
     *
     * @param AiMessageAction $action Tarjeta ya validada por el servidor.
     * @param array $input Argumentos que envió el modelo.
     * @return bool
     */
    private function simple_sale_or_budget(AiMessageAction $action, array $input): bool
    {
        $is_sale = $action->tipo === AiMessageAction::TIPO_VENTA;
        $payload = $action->datos['payload'] ?? [];
        $items = $payload[$is_sale ? 'items' : 'articles'] ?? [];
        $item = $items[0] ?? [];
        $sent = $input['items'][0] ?? [];

        if (count($items) !== 1 || !empty($payload['discounts']) || !empty($payload['promocion_vinotecas'])
            || !empty($payload['observations']) || !empty($sent['precio_unitario']) || !empty($sent['descuento_porcentaje'])
            || !empty($input['lista_de_precios']) || !empty($input['fecha_entrega']) || !empty($item['presentacion'])
            || (float) ($item['unidades_individuales'] ?? 0) > 1 || !empty($item['discount']) || !empty($item['price_vender_personalizado'])
            || !empty($payload['save_afip_ticket']) || empty($payload['client_id'])) {
            return false;
        }

        if (($is_sale && (($action->datos['resumen']['cobro'] ?? null) !== PropuestaVentaIaHelper::COBRO_CUENTA_CORRIENTE
            || !CobroDichoIaHelper::dice_cuenta_corriente(' ' . $this->request . ' ')))
            || (!$is_sale && !preg_match('/\bpresupuest\w*\b/', $this->request))) {
            return false;
        }

        // Se reutilizan nombre y códigos del renglón resultante, sin volver a buscar candidatos.
        $contact = Client::query()->where('user_id', $action->user_id)
            ->find((int) $payload['client_id'], ['id', 'name', 'cuit']);
        if ($contact === null || !$this->mentions_customer($contact, (int) $action->user_id)) {
            return false;
        }

        // El presupuesto no guarda códigos en todos los payloads. Sólo se leen para pedidos por código.
        $barcode = $item['bar_code'] ?? null;
        $provider_code = $item['provider_code'] ?? null;
        if (!$is_sale && !$this->mentions_article($item['name'] ?? '', null, null)
            && preg_match('/\b(?:codigo|cod)\b/', $this->request)) {
            $product = Article::query()->where('user_id', $action->user_id)->find((int) ($item['id'] ?? 0), ['id', 'bar_code', 'provider_code']);
            $barcode = $product->bar_code ?? null;
            $provider_code = $product->provider_code ?? null;
        }

        return $this->valid_article_selection($item['id'] ?? 0, $item['name'] ?? '', $barcode, $provider_code)
            && $this->mentions_quantity($item['amount'] ?? null, $item['name'] ?? '', false, $barcode, $provider_code)
            && $this->mentions_branches((int) $action->user_id, [(int) ($payload['address_id'] ?? 0)]);
    }

    /**
     * Acepta mover un artículo entre dos depósitos, o aplicar un ajuste ordinario en uno.
     *
     * @param AiMessageAction $action Tarjeta ya validada por el servidor.
     * @param array $input Argumentos que envió el modelo.
     * @return bool
     */
    private function simple_stock(AiMessageAction $action, array $input): bool
    {
        $expected = $action->datos['esperado'] ?? [];
        if (empty($expected['article_id']) || !empty($expected['permite_negativo']) || !empty($input['observaciones'])
            || !empty($input['los_demas_en_cero']) || !empty($input['permitir_negativo'])) {
            return false;
        }

        $is_move = $action->tipo === AiMessageAction::TIPO_MOVIMIENTO_STOCK;
        $mode = (string) ($expected['modo'] ?? '');
        if ($is_move) {
            $from = (int) ($expected['from_address_id'] ?? 0);
            $to = (int) ($expected['to_address_id'] ?? 0);
            if (!$from || !$to || $from === $to || (float) ($expected['cantidad'] ?? 0) <= 0
                || !preg_match('/\b(?:pas\w*|mov\w*|traslad\w*|transfer\w*)\b/', $this->request)) {
                return false;
            }
            $branches = [$from, $to];
        } else {
            if (!$this->mentions_stock_mode($mode) || (float) ($expected['final'] ?? -1) < 0) {
                return false;
            }
            $branches = [(int) ($expected['address_id'] ?? 0)];
        }

        $article = Article::query()->where('user_id', $action->user_id)
            ->find((int) $expected['article_id'], ['id', 'name', 'provider_code', 'bar_code', 'presentacion', 'unidades_individuales']);

        return $article !== null && empty($article->presentacion) && (float) $article->unidades_individuales <= 1
            && $this->valid_article_selection($article->id, $article->name, $article->bar_code, $article->provider_code)
            && $this->mentions_quantity($expected['cantidad'] ?? null, $article->name, $mode === 'fijar', $article->bar_code, $article->provider_code)
            && $this->mentions_branches((int) $action->user_id, $branches, $is_move);
    }

    /**
     * Un nombre escrito tiene que ser completo y único. Un identificador etiquetado también alcanza.
     *
     * @param Client $contact Cliente resuelto por la herramienta.
     * @param int $owner_id Negocio dueño.
     * @return bool
     */
    private function mentions_customer(Client $contact, int $owner_id): bool
    {
        $tax_id = preg_replace('/\D+/', '', (string) $contact->cuit);
        if (strlen($tax_id) === 11) {
            $formatted = substr($tax_id, 0, 2) . '-' . substr($tax_id, 2, 8) . '-' . substr($tax_id, 10);
            if ($this->mentions('cuit ' . $tax_id) || $this->mentions('cuit ' . $formatted)) {
                return Client::query()->where('user_id', $owner_id)->whereIn('cuit', [$tax_id, $formatted])->limit(2)->pluck('id')->count() === 1;
            }
        }
        if ($this->mentions('id de cliente ' . $contact->id) || $this->mentions('cliente id ' . $contact->id)) {
            return true;
        }

        return $this->mentions_customer_name($contact->name)
            && Client::query()->where('user_id', $owner_id)->where('name', $contact->name)->limit(2)->pluck('id')->count() === 1;
    }

    /**
     * Exige el nombre completo, delimitado por el resto del pedido y no por un apellido faltante.
     *
     * @param string $name Nombre guardado para el cliente.
     * @return bool
     */
    private function mentions_customer_name(string $name): bool
    {
        $normalized = CobroDichoIaHelper::normalizar($name);
        $number = implode('|', self::NUMBER_WORDS);
        $end = '(?:$| (?=\d|en\b|desde\b|sucursal\b|de (?:la sucursal|\d|(?:' . $number . ')\b)|a cuenta corriente\b))';
        return $normalized !== '' && (bool) preg_match('/\b' . preg_quote($normalized, '/') . $end . '/', $this->request);
    }

    /**
     * Tanto por nombre como por ID, verifica que el artículo surgió del pedido o de una búsqueda unívoca.
     *
     * @param int $id ID del artículo guardado en la propuesta.
     * @param string $name Nombre del artículo.
     * @param string|null $barcode Código de barras.
     * @param string|null $provider_code Código de proveedor.
     * @return bool
     */
    private function valid_article_selection(int $id, string $name, ?string $barcode, ?string $provider_code): bool
    {
        if (!$this->mentions_article($name, $barcode, $provider_code)) {
            return false;
        }

        $normalized = CobroDichoIaHelper::normalizar($name);
        $single_word_plural = strpos($normalized, ' ') === false
            && ($this->mentions($normalized . 's') || $this->mentions($normalized . 'es'));

        return isset($this->verified_articles[$id])
            || $this->mentions($name) || $single_word_plural
            || $this->mentions((string) $barcode) || $this->mentions((string) $provider_code);
    }

    /**
     * Exige que el verbo confirme la operación pedida y no confunda un delta con stock final.
     *
     * @param string $mode Modo guardado por el servidor.
     * @return bool
     */
    private function mentions_stock_mode(string $mode): bool
    {
        $verbs = [
            'sumar' => 'sum\w*|agreg\w*|aument\w*|ingres\w*|increment\w*',
            'restar' => 'rest\w*|quit\w*|sac\w*|descont\w*|reduc\w*',
            'fijar' => 'fij\w*|dej\w*|pon\w*|establec\w*',
        ];

        return isset($verbs[$mode]) && (bool) preg_match('/\b(?:' . $verbs[$mode] . ')\b/', $this->request);
    }

    /**
     * Coteja el artículo con el nombre o código dictados, y las medidas que ambos especifican.
     *
     * @param string $name Nombre del artículo que quedó en la tarjeta.
     * @param string|null $barcode Código de barras.
     * @param string|null $provider_code Código del proveedor.
     * @return bool
     */
    private function mentions_article(string $name, ?string $barcode, ?string $provider_code): bool
    {
        if (!$this->compatible_measures($name)) {
            return false;
        }
        if ($this->mentions((string) $barcode) || $this->mentions((string) $provider_code)) {
            return true;
        }

        // Se conserva un plural común y se descarta una presentación explícitamente distinta.
        $product = $this->product_pattern($name, null, null);
        if (!preg_match('/\b(?:' . $product . ')\b/', $this->request)) {
            return false;
        }
        $variants = 'chic[oa]|median[oa]|grande|reforzad[oa]|delgad[oa]|grues[oa]|negr[oa]|blanc[oa]';
        if (preg_match('/\b(?:' . $product . ') (' . $variants . ')s?\b/', $this->request, $requested)) {
            return (bool) preg_match('/\b' . $requested[1] . 's?\b/', CobroDichoIaHelper::normalizar($name));
        }

        return true;
    }

    /**
     * No acepta una medida incompatible que se haya resuelto por ID, como chapa de 6 m por 3,50 m.
     *
     * @param string $name Nombre real del artículo.
     * @return bool
     */
    private function compatible_measures(string $name): bool
    {
        // En una dimensión compuesta se compara la expresión completa (2x1,5 contra 2x2,5).
        $dimension = '/\b\d+(?:[.,]\d+)?\s*x\s*\d+(?:[.,]\d+)?\b/i';
        $name = Str::lower(Str::ascii($name));
        if (preg_match($dimension, $this->original, $requested) && preg_match($dimension, $name, $stored)) {
            return CobroDichoIaHelper::normalizar(preg_replace('/\s+/', '', $requested[0]))
                === CobroDichoIaHelper::normalizar(preg_replace('/\s+/', '', $stored[0]));
        }

        // Una medida suelta con unidad alcanza para descartar el artículo de otra medida.
        $measure = '/\b(\d+(?:[.,]\d+)?)\s*(mm|cm|m(?:ts?|etros?)?)\b/i';
        if (preg_match_all($measure, $this->original, $requested, PREG_SET_ORDER) && preg_match_all($measure, $name, $stored, PREG_SET_ORDER)) {
            foreach ($requested as $left) {
                foreach ($stored as $right) {
                    if (rtrim($left[2], 's') === rtrim($right[2], 's')
                        && (float) str_replace(',', '.', $left[1]) === (float) str_replace(',', '.', $right[1])) {
                        return true;
                    }
                }
            }
            return false;
        }

        return true;
    }

    /**
     * Coteja la cantidad junto al producto, sin tomar las medidas o «un presupuesto» por unidades.
     *
     * @param mixed $quantity Cantidad de servidor.
     * @param string $name Nombre del producto.
     * @param bool $is_fixed_stock Si se espera la forma «dejá el artículo en 4».
     * @param string|null $barcode Código de barras, si figura en el registro.
     * @param string|null $provider_code Código del proveedor, si figura en el registro.
     * @return bool
     */
    private function mentions_quantity($quantity, string $name, bool $is_fixed_stock, ?string $barcode, ?string $provider_code): bool
    {
        if (!is_numeric($quantity)) {
            return false;
        }

        $quantity = (float) $quantity;
        $words = $quantity === (float) (int) $quantity ? (self::NUMBER_WORDS[(int) $quantity] ?? '') : '';
        $number = str_replace('\.', '[.,]', preg_quote((string) $quantity, '/'));
        $amount = '(?:(?<![a-z0-9.,])' . $number . '(?!\d|[.,]\d)' . ($words === '' ? '' : '|\b(?:' . $words . ')\b') . ')';
        $article = '\b(?:' . $this->product_pattern($name, $barcode, $provider_code) . ')\b';
        $spoken = preg_replace('/[^a-z0-9., ]+/', ' ', $this->original);
        $spoken = preg_replace('/\s+/', ' ', $spoken);

        if ($is_fixed_stock) {
            return (bool) preg_match('/' . $article . '.{0,80}?\ben ' . $amount . '(?![a-z0-9])/', $spoken);
        }

        return (bool) preg_match('/' . $amount . ' (?:m(?:ts?|etros?)? |cm |kg |kilos? |unidades? |piezas? )?(?:de )?(?:codigo )?' . $article . '/', $spoken);
    }

    /**
     * Obtiene un patrón acotado de producto para coincidencias literales y plurales simples.
     *
     * @param string $name Nombre del producto.
     * @param string|null $barcode Código de barras.
     * @param string|null $provider_code Código de proveedor.
     * @return string
     */
    private function product_pattern(string $name, ?string $barcode, ?string $provider_code): string
    {
        $first = explode(' ', CobroDichoIaHelper::normalizar($name))[0];
        $forms = strlen($first) >= 3 ? [preg_quote($first, '/') . '(?:s|es)?'] : [];
        foreach ([$barcode, $provider_code] as $code) {
            if (trim((string) $code) !== '') {
                $forms[] = preg_quote(CobroDichoIaHelper::normalizar($code), '/');
            }
        }

        return $forms ? implode('|', $forms) : '(?!)';
    }

    /**
     * Verifica sucursal, y para un traslado también la dirección expresada por la persona.
     *
     * @param int $owner_id Negocio dueño.
     * @param array $branch_ids Sucursales aplicadas por la herramienta.
     * @param bool $is_move Si el pedido especifica origen y destino.
     * @return bool
     */
    private function mentions_branches(int $owner_id, array $branch_ids, bool $is_move = false): bool
    {
        $branch_ids = array_filter($branch_ids);
        if (count($branch_ids) === 0) {
            return true;
        }

        $branches = Address::query()->where('user_id', $owner_id)->whereIn('id', $branch_ids)->get()->keyBy('id');
        if ($branches->count() !== count($branch_ids)) {
            return false;
        }

        $request = str_replace(' pasaje ', ' pje ', ' ' . $this->request . ' ');
        $names = [];
        foreach ($branch_ids as $id) {
            $name = ' ' . CobroDichoIaHelper::normalizar($branches[$id]->street) . ' ';
            $name = trim(str_replace(' pasaje ', ' pje ', $name));
            $name = preg_replace('/^(?:local|sucursal|deposito) /', '', $name);
            if ($name === '') {
                return false;
            }
            $names[] = preg_quote(rtrim($name, 's'), '/') . 's?\b';
        }

        if (!$is_move) {
            return (bool) preg_match('/\b' . $names[0] . '/', $request);
        }

        $label = '(?:(?:el|la|local|sucursal|deposito) ){0,2}';
        return (bool) preg_match('/\b(?:desde|de|del) ' . $label . $names[0]
            . '.{0,80}?\b(?:a|al|hacia|para) ' . $label . $names[1] . '/', $request);
    }

    /**
     * Busca una frase normalizada completa, sin confundirla con un fragmento de otra palabra.
     *
     * @param string $phrase Nombre, código o identificador.
     * @return bool
     */
    private function mentions(string $phrase): bool
    {
        $normalized = CobroDichoIaHelper::normalizar($phrase);
        return $normalized !== '' && strpos(' ' . $this->request . ' ', ' ' . $normalized . ' ') !== false;
    }
}
