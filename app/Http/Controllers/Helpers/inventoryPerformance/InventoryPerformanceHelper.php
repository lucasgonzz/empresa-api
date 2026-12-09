<?php

namespace App\Http\Controllers\Helpers\inventoryPerformance;

use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Jobs\ProcessInventoryPerformanceJob;
use App\Models\Article;
use App\Models\ArticlePurchase;
use App\Models\InventoryPerformance;
use App\Models\PromocionVinoteca;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InventoryPerformanceHelper {

	/**
	 * Prefijo de la llave de cache que marca "hay una generación en curso" para un comercio.
	 *
	 * ProcessInventoryPerformanceJob la libera en su finally() y en failed() con `liberar_generacion()`,
	 * que usa esta misma llave y el almacén compartido de `StockMinimoAlertaHelper::almacen()`.
	 *
	 * @var string
	 */
	const LLAVE_GENERANDO = 'inventory_performance_generating_';

	/**
	 * Minutos que vive el candado si el worker muere sin liberarlo (el timeout del job es 60 min).
	 *
	 * @var int
	 */
	const MINUTOS_DEL_CANDADO = 60;

	/**
	 * Llave del candado de generación de un comercio.
	 *
	 * @param  int  $user_id
	 * @return string
	 */
	static function llave_generando($user_id) {

		return self::LLAVE_GENERANDO . $user_id;
	}

	/**
	 * ¿Hay una generación en curso para el comercio?
	 *
	 * @param  int  $user_id
	 * @return bool
	 */
	static function esta_generando($user_id) {

		return StockMinimoAlertaHelper::almacen()->has(self::llave_generando($user_id));
	}

	/**
	 * Libera el candado de generación (lo llama el job en su finally y en failed()). Mismo almacén
	 * compartido que `encolar_generacion`, para que con cache array/null otro proceso lo vea.
	 *
	 * @param  int  $user_id
	 * @return void
	 */
	static function liberar_generacion($user_id) {

		StockMinimoAlertaHelper::almacen()->forget(self::llave_generando($user_id));
	}

	/**
	 * Encola la generación del reporte del comercio, salvo que ya haya una en curso.
	 *
	 * Cache::add() es atómico en cualquier driver y devuelve false si la llave ya existía: el
	 * comando nocturno pisándose con el botón Actualizar, o dos schedule:run solapados, no disparan
	 * más de un job. Lo usan `generate()` del controller (el botón) y el comando `inventario:generar`
	 * (la corrida de las 04:00), para que las dos puertas compartan el mismo candado (misión
	 * optimizacion-vps-fase1, 4.0.24). `index()` ya no encola nada (misión
	 * reporte-inventario-manual, 15/9/2026): es de sólo lectura.
	 *
	 * `$auth_user_id` es quién lo pidió (misión procesos-en-segundo-plano, 18/9/2026): el botón
	 * del modal lo pasa y el reporte aparece en la píldora de procesos de ese usuario; el comando
	 * nocturno no pasa nada y el job no registra nada, porque un reporte que corre solo a las
	 * 04:00 es ruido para el dueño, no un proceso que esté esperando. Opcional con default null
	 * para que el comando y cualquier otro llamador sigan igual que antes.
	 *
	 * @param  int       $user_id
	 * @param  int|null  $auth_user_id  Usuario que apretó el botón; null = lo disparó el scheduler.
	 * @return bool true si se encoló; false si ya había una generación en curso y no se encoló otra.
	 */
	static function encolar_generacion($user_id, $auth_user_id = null) {

		// El TTL es una red de seguridad por si el worker muere sin liberar el candado.
		if (! StockMinimoAlertaHelper::almacen()->add(self::llave_generando($user_id), true, Carbon::now()->addMinutes(self::MINUTOS_DEL_CANDADO))) {

			return false;
		}

		ProcessInventoryPerformanceJob::dispatch($user_id, $auth_user_id);

		return true;
	}

	// Id del usuario owner para el que se genera el reporte.
	// Se recibe explícito porque el helper puede correr dentro de un job (sin sesión HTTP ni Auth).
	public $user_id;

	public $cantidad_articulos;
	public $stockeados;
	public $sin_stockear;
	public $porcentaje_stockeado;

	public $valor_inventario_en_costos;
	public $valor_inventario_en_precios;
    
	public $articulos_con_costos;
	public $articulos_sin_costos;
	public $porcentaje_con_costos;
    
	public $sin_stock;
	public $stock_minimo;
	public $articles_stock_minimo;

	// Cantidad de artículos con stock estrictamente menor a 0 (distinto de sin_stock, que
	// ya cuenta los que están exactamente en 0). Casi siempre indica un error de carga o
	// ventas sin ingreso de mercadería registrado.
	public $stock_negativo;

	// Costo estimado de reponer, para todos los artículos bajo el mínimo, la cantidad que
	// falta para llegar al stock mínimo (suma de faltante * costo_unitario_normalizado).
	public $costo_reposicion_stock_minimo;

	public $inventory_performance;

	/**
	 * Usuario dueño de la cuenta, resuelto una sola vez. Lo necesita el resolvedor de precios
	 * para saber si la cuenta usa listas; sin este cache seria una consulta por articulo, y este
	 * reporte recorre el catalogo entero.
	 *
	 * @var \App\Models\User|null|false false = todavia no se busco
	 */
	protected $usuario_de_la_cuenta = false;

	/**
	 * El owner de la cuenta, para pasarselo a ArticlePricesHelper::resolver_precio_de_venta().
	 *
	 * No usa UserHelper::user() a proposito: este helper corre tambien dentro de un job, sin
	 * sesion HTTP, y ahi el unico dato confiable es el user_id que recibio el constructor.
	 *
	 * @return \App\Models\User|null
	 */
	protected function usuario_para_precios()
	{
		if ($this->usuario_de_la_cuenta === false) {
			$this->usuario_de_la_cuenta = User::find($this->user_id);
		}

		return $this->usuario_de_la_cuenta;
	}

	/**
	 * Inicializa los contadores del reporte.
	 *
	 * @param int|null $user_id Id del owner. Si es null se resuelve desde la sesión
	 *                          con UserHelper::userId() (uso desde el request); si viene
	 *                          un id se usa ese (uso desde el job, sin sesión).
	 */
	function __construct($user_id = null) {

		// Si no se recibe user_id explícito, se cae al comportamiento actual basado en la sesión.
		$this->user_id = is_null($user_id) ? UserHelper::userId() : $user_id;

		$this->cantidad_articulos = 0;
		$this->stockeados = 0;
		$this->sin_stockear = 0;
		$this->porcentaje_stockeado = 0;

		$this->valor_inventario_en_costos = 0;
		$this->valor_inventario_en_precios = 0;
	    
		$this->articulos_con_costos = 0;
		$this->articulos_sin_costos = 0;
		$this->porcentaje_con_costos = 0;
	    
		$this->sin_stock = 0;
		$this->stock_minimo = 0;
		$this->articles_stock_minimo = [];

		$this->stock_negativo = 0;
		$this->costo_reposicion_stock_minimo = 0;


	}

	function create() {

		$this->procesar_articulos();

		$this->promocion_vinotecas();

		$this->crear_inventory_performance();

		return $this->inventory_performance;
	}

	function crear_inventory_performance() {

		if ($this->cantidad_articulos > 0) {

			// Publicación: el reporte, su pivot y la reaplicación de lo editado durante el recorrido se
			// escriben en UNA transacción y bajo el candado corto de alertas (las ediciones en vivo
			// esperan ahí), así nadie ve un reporte a medio escribir ni se pierde una edición. El
			// recorrido del catálogo ya terminó y quedó fuera del candado.
			StockMinimoAlertaHelper::con_candado($this->user_id, function () {

				DB::transaction(function () {

					$this->publicar_reporte();
				});

				// Recién con el commit hecho (y todavía con el candado) se cierra la lista de ids.
				StockMinimoAlertaHelper::cerrar_generacion($this->user_id);

			}, StockMinimoAlertaHelper::SEGUNDOS_DE_ESPERA_PUBLICACION);

			// Recién ahora, con el reporte nuevo ya publicado, se borran los reportes anteriores del
			// usuario. Si el proceso fallara antes de este punto, el cliente conserva el reporte viejo en
			// lugar de quedarse sin nada.
			$old_ids = InventoryPerformance::where('user_id', $this->user_id)
							->where('id', '!=', $this->inventory_performance->id)
							->pluck('id')
							->all();

			if (count($old_ids) > 0) {

				// Se borran también las filas de pivot de esos reportes viejos para no dejar basura.
				DB::table('article_inventory_performance')
					->whereIn('inventory_performance_id', $old_ids)
					->delete();

				InventoryPerformance::whereIn('id', $old_ids)->delete();
			}
		} else {

			// Sin artículos no se publica nada: la lista de ids de este recorrido no sirve más.
			StockMinimoAlertaHelper::cerrar_generacion($this->user_id);
		}

	}

	/**
	 * Escribe el reporte y su pivot, y reaplica los artículos editados durante el recorrido. Corre
	 * dentro de la transacción y del candado de crear_inventory_performance(). Después de la
	 * reaplicación `$this->inventory_performance` queda con los totales consolidados, que son los
	 * que lee el evento del job.
	 *
	 * @return void
	 */
	protected function publicar_reporte() {

			$porcentaje_stockeado = $this->stockeados * 100 / $this->cantidad_articulos;

			$porcentaje_con_costos = $this->articulos_con_costos * 100 / $this->cantidad_articulos;

			$this->inventory_performance = InventoryPerformance::create([

				'cantidad_articulos'				=> $this->cantidad_articulos,
				'stockeados'						=> $this->stockeados,
				'sin_stockear'						=> $this->sin_stockear,
				'porcentaje_stockeado'				=> round($porcentaje_stockeado),

				'valor_inventario_en_costos'		=> $this->valor_inventario_en_costos,
				'valor_inventario_en_precios'		=> $this->valor_inventario_en_precios,
		    
				'articulos_con_costos'				=> $this->articulos_con_costos,
				'articulos_sin_costos'				=> $this->articulos_sin_costos,
				'porcentaje_con_costos'				=> round($porcentaje_con_costos),
		    
				'sin_stock'							=> $this->sin_stock,
				'stock_minimo'						=> $this->stock_minimo,

				'stock_negativo'					=> $this->stock_negativo,
				'costo_reposicion_stock_minimo'	=> $this->costo_reposicion_stock_minimo,

				'user_id'							=> $this->user_id,
			]);

			// Timestamp único para todas las filas del pivot de este reporte.
			$now = Carbon::now();

			// Insert masivo sobre la pivot (article_inventory_performance) en lotes de 1000.
			// Se reemplaza el attach() uno por uno (un INSERT por artículo) por un solo INSERT por lote,
			// evitando decenas de miles de queries en cuentas grandes.
			foreach (array_chunk($this->articles_stock_minimo, 1000) as $rows) {

				// A cada fila plana acumulada se le agrega el id del reporte y los timestamps.
				$rows_con_id = [];

				foreach ($rows as $row) {

					$rows_con_id[] = [
						'article_id'				=> $row['article_id'],
						'inventory_performance_id'	=> $this->inventory_performance->id,
						'address_id'				=> $row['address_id'],
						'stock_address'				=> $row['stock_address'],
						'stock_min_address'			=> $row['stock_min_address'],
						'created_at'				=> $now,
						'updated_at'				=> $now,
					];
				}

				DB::table('article_inventory_performance')->insert($rows_con_id);
			}

			// Lo editado mientras el recorrido corría se reaplica con datos de hoy y los totales
			// guardados quedan consolidados (el evento del job lee `stock_minimo` de este modelo).
			StockMinimoAlertaHelper::consolidar_cola($this->inventory_performance, $this->user_id);
	}


	/**
	 * Columnas de `articles` que lee el recorrido de procesar_articulos(), y nada más (misión
	 * optimizacion-vps-fase1, 4.0.24). Antes se pedían las 95 columnas menos `embedding`
	 * (descripciones, notas, códigos, urls de Tienda Nube...) para un loop que usa siete.
	 *
	 * 🔴 Si agregás un `$article->x` al loop o a costo_unitario_normalizado(), sumá `x` acá. Con
	 * un select explícito, un atributo que no se pidió NO tira: Eloquent devuelve null en silencio
	 * (no distingue "columna no seleccionada" de "columna NULL"), y el reporte saldría con números
	 * falsos sin que nada lo denuncie. Lo que lee cada una:
	 *   - id: chunkById pagina por acá, y las relaciones addresses/price_types matchean el pivote por acá.
	 *   - cost, presentacion, unidades_individuales: costo_unitario_normalizado().
	 *   - stock, stock_min: los contadores de stockeados / sin stock / negativo / bajo mínimo y el faltante.
	 *   - final_price: ArticlePricesHelper::resolver_precio_de_venta() (rama sin listas y fallback);
	 *     la rama con listas lee la relación price_types, que va en el with() de abajo.
	 *   - alertar_stock_minimo: StockMinimoAlertaHelper::filas_de_alerta() saltea a los artículos que
	 *     el usuario apagó (misión stock-minimo-alertas-e-import).
	 *   - user_id y name: el loop no los lee hoy. Van porque el artículo se le pasa a un resolvedor
	 *     externo, y un Article sin dueño ni nombre es una trampa para el próximo que lo loguee.
	 *
	 * @var array
	 */
	const COLUMNAS_DEL_RECORRIDO = ['id', 'user_id', 'cost', 'stock', 'stock_min', 'presentacion', 'unidades_individuales', 'final_price', 'name', 'alertar_stock_minimo'];

	/**
	 * Consulta del recorrido: artículos activos del comercio con las columnas mínimas y los depósitos
	 * del comercio. La comparten el recorrido completo (procesar_articulos) y la sincronización de UN
	 * artículo (StockMinimoAlertaHelper), para que los dos lean exactamente lo mismo.
	 *
	 * price_types va en el eager load porque el resolvedor de precios lo lee por cada
	 * articulo con stock. Sin esto es una consulta por articulo (belongsToMany), y este
	 * reporte recorre el catalogo entero: ProcessInventoryPerformanceJob deja escrito que
	 * hay cuentas de 400k articulos. Medido el 11/8/2026: con listas activas y sin este
	 * with(), 16 consultas al pivote para 16 articulos con stock. No explota, degrada en
	 * silencio, que es peor.
	 *
	 * @param  int  $user_id  Id del comercio (owner).
	 * @return \Illuminate\Database\Eloquent\Builder
	 */
	static function consulta_del_recorrido($user_id) {

		return Article::select(self::COLUMNAS_DEL_RECORRIDO)
			->with(['addresses' => function ($q) use ($user_id) {
				$q->where('addresses.user_id', $user_id)->whereNull('addresses.buyer_id');
			}, 'price_types'])
			->where('user_id', $user_id)
			->where('status', 'active');
	}

	function procesar_articulos() {

		// Desde acá las ediciones en vivo de alertas se anotan para reaplicarlas sobre el reporte que
		// se publique (StockMinimoAlertaHelper). Se marca ANTES del recorrido, fuera de su tiempo.
		StockMinimoAlertaHelper::marcar_generacion($this->user_id);

		/**
		 * chunkById() y no chunk() + orderBy('created_at') (misión optimizacion-vps-fase1,
		 * 4.0.24): chunk() pagina por OFFSET y, con un orden que no es el de la PK, MySQL vuelve
		 * a ordenar el catálogo entero en cada lote para descartar lo ya recorrido — cuadrático.
		 * Medido en servian (537k artículos, informe 20260910-plan-optimizacion-vps.md): 18 min
		 * 09 s con el disco fuera del medio, todo en filesort. chunkById pagina por `id > último`
		 * sobre la PK, lineal. El orden no le importa a este reporte: son contadores y sumas, y
		 * dan lo mismo en cualquier orden.
		 */
		self::consulta_del_recorrido($this->user_id)
			->chunkById(2000, function ($articles) {

				foreach ($articles as $article) {

					$this->cantidad_articulos++;

					if (is_null($article->cost)) {

						$this->articulos_sin_costos++;
						
					} else {

						$this->articulos_con_costos++;

					}

					if (is_null($article->stock)) {

						$this->sin_stockear++;

					} else {

						$this->stockeados++;

						if (
							$article->stock > 0
						) {
							

							// Costo unitario normalizado (presentación / unidades individuales),
							// extraído a un método privado para reusar la misma fórmula en el
							// cálculo del costo de reposición de stock mínimo.
							$cost = $this->costo_unitario_normalizado($article);

							$total_article_cost = $cost * $article->stock;

							$this->valor_inventario_en_costos += $total_article_cost;


							/**
							 * Valuacion a precio de HOY: pasa por el resolvedor unico (tarea 7).
							 *
							 * En una cuenta con listas de precio, articles.final_price es un
							 * numero que no se le cobra a nadie, asi que valuar el stock con el
							 * da un total que no corresponde a lo que ese stock vale en la
							 * gondola. El resolvedor usa la lista por defecto de la cuenta.
							 *
							 * OJO con la distincion que es el corazon de esta tarea: esto es
							 * valuacion a precio ACTUAL, no es lo vendido. Los reportes de ventas
							 * salen del precio guardado en cada linea de venta y no se tocan:
							 * tocarlos reescribiria el historial.
							 *
							 * Una cuenta SIN listas cae por la rama 1 del resolvedor y recibe el
							 * mismo final_price de siempre: ahi el total no se mueve.
							 */
							$precio_resuelto = ArticlePricesHelper::resolver_precio_de_venta(
								$article,
								$this->usuario_para_precios(),
								null
							);

							if (!is_null($precio_resuelto['final_price'])) {

								$total_article_price = $precio_resuelto['final_price'] * $article->stock;

								$this->valor_inventario_en_precios += $total_article_price;

							}
						}

						if ($article->stock <= 0) {

							$this->sin_stock++;

						}

						// Stock estrictamente negativo (distinto de sin_stock, que ya cuenta el 0).
						if ($article->stock < 0) {

							$this->stock_negativo++;
						}

					}

					// Alertas de stock mínimo: la regla (general con `<=`, por depósito con `>=`, y nada si el
					// artículo apagó el aviso) vive en StockMinimoAlertaHelper, la misma que usa la edición en
					// vivo. Apagar el aviso saca SÓLO estas filas: el resto de los contadores sigue contando
					// al artículo, porque no son alertas.
					foreach (StockMinimoAlertaHelper::filas_de_alerta($article) as $fila) {

						$this->stock_minimo++;

						// Se acumula sólo lo necesario para el pivot (array plano), no el modelo Eloquent
						// completo con sus relaciones: en cuentas grandes eso es OOM latente.
						$this->articles_stock_minimo[] = $fila;

						// Faltante para llegar al stock mínimo (ej: min 1, stock -3 => faltante 4), con los
						// valores de la fila (general o del depósito puntual).
						$faltante = $fila['stock_min_address'] - $fila['stock_address'];

						// Sólo se estima costo si falta reponer y el artículo tiene costo cargado
						// (si no tiene costo, no se puede estimar: se ignora, no se asume 0).
						if ($faltante > 0 && !is_null($article->cost)) {

							$costo_unitario = $this->costo_unitario_normalizado($article);

							$this->costo_reposicion_stock_minimo += $faltante * $costo_unitario;
						}
					}

				}
			});

	}

	/**
	 * Normaliza el costo unitario de un artículo aplicando presentación y unidades
	 * individuales, la misma fórmula que ya usaba valor_inventario_en_costos. Se extrae
	 * a un método único para que este cálculo y el de costo_reposicion_stock_minimo no
	 * terminen siendo dos versiones de la misma fórmula que se desincronizan con el tiempo.
	 *
	 * @param  Article $article Artículo del que se calcula el costo unitario.
	 * @return float Costo unitario ya normalizado. Si $article->cost es null se devuelve
	 *                null (el llamador debe chequear is_null($article->cost) antes de usar
	 *                este método en un cálculo).
	 */
	function costo_unitario_normalizado($article) {

		if (is_null($article->cost)) {

			return null;
		}

		$cost = $article->cost;

		// Multiplica por la cantidad de unidades que trae cada presentación (ej: pack x6).
		if (!is_null($article->presentacion)) {
			$cost *= $article->presentacion;
		}

		// Divide por las unidades individuales cuando el costo está cargado por el total
		// de la presentación en lugar de por unidad.
		if (
			!is_null($article->unidades_individuales)
			&& $article->unidades_individuales > 0
		) {
			$cost /= $article->unidades_individuales;
		}

		return $cost;
	}

	function promocion_vinotecas() {
		$promos = PromocionVinoteca::all();
		foreach ($promos as $promo) {
			if (!is_null($promo->stock)) {
				
				Log::info('Sumando costo '.$promo->cost * $promo->stock.' de la promo '.$promo->name);
				Log::info('Sumando precio '.$promo->final_price * $promo->stock.' de la promo '.$promo->name);
				$this->valor_inventario_en_costos += $promo->cost * $promo->stock;
				$this->valor_inventario_en_precios += $promo->final_price * $promo->stock;
			}
		}
	}

}