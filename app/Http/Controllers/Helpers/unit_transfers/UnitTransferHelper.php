<?php

namespace App\Http\Controllers\Helpers\unit_transfers;

use App\Http\Controllers\Helpers\address\SucursalVigenteHelper;
use App\Http\Controllers\Helpers\DepositMovementHelper;
use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Address;
use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\ConceptoStockMovement;
use App\Models\DepositMovement;
use App\Models\DepositMovementStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Transferencias entre unidades (mision transferencias-entre-unidades, c2): el pedido, el listado, el detalle, lo que esta "en
 * camino" y las piezas comunes de los helpers de envio y recepcion.
 *
 * Una transferencia es un `DepositMovement` con `transfer_status` no nulo (pedido -> en_transito -> recibido |
 * recibido_con_diferencias | rechazado). Se reusa la tabla, el numero, el pivote de articulos y el motor de stock y lotes. Lo
 * enviado y todavia no resuelto vive en `deposit_movement_lines`, no en un deposito virtual.
 *
 * Los errores de negocio se lanzan como `\DomainException` (el codigo 404 marca "no existe"); el controlador los traduce.
 */
class UnitTransferHelper
{
    /** Estados de una transferencia. */
    const PEDIDO = 'pedido';
    const EN_TRANSITO = 'en_transito';
    const RECIBIDO = 'recibido';
    const RECIBIDO_CON_DIFERENCIAS = 'recibido_con_diferencias';
    const RECHAZADO = 'rechazado';

    /** Conceptos de movimiento de stock. */
    const CONCEPTO_ENVIO = 'Envio a otra unidad';
    const CONCEPTO_RECEPCION = 'Recepcion de otra unidad';
    const CONCEPTO_DEVOLUCION = 'Devolucion de envio a otra unidad';

    /** Textos de los 422 que comparten varios helpers. */
    const MSG_NO_ENCONTRADA = 'No se encontró la transferencia.';
    const MSG_DEPOSITO_AJENO = 'El depósito elegido no existe o no es de este negocio.';
    const MSG_ORIGEN_IGUAL_DESTINO = 'El depósito de origen y el de destino tienen que ser distintos.';
    const MSG_SIN_ARTICULOS = 'Agregá al menos un artículo con cantidad mayor a cero.';
    const MSG_ARTICULO_AJENO = 'Hay artículos que no son de este negocio.';
    const MSG_SOLO_PEDIDO = 'Sólo se puede borrar una transferencia que todavía no se envió.';
    const MSG_ORIGEN_ELIMINADO = 'El depósito de origen ya no existe (se eliminó la sucursal): no se puede devolver la mercadería ahí.';

    /**
     * Crea un pedido: no mueve stock, toma el siguiente `num` del dueño y fotografia la unidad de cada deposito.
     *
     * @param int $owner_id  Dueño del comercio.
     * @param int $user_id  Usuario que lo crea (dueño o empleado).
     * @param array $data  from_address_id, to_address_id, notes, articles: [{id, pivot: {amount, article_variant_id}}].
     * @return \App\Models\DepositMovement
     * @throws \DomainException  Con el texto de la regla incumplida.
     */
    public static function crear($owner_id, $user_id, $data)
    {
        $from_id = isset($data['from_address_id']) ? (int) $data['from_address_id'] : 0;
        $to_id = isset($data['to_address_id']) ? (int) $data['to_address_id'] : 0;

        if ($from_id > 0 && $from_id === $to_id) {
            throw new \DomainException(self::MSG_ORIGEN_IGUAL_DESTINO, 422);
        }

        // Los dos depositos tienen que ser sucursales vigentes de este dueño (no de otro, ni eliminadas).
        if (!SucursalVigenteHelper::existe($from_id, $owner_id) || !SucursalVigenteHelper::existe($to_id, $owner_id)) {
            throw new \DomainException(self::MSG_DEPOSITO_AJENO, 422);
        }

        $articles = self::articulos_del_pedido($owner_id, isset($data['articles']) ? $data['articles'] : []);

        return DB::transaction(function () use ($owner_id, $user_id, $data, $from_id, $to_id, $articles) {

            $movement = DepositMovement::create([
                'num'                        => self::siguiente_numero($owner_id, 'num'),
                'from_address_id'            => $from_id,
                'to_address_id'              => $to_id,
                'deposit_movement_status_id' => self::id_de_estado_fijo('En proceso'),
                'employee_id'                => null,
                'recibido_at'                => null,
                'notes'                      => isset($data['notes']) ? $data['notes'] : null,
                'user_id'                    => $owner_id,
                'transfer_status'            => self::PEDIDO,
                'from_business_unit_id'      => Address::where('id', $from_id)->value('business_unit_id'),
                'to_business_unit_id'        => Address::where('id', $to_id)->value('business_unit_id'),
            ]);

            (new DepositMovementHelper($movement))->attach_articles($articles);

            return $movement;
        });
    }

    /**
     * Valida y normaliza los articulos de un pedido: cantidades mayores a cero, articulos (y variantes) del dueño.
     *
     * @param int $owner_id
     * @param array $articles  Lista de {id, pivot: {amount, article_variant_id}}.
     * @return array  Lista normalizada para `DepositMovementHelper::attach_articles`.
     * @throws \DomainException
     */
    protected static function articulos_del_pedido($owner_id, $articles)
    {
        $normalizados = [];

        foreach ((array) $articles as $article) {

            $amount = isset($article['pivot']['amount']) ? (float) $article['pivot']['amount'] : 0;

            // Un renglon en cero no cuenta: se descarta.
            if ($amount <= 0) {
                continue;
            }

            $variant_id = isset($article['pivot']['article_variant_id']) ? (int) $article['pivot']['article_variant_id'] : 0;
            $article_id = isset($article['id']) ? (int) $article['id'] : 0;

            if ($article_id <= 0 || !Article::where('id', $article_id)->where('user_id', $owner_id)->exists()) {
                throw new \DomainException(self::MSG_ARTICULO_AJENO, 422);
            }

            if ($variant_id > 0 && !ArticleVariant::where('id', $variant_id)->where('article_id', $article_id)->exists()) {
                throw new \DomainException(self::MSG_ARTICULO_AJENO, 422);
            }

            // Un articulo con variantes se pide siempre por variante: sin ella el motor no sabria que variante mover.
            if ($variant_id <= 0 && ArticleVariant::where('article_id', $article_id)->exists()) {
                throw new \DomainException('Elegí la variante de «'.self::nombre_de_articulo($article_id).'».', 422);
            }

            $normalizados[] = [
                'id'    => $article_id,
                'pivot' => ['amount' => $amount, 'article_variant_id' => $variant_id > 0 ? $variant_id : null],
            ];
        }

        if (count($normalizados) === 0) {
            throw new \DomainException(self::MSG_SIN_ARTICULOS, 422);
        }

        return $normalizados;
    }

    /**
     * Busca una transferencia del dueño (cruzada con el dueño, nunca por id suelto). Con `$bloquear` toma el candado de la fila
     * (hay que estar dentro de una transaccion): dos clics seguidos se serializan.
     *
     * @param int $owner_id
     * @param int $id
     * @param bool $bloquear
     * @return \App\Models\DepositMovement
     * @throws \DomainException  404 si no existe, es de otro dueño o es un movimiento comun.
     */
    public static function buscar($owner_id, $id, $bloquear = false)
    {
        $query = DepositMovement::where('id', (int) $id)->where('user_id', $owner_id)->whereNotNull('transfer_status');

        if ($bloquear) {
            $query->lockForUpdate();
        }

        $movement = $query->first();

        if (is_null($movement)) {
            throw new \DomainException(self::MSG_NO_ENCONTRADA, 404);
        }

        return $movement;
    }

    /**
     * Borra un pedido (sin enviar): nada que devolver porque nunca movio stock.
     *
     * @param int $owner_id
     * @param int $id
     * @return void
     * @throws \DomainException
     */
    public static function borrar($owner_id, $id)
    {
        DB::transaction(function () use ($owner_id, $id) {

            $movement = self::buscar($owner_id, $id, true);

            if ($movement->transfer_status !== self::PEDIDO) {
                throw new \DomainException(self::MSG_SOLO_PEDIDO, 422);
            }

            $movement->articles()->sync([]);
            $movement->delete();
        });
    }

    /**
     * Listado de transferencias. Abiertas (por defecto) = pedido, en camino o con algun faltante pendiente, sin fecha; cerradas =
     * el resto, dentro de un rango (por defecto los ultimos 30 dias).
     *
     * @param int $owner_id
     * @param array $filtros  estado ('abiertas'|'cerradas'), desde y hasta ('Y-m-d', solo en cerradas).
     * @return \Illuminate\Support\Collection  Transferencias con sus renglones, depositos y unidades.
     */
    public static function listar($owner_id, $filtros = [])
    {
        $cerradas = isset($filtros['estado']) && $filtros['estado'] === 'cerradas';

        $query = DepositMovement::where('user_id', $owner_id)
            ->whereNotNull('transfer_status')
            ->with('lines', 'from_address', 'to_address', 'from_business_unit', 'to_business_unit')
            ->orderBy('id', 'DESC');

        // Una transferencia con un faltante pendiente sigue abierta aunque ya se haya recibido.
        $con_faltante = function ($q) {
            $q->select(DB::raw(1))->from('deposit_movement_lines')
                ->whereColumn('deposit_movement_lines.deposit_movement_id', 'deposit_movements.id')
                ->where('deposit_movement_lines.missing_amount', '>', 0);
        };

        if ($cerradas) {

            $desde = !empty($filtros['desde']) ? $filtros['desde'] : Carbon::now()->subDays(30)->format('Y-m-d');
            $hasta = !empty($filtros['hasta']) ? $filtros['hasta'] : Carbon::now()->format('Y-m-d');

            $query->whereNotIn('transfer_status', [self::PEDIDO, self::EN_TRANSITO])
                ->whereNotExists($con_faltante)
                ->whereDate('created_at', '>=', $desde)
                ->whereDate('created_at', '<=', $hasta);

        } else {

            $query->where(function ($q) use ($con_faltante) {
                $q->whereIn('transfer_status', [self::PEDIDO, self::EN_TRANSITO])->orWhereExists($con_faltante);
            });
        }

        return $query->get();
    }

    /**
     * Detalle de una transferencia: el movimiento con sus articulos pedidos, depositos, unidades y renglones enviados (con el
     * nombre del articulo, el codigo del lote y su vencimiento).
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\DepositMovement
     * @throws \DomainException
     */
    public static function detalle($owner_id, $id)
    {
        $movement = self::buscar($owner_id, $id);

        $movement->load('articles', 'from_address', 'to_address', 'from_business_unit', 'to_business_unit');

        $lines = DB::table('deposit_movement_lines')
            ->leftJoin('articles', 'articles.id', '=', 'deposit_movement_lines.article_id')
            ->leftJoin('article_lots', 'article_lots.id', '=', 'deposit_movement_lines.article_lot_id')
            ->where('deposit_movement_lines.deposit_movement_id', $movement->id)
            ->orderBy('deposit_movement_lines.id')
            ->select(
                'deposit_movement_lines.*',
                'articles.name as article_name',
                'article_lots.code as lot_code',
                'article_lots.expiration_date as expiration_date'
            )
            ->get();

        $movement->setRelation('lines', $lines);

        // Las resoluciones de faltantes se ven aca (el remito de recepcion no cambia al resolverlas).
        $movement->load('differences');

        return $movement;
    }

    /**
     * Lo que esta "en camino": por articulo, variante y lote, la suma de lo enviado de las transferencias en transito mas los
     * faltantes pendientes del resto.
     *
     * @param int $owner_id
     * @return array  Lista de {article_id, article_name, article_variant_id, article_lot_id, lot_code, amount} (amount > 0).
     */
    public static function en_camino($owner_id)
    {
        $filas = DB::table('deposit_movement_lines')
            ->join('deposit_movements', 'deposit_movements.id', '=', 'deposit_movement_lines.deposit_movement_id')
            ->leftJoin('articles', 'articles.id', '=', 'deposit_movement_lines.article_id')
            ->leftJoin('article_lots', 'article_lots.id', '=', 'deposit_movement_lines.article_lot_id')
            ->where('deposit_movements.user_id', $owner_id)
            ->whereNotNull('deposit_movements.transfer_status')
            ->select(
                'deposit_movement_lines.article_id',
                'deposit_movement_lines.article_variant_id',
                'deposit_movement_lines.article_lot_id',
                'deposit_movement_lines.sent_amount',
                'deposit_movement_lines.missing_amount',
                'deposit_movements.transfer_status',
                'articles.name as article_name',
                'article_lots.code as lot_code'
            )
            ->get();

        $grupos = [];

        foreach ($filas as $fila) {

            // En transito cuenta lo enviado; en el resto, solo lo que falta resolver.
            $cantidad = $fila->transfer_status === self::EN_TRANSITO ? (float) $fila->sent_amount : (float) $fila->missing_amount;

            if ($cantidad <= 0) {
                continue;
            }

            $clave = $fila->article_id.':'.(int) $fila->article_variant_id.':'.(int) $fila->article_lot_id;

            if (!isset($grupos[$clave])) {
                $grupos[$clave] = [
                    'article_id'         => (int) $fila->article_id,
                    'article_name'       => $fila->article_name,
                    'article_variant_id' => is_null($fila->article_variant_id) ? null : (int) $fila->article_variant_id,
                    'article_lot_id'     => is_null($fila->article_lot_id) ? null : (int) $fila->article_lot_id,
                    'lot_code'           => $fila->lot_code,
                    'amount'             => 0,
                ];
            }

            $grupos[$clave]['amount'] = round($grupos[$clave]['amount'] + $cantidad, 2);
        }

        return array_values($grupos);
    }

    /**
     * Siguiente numero correlativo por dueño de una columna de `deposit_movements` (`num`, `shipping_note_number` o
     * `receipt_note_number`). Toma el candado de la fila del dueño en `users` (mismo patron que `Controller::num`): con la tabla
     * vacia el maximo no bloquea nada y dos hilos podrian sacar el mismo numero. Hay que estar dentro de una transaccion.
     *
     * @param int $owner_id
     * @param string $columna
     * @return int
     */
    public static function siguiente_numero($owner_id, $columna)
    {
        DB::table('users')->where('id', $owner_id)->lockForUpdate()->first();

        return (int) DepositMovement::where('user_id', $owner_id)->max($columna) + 1;
    }

    /**
     * Id del estado fijo del sistema (user_id nulo) por nombre, o 0 si la base no lo tiene (la columna no admite null).
     *
     * @param string $nombre  'En proceso' o 'Recibido'.
     * @return int
     */
    public static function id_de_estado_fijo($nombre)
    {
        $id = DepositMovementStatus::whereNull('user_id')->where('name', $nombre)->orderBy('id')->value('id');

        return is_null($id) ? 0 : (int) $id;
    }

    /**
     * Nombre de un articulo para los mensajes («Cucurucho»), o un texto generico si ya no existe.
     *
     * @param int $article_id
     * @return string
     */
    public static function nombre_de_articulo($article_id)
    {
        $name = Article::where('id', $article_id)->value('name');

        return is_null($name) ? 'el artículo' : $name;
    }

    /**
     * Cantidad como texto sin ceros de mas ("90", "2.5").
     *
     * @param float $cantidad
     * @return string
     */
    public static function formatear_cantidad($cantidad)
    {
        $texto = number_format((float) $cantidad, 2, '.', '');

        return rtrim(rtrim($texto, '0'), '.');
    }

    /**
     * Mueve stock de un lado de la transferencia con el motor de stock y lotes (sin tocarlo): una salida es un monto negativo del
     * origen y una entrada un monto positivo al destino. Crea el concepto si la base todavia no lo tiene.
     *
     * @param \App\Models\DepositMovement $movement
     * @param int $article_id
     * @param int|null $variant_id
     * @param float $amount  Con signo: negativo = salida del deposito, positivo = entrada.
     * @param int $address_id  Deposito de la salida o de la entrada.
     * @param string $concepto  Una de las constantes CONCEPTO_*.
     * @param array $lots  Lotes explicitos: lista de ['article_lot_id' => id, 'amount' => cantidad positiva]. Vacio = FEFO / sin lotes.
     * @param string|null $observations
     * @return \App\Models\StockMovement
     * @throws \DomainException  Si el motor no movio nada (sucursal inexistente).
     */
    public static function mover_stock($movement, $article_id, $variant_id, $amount, $address_id, $concepto, $lots = [], $observations = null)
    {
        if (!ConceptoStockMovement::where('name', $concepto)->exists()) {
            ConceptoStockMovement::forceCreate(['name' => $concepto]);
        }

        $data = [
            'model_id'                     => $article_id,
            'amount'                       => $amount,
            'deposit_movement_id'          => $movement->id,
            'concepto_stock_movement_name' => $concepto,
            'observations'                 => $observations,
        ];

        if ($amount < 0) {
            $data['from_address_id'] = $address_id;
        } else {
            $data['to_address_id'] = $address_id;
        }

        if (!empty($variant_id)) {
            $data['article_variant_id'] = $variant_id;
        }

        if (count($lots) > 0) {
            $data['lots'] = $lots;
        }

        $stock_movement = (new StockMovementController())->crear($data);

        if (is_null($stock_movement)) {
            throw new \DomainException('No se pudo mover el stock de «'.self::nombre_de_articulo($article_id).'»: revisá que el depósito exista.', 422);
        }

        return $stock_movement;
    }

    /**
     * Exige que un lote tenga saldo suficiente en un deposito para sacar una cantidad: lee el saldo bajo `lockForUpdate` (dos
     * envios simultaneos se serializan) y, si no alcanza, lanza el mismo 422 que los remitos. Hay que estar dentro de una
     * transaccion.
     *
     * @param int $lote_id
     * @param int $address_id  Deposito del que sale.
     * @param float $pedido  Cantidad total que se va a sacar de ese lote.
     * @return void
     * @throws \DomainException  "El lote X tiene N en el depósito y el renglón pide M".
     */
    public static function exigir_saldo_de_lote($lote_id, $address_id, $pedido)
    {
        $saldo = round((float) DB::table('article_lot_address')
            ->where('article_lot_id', $lote_id)
            ->where('address_id', $address_id)
            ->lockForUpdate()
            ->sum('amount'), 2);

        if ($saldo < round($pedido, 2)) {

            $codigo = DB::table('article_lots')->where('id', $lote_id)->value('code');

            throw new \DomainException('El lote '.$codigo.' tiene '.self::formatear_cantidad($saldo).' en el depósito y el renglón pide '.self::formatear_cantidad($pedido).'.', 422);
        }
    }

    /**
     * Lotes de la firma de un movimiento de stock de salida: `[article_lot_id => cantidad positiva]` de lo que salio del deposito.
     *
     * @param int $stock_movement_id
     * @param int $address_id  Deposito de la salida.
     * @return array
     */
    public static function lotes_de_la_salida($stock_movement_id, $address_id)
    {
        $lotes = [];

        $filas = DB::table('stock_movement_lots')
            ->where('stock_movement_id', $stock_movement_id)
            ->where('address_id', $address_id)
            ->where('amount', '<', 0)
            ->orderBy('id')
            ->get();

        foreach ($filas as $fila) {
            $lotes[(int) $fila->article_lot_id] = (isset($lotes[(int) $fila->article_lot_id]) ? $lotes[(int) $fila->article_lot_id] : 0) + abs((float) $fila->amount);
        }

        return $lotes;
    }

    /**
     * Lotes explicitos de un renglon para el motor: vacio si el renglon no tiene lote.
     *
     * @param object $line  Fila de `deposit_movement_lines`.
     * @param float $amount  Cantidad positiva a mover.
     * @return array
     */
    public static function lotes_del_renglon($line, $amount)
    {
        if (empty($line->article_lot_id)) {
            return [];
        }

        return [['article_lot_id' => (int) $line->article_lot_id, 'amount' => $amount]];
    }
}
