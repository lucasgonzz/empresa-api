<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\PriceUpdateRunHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\asistente_ia\PermisosIaHelper;
use App\Http\Controllers\Helpers\article\precios\RecalculoDePreciosEnLote;
use App\Jobs\FinalizeSetFinalPrices;
use App\Jobs\ProcessChunkSetFinalPrices;
use App\Jobs\ProcessSetFinalPrices;
use App\Models\PriceType;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Dos cosas viven acá: el recálculo de precios cuando cambia una lista (los cuatro métodos de
 * arriba, que usa `PriceTypeController`) y, desde la misión vender-lista-obligatoria (17/9/2026),
 * la regla "toda venta y todo presupuesto llevan lista de precios" (los métodos de abajo, que usan
 * `SaleController` y `BudgetController` en el alta y en la edición). La SPA tiene su copia de esa
 * regla en `src/mixins/vender/price_types.js::requiere_lista_de_precios()`, y los dos lados
 * tienen que decir lo mismo.
 *
 * EL CASO REAL de la regla: Trama (`trama2`, v4.0.23), cuenta con `users.listas_de_precio = 1`
 * donde TODO el margen vive en las listas y el precio base del artículo es costo + IVA. Cuando la
 * SPA no lograba resolver la lista —catálogo de `price_type` que no llegó, `limpiar_vender()` que
 * la dejó en null—, mandaba `price_type_id: null`, el back lo guardaba tal cual y la venta salía a
 * costo, sin un solo error en ningún lado. Medido: 24 ventas de mostrador en 60 días, $77.809 de
 * margen perdido, ganancia ≈ $0.
 *
 * 🔴 POR QUÉ SE RECHAZA Y NO SE COMPLETA CON UNA LISTA POR DEFECTO — es lo primero que alguien va
 * a querer "simplificar", y no se puede: `SaleHelper::attachArticle()` persiste en
 * `article_sale.price` el `price_vender` que mandó el front, y `BudgetHelper::attachArticles()`
 * hace lo mismo con `article_budget.price`. Los renglones llegan YA PRECIADOS por la SPA; el back
 * no tiene ningún camino para volver a preciarlos con la lista que elegiría. Si acá se pusiera la
 * lista por defecto (la de mayor `position`, como hace `ArticlePricesHelper::resolver_precio_de_venta()`),
 * la venta quedaría diciendo "lista General" con renglones cobrados a precio base: peor que la
 * venta sin lista, porque además mentiría. Lo único que sí se completa es la lista del cliente,
 * porque es exactamente la que el front hubiera usado para preciar (presupuesto → cliente → mayor
 * position) y es lo que `SaleController::store()` ya hacía después del create.
 *
 * 🔴 POR QUÉ EL CERO ES NULL: golonorte (`listas_de_precio = 0`, extensión
 * `lista_de_precios_por_categoria`) manda `sales.price_type_id` en null o en 0 —2.068 y 309 ventas
 * en 30 días, respectivamente— y lleva la lista POR LÍNEA en `article_sale.price_type_personalizado_id`.
 * Un 0 no es una lista: es "ninguna" escrito de otra forma, y se lee así en el alta y en la
 * edición. Esas cuentas no llegan al rechazo porque la regla se ancla en `users.listas_de_precio`,
 * no en la extensión ni en que existan listas.
 *
 * 🔴 POR QUÉ LA EXTENSIÓN DE RANGOS QUEDA AFUERA: con `lista_de_precios_por_rango_de_cantidad_vendida`
 * la lista se decide por la cantidad vendida de cada renglón y el front NO setea lista de venta a
 * propósito (`price_types.js::setPriceType()` corta ahí). Exigirla sería rechazar todas las ventas
 * de esas cuentas.
 *
 * Y una cuenta con el flag prendido pero SIN ninguna `PriceType` cargada no tiene qué elegir:
 * tampoco se le exige (es el estado de una cuenta recién configurada, antes de cargar la primera).
 *
 * 🔴 LA EXCEPCIÓN DE «POR QUÉ SE RECHAZA»: la cuenta cuya ÚNICA lista es la «Precio final» (misión
 * vender-tras-migrar-precio-final, 4/11/2026). Ahí el comprobante sin lista se completa con esa lista
 * y no miente: esa lista ES el precio del artículo (`espejar_lista_precio_final()`) y los renglones ya
 * vienen preciados con él. Es lo que manda una pestaña abierta durante la migración, una venta guardada
 * sin conexión antes de migrar o la pantalla sin catálogo. Ver lista_precio_final_unica().
 */
class PriceTypeHelper {

	/**
	 * Slug de la extensión que decide la lista por cantidad vendida. Mismo string que usa la SPA
	 * en `price_types.js` y `category\SetPriceTypesHelper` de este repo.
	 *
	 * @var string
	 */
	const EXTENCION_RANGOS = 'lista_de_precios_por_rango_de_cantidad_vendida';

	/**
	 * Artículos por sentencia en el UPDATE en bloque del porcentaje del pivot
	 * (sync_existing_articles_percentage()): los ids van como bindings del IN.
	 *
	 * @var int
	 */
	const PIVOTS_POR_UPDATE = 1000;

	/**
	 * Resuelve el cambio de la preferencia para altas manuales de artículos.
	 *
	 * Un valor ausente, nulo o inválido conserva la configuración. Los empleados que mandan
	 * el valor actual como parte del modelo entero tampoco necesitan editar esta preferencia.
	 * Para cambiarla se exige el permiso de ABM o, al crear una lista, el de alta desde la ficha.
	 *
	 * @param mixed $value Valor del interruptor enviado por la ficha de lista.
	 * @param PriceType|null $list Lista a editar; null cuando se está creando una nueva.
	 * @return int|null Valor a persistir, o null si no hay un cambio.
	 */
	static function resolve_default_provider_margin($value, PriceType $list = null) {
		$preference = CatalogoPorListaHelper::sanear_booleano($value);

		if (is_null($preference)) {
			return null;
		}

		// El usuario de sesión puede ser empleado; la lista tiene que ser de su comercio.
		abort_if($list && (int) $list->user_id !== (int) UserHelper::userId(), 404);

		$current = $list ? (int) $list->default_use_provider_margin : 0;
		if ($current === $preference) {
			return null;
		}

		$person = UserHelper::user(false);
		abort_unless(
			PermisosIaHelper::puede($person, 'abm')
			|| (is_null($list) && PermisosIaHelper::puede($person, 'price_type.store')),
			403,
			'No tenés permiso para cambiar el margen por defecto del proveedor en esta lista.'
		);

		return $preference;
	}

	/**
	 * Verifica cambios en recargos y dispara recálculo global cuando corresponde.
	 *
	 * La condición ($hubo_cambios) es la de siempre y no se tocó. Lo que cambió es CÓMO se
	 * recalcula (misión recalculo-precios-motor-rapido, 28/9/2026): antes se llamaba a
	 * ArticleHelper::setArticlesFinalPrice(), que recorría el catálogo ENTERO del dueño adentro
	 * del request de guardar la lista, artículo por artículo, leyendo cada fila completa (con el
	 * vector de embeddings) y con un User::find() por artículo. En un catálogo como el de Servian
	 * (574.000 artículos) ese request no terminaba nunca. Ahora se encola el recálculo en segundo
	 * plano, igual que al crear una lista (PriceTypeController::agregar_a_articulos_existentes()):
	 * mismo alcance (todos los artículos no borrados del dueño), mismo cálculo (el motor en lote
	 * deja la base exactamente igual que setFinalPrice() por artículo) y visible en la píldora de
	 * procesos, con el nombre de la lista.
	 *
	 * 🔴 No volver al recálculo sincrónico "para que el precio se vea al toque": es justamente lo
	 * que dejaba colgado el guardado de una lista en los catálogos grandes.
	 *
	 * @param PriceType $price_type
	 * @return void
	 */
	static function check_recargos($price_type) {

		// Bandera para identificar si hubo cambios relevantes en recargos.
		$hubo_cambios = false;

		foreach ($price_type->price_type_surchages as $price_type_surchage) {

			if ($price_type->updated_at <= Carbon::now()->subMinute()) {
				$hubo_cambios = true;
			}
		}

		if ($hubo_cambios) {
			ProcessSetFinalPrices::dispatch(Self::dueno_de_la_lista($price_type), null, null, false, 'tipo_de_precio', $price_type->name);
		}
	}

	/**
	 * El dueño de la cuenta a la que pertenece una lista de precios: el usuario cuyo catálogo hay
	 * que recalcular.
	 *
	 * Las listas se crean a nombre del dueño (PriceTypeController::store() usa $this->userId(),
	 * que resuelve al dueño), así que en el flujo normal es $price_type->user_id y coincide con el
	 * UserHelper::userId() que usaba setArticlesFinalPrice(). Si alguna vez una lista quedó a
	 * nombre de un empleado, se sube a su dueño: el cálculo de precios es de la cuenta, y con un
	 * empleado el recálculo usaría la configuración equivocada.
	 *
	 * @param PriceType $price_type
	 * @return int
	 */
	static function dueno_de_la_lista($price_type) {

		return Self::dueno_de_la_cuenta($price_type->user_id);
	}

	/**
	 * El dueño de la cuenta de un usuario: él mismo si es dueño, su owner_id si es un empleado.
	 *
	 * Lo usan check_recargos() (por la lista) y dispatch_recalculate_for_articles() (por lo que le
	 * pasen): el motor del recálculo rechaza a un empleado —calcularía con su configuración y no la
	 * de la cuenta—, así que encolar un lote con un empleado era un lote que fallaba tres veces y
	 * cerraba la corrida en error.
	 *
	 * @param int $user_id
	 * @return int
	 */
	static function dueno_de_la_cuenta($user_id) {

		$usuario = User::find($user_id);

		if (!is_null($usuario) && !empty($usuario->owner_id)) {
			return (int) $usuario->owner_id;
		}

		return (int) $user_id;
	}

	/**
	 * Sincroniza el percentage del pivot article_price_type según modo elegido.
	 *
	 * @param PriceType $price_type
	 * @param mixed $old_percentage
	 * @param string $update_mode
	 * @return void
	 */
	static function sync_existing_articles_percentage($price_type, $old_percentage, $update_mode) {
		// Cuando no hay actualización solicitada, no se ejecutan cambios.

		Log::info('update_mode: '.$update_mode);

		if ($update_mode == 'none') {
			return;
		}

		// Query base de artículos vinculados al tipo de precio.
		$articles_query = $price_type->articles()->select('articles.id');

		// Filtra por porcentaje previo cuando se pide actualizar solo coincidencias.
		if ($update_mode == 'only_default_matches') {
			Log::info('only_default_matches');
			if (is_null($old_percentage) || $old_percentage === '') {
				$articles_query->wherePivotNull('percentage');
			} else {
				// Compara contra decimal normalizado para evitar fallos por precisión de float.
				$normalized = Self::normalize_decimal_percentage($old_percentage);
				$articles_query->wherePivot('percentage', $normalized);
			}
		}

		// Porcentaje nuevo por defecto a persistir en el pivot.
		$new_percentage = is_null($price_type->percentage) || $price_type->percentage === ''
			? null
			: Self::normalize_decimal_percentage($price_type->percentage);

		// No usar chunk() sobre esta query: al actualizar el pivot, las filas dejan de cumplir
		// wherePivot(...) y el siguiente chunk con OFFSET salta registros (ej. solo 200/250).
		$article_ids = $articles_query->pluck('id')->unique()->values()->all();

		/*
		 * UPDATE en bloque del pivot (misión recalculo-precios-motor-rapido, 29/9/2026). Antes era
		 * un updateExistingPivot() y un Log::info POR ARTÍCULO, sincrónico en el request de guardar
		 * la lista: una lista atada a 40.000 artículos eran 80.000 sentencias antes de responder.
		 *
		 * 🔴 Misma semántica EXACTA que ese updateExistingPivot(), que es lo que hay que conservar:
		 *  - Mismas filas: `WHERE price_type_id = ? AND article_id IN (...)`, con los ids ya
		 *    elegidos arriba según el modo. updateExistingPivot() actualiza por el par
		 *    (lista, artículo) sin mirar el percentage de la fila, así que si un artículo tiene la
		 *    lista atada dos veces (la tabla no tiene índice único) se actualizan las dos filas,
		 *    también en only_default_matches. Acá igual.
		 *  - Mismo valor: $new_percentage ya normalizado ("12.50" o null), como binding.
		 *  - Sin tocar created_at/updated_at del pivot: la relación articles() no tiene
		 *    withTimestamps(), así que updateExistingPivot() tampoco los tocaba.
		 * Los ids se resuelven ANTES de escribir (el pluck de arriba), así que actualizar el pivot no
		 * cambia qué filas entran: el problema del OFFSET que explica el comentario de arriba no
		 * aplica.
		 */
		foreach (array_chunk($article_ids, Self::PIVOTS_POR_UPDATE) as $tanda_de_ids) {
			DB::table('article_price_type')
				->where('price_type_id', $price_type->id)
				->whereIn('article_id', $tanda_de_ids)
				->update(['percentage' => $new_percentage]);
		}

		Log::info('sync_existing_articles_percentage: percentage '.$new_percentage.' en '.count($article_ids).' articulos de la lista '.$price_type->id);

		// Recalcula precios finales de artículos afectados en segundo plano.
		Self::dispatch_recalculate_for_articles($article_ids, $price_type->user_id);
	}

	/**
	 * Normaliza el porcentaje al formato DECIMAL(12,2) usado en pivot.
	 *
	 * @param mixed $percentage
	 * @return string
	 */
	static function normalize_decimal_percentage($percentage) {
		// Convierte coma decimal a punto para compatibilidad con input de usuario.
		$percentage = str_replace(',', '.', (string) $percentage);

		// Fuerza dos decimales para comparar/guardar igual que en MySQL DECIMAL(12,2).
		return number_format((float) $percentage, 2, '.', '');
	}

	/**
	 * Encola recálculo por chunks para un conjunto de artículos.
	 *
	 * @param array $article_ids
	 * @param int $user_id
	 * @return void
	 */
	static function dispatch_recalculate_for_articles($article_ids, $user_id, $origen = 'listas_de_precio', $origen_detalle = null) {
		if (count($article_ids) == 0) {
			return;
		}

		/*
		 * El dueño de la cuenta, no el usuario pelado que llegó (29/9/2026): el llamador de siempre
		 * pasa $price_type->user_id, y si esa lista quedó a nombre de un empleado los lotes irían
		 * con el empleado y el motor los rechazaría. La corrida, su registro visible y los lotes
		 * quedan todos a nombre del dueño.
		 */
		$user_id = Self::dueno_de_la_cuenta($user_id);

		/*
		 * Su propia corrida, para que el aviso salga con numeros y no en el aire. SIEMPRE
		 * una nueva: esto corre sincronico en el request web, asi que reusar la corrida
		 * abierta del usuario lo metia como segundo productor de una corrida que un job ya
		 * estaba llenando, y el primero que terminaba cerraba por el otro.
		 */
		$run = PriceUpdateRunHelper::abrir($user_id, $origen, $origen_detalle);

		/*
		 * Lotes del tamaño del motor del recálculo (RecalculoDePreciosEnLote::tamanio_de_lote(), 1.000
		 * por defecto) y no de 100 (misión recalculo-precios-motor-rapido, 28/9/2026): cada lote ya
		 * no paga consultas por artículo sino un costo fijo por tanda, así que menos lotes es menos
		 * costo fijo repetido y menos jobs en la cola.
		 */
		$article_chunks = array_chunk($article_ids, RecalculoDePreciosEnLote::tamanio_de_lote());

		/*
		 * La PERSONA logueada (dueño o empleado) viaja a cada lote, y el motor la pone como
		 * employee_id de los price_changes (seguimiento del 29/9/2026): esto corre en el request,
		 * pero los lotes corren en el worker, donde no hay sesión y quedaba config('app.USER_ID').
		 * Mismo criterio que ProcessSetFinalPrices::$auth_user_id. Sin sesión, null: como siempre.
		 */
		$auth_user_id = Auth::check() ? UserHelper::userId(false) : null;

		foreach ($article_chunks as $article_chunk) {
			dispatch(new ProcessChunkSetFinalPrices($article_chunk, $user_id, $run->id, $auth_user_id));
		}

		DB::table('price_update_runs')
			->where('id', $run->id)
			->update([
				'total_chunks'     => count($article_chunks),
				'chunks_encolados' => 1,
			]);

		/*
		 * Mismo tratamiento que ProcessSetFinalPrices: recién acá el registro visible conoce
		 * su total en lotes. Los procesados los suman los chunks con incrementar(), asi que
		 * este punto no los toca (con una cola inline ya sumaron todos antes de esta linea).
		 */
		BackgroundProcessHelper::avanzar(BackgroundProcessHelper::por_referencia($run), null, [
			'total' => count($article_chunks),
			'etapa' => 'Recalculando',
		]);

		Log::info('Se encolo el recalculo de precios de '.count($article_ids).' articulos');

		/*
		 * 🔴 Aca ya NO se notifica. Este helper avisaba "Precios actualizados" en el mismo
		 * momento de encolar, o sea antes de que se recalculara un solo articulo. Ahora
		 * notifica el finalizador, cuando los numeros son ciertos.
		 */
		dispatch(new FinalizeSetFinalPrices($user_id, $run->id));
	}

	/*
	 * ------------------------------------------------------------------------------------------
	 * Botón "Sincronizar artículos" del margen por defecto de una lista (misión
	 * sincronizar-margen-lista-precios, 1/10/2026).
	 *
	 * Reemplaza a la propiedad `update_existing_articles_percentage_mode`, que actuaba sola en cada
	 * guardado donde cambiaba el margen. Ahora el dueño lo pide explícito desde el modal de la
	 * lista: primero ve cuántos artículos hay en cada conjunto (preview_sincronizar_margen(), por
	 * `GET api/price-type/{id}/sincronizar-margen/preview`) y después el MISMO PUT que guarda la
	 * lista trae la clave `sincronizar_margen` (sincronizar_margen()).
	 *
	 * 🔴 sync_existing_articles_percentage() de arriba NO se toca: lo sigue usando el SPA viejo
	 * (cacheado en la PWA) cuando manda el modo en el guardado, y su semántica la prueba por
	 * equivalencia `RecalculoEnLote/11_Porcentaje_de_lista_en_bloque_Test`. Lo nuevo reusa sus
	 * piezas (normalize_decimal_percentage, PIVOTS_POR_UPDATE, dispatch_recalculate_for_articles).
	 *
	 * Los artículos con el precio FIJADO A MANO en la lista (`article_price_type.setear_precio_final
	 * = 1`) quedan afuera salvo pedido explícito: su margen sale del precio que fijó la persona
	 * (ArticlePricesHelper::aplicar_precios_segun_listas_de_precios), así que ponerles un margen sin
	 * sacarles el precio fijo no cambia nada. Con el tilde "incluir los que tienen el precio fijado
	 * a mano" (solo en el alcance `todos`) se les saca el precio fijo y pasan a calcularse con el
	 * margen. Decisión de Lucas, 1/10/2026.
	 * ------------------------------------------------------------------------------------------
	 */

	/**
	 * Alcance "solo los que tienen el margen actual": los que hoy calculan con el margen GUARDADO
	 * de la lista, ya sea porque el pivot lo tiene escrito o porque está en NULL (NULL = usa el
	 * margen por defecto de la lista).
	 *
	 * @var string
	 */
	const ALCANCE_COINCIDEN = 'coinciden';

	/**
	 * Alcance "todos los artículos de la lista", incluidos los que tienen un margen propio.
	 *
	 * @var string
	 */
	const ALCANCE_TODOS = 'todos';

	/**
	 * Los cuatro números que el modal muestra antes de sincronizar.
	 *
	 * Salen de la MISMA consulta que usa sincronizar_margen() (consulta_de_articulos_del_margen()),
	 * así que, con el mismo estado de base, el número que ve el dueño es exactamente la cantidad
	 * de artículos que se van a actualizar:
	 *  - `coinciden_con_el_actual`  = alcance `coinciden`;
	 *  - `total_articulos - con_precio_fijado_a_mano` = alcance `todos` sin el tilde;
	 *  - `total_articulos`          = alcance `todos` con el tilde.
	 *
	 * `porcentaje_actual` es el margen GUARDADO de la lista (no el que el dueño acaba de tipear en
	 * el formulario sin guardar), normalizado a dos decimales como lo guarda el pivot, o null si la
	 * lista no tiene margen. Es contra ese valor que se mide "coinciden".
	 *
	 * Los conteos son COUNT(DISTINCT article_id): la tabla no tiene índice único y un artículo
	 * puede tener la lista atada dos veces; se cuenta una vez, igual que se actualiza una vez.
	 *
	 * @param  PriceType $price_type  La lista tal como está guardada.
	 * @return array{porcentaje_actual: string|null, total_articulos: int, coinciden_con_el_actual: int, con_precio_fijado_a_mano: int}
	 */
	static function preview_sincronizar_margen($price_type) {

		$porcentaje_actual = Self::porcentaje_o_null($price_type->percentage);

		return [
			'porcentaje_actual'        => $porcentaje_actual,
			'total_articulos'          => Self::contar_articulos(Self::consulta_de_articulos_del_margen($price_type, Self::ALCANCE_TODOS, $porcentaje_actual, true)),
			'coinciden_con_el_actual'  => Self::contar_articulos(Self::consulta_de_articulos_del_margen($price_type, Self::ALCANCE_COINCIDEN, $porcentaje_actual, false)),
			'con_precio_fijado_a_mano' => Self::contar_articulos(Self::consulta_de_articulos_con_precio_fijado_a_mano($price_type)),
		];
	}

	/**
	 * Lee la clave `sincronizar_margen` tal como llega en el PUT de la lista y la deja en lo único
	 * que puede ser: un pedido válido o null.
	 *
	 * Forma esperada: `{"alcance": "coinciden"|"todos", "incluir_precio_fijado_a_mano": true|false}`.
	 * Un alcance que no es ninguno de los dos (o una clave que no es un objeto) devuelve null: el
	 * contrato dice que un alcance inválido se ignora y la lista se guarda igual, sin sincronizar.
	 * El tilde se acepta como booleano, 1/0 o "true"/"false" (lo que puede llegar según cómo se
	 * arme el request); cualquier otra cosa es "no".
	 *
	 * @param  mixed $valor  `$request->sincronizar_margen`.
	 * @return array{alcance: string, incluir_precio_fijado_a_mano: bool}|null
	 */
	static function leer_pedido_de_sincronizar_margen($valor) {

		if (!is_array($valor)) {
			return null;
		}

		$alcance = isset($valor['alcance']) ? $valor['alcance'] : null;

		if (!in_array($alcance, [Self::ALCANCE_COINCIDEN, Self::ALCANCE_TODOS], true)) {
			return null;
		}

		$incluir = isset($valor['incluir_precio_fijado_a_mano']) ? $valor['incluir_precio_fijado_a_mano'] : false;

		return [
			'alcance'                      => $alcance,
			'incluir_precio_fijado_a_mano' => $incluir === true || $incluir === 1 || $incluir === '1' || $incluir === 'true',
		];
	}

	/**
	 * Aplica el margen por defecto (ya guardado) de la lista a sus artículos, según el alcance, y
	 * encola el recálculo de precios de los que tocó.
	 *
	 * La llama PriceTypeController::update() DESPUÉS de guardar la lista, así que
	 * `$price_type->percentage` ya es el margen nuevo, y `$porcentaje_actual` es el que la lista
	 * tenía guardado ANTES de este request (el que el modal le mostró al dueño como "actual").
	 *
	 * Pasos:
	 *  1. Los ids se resuelven ANTES de escribir, con la misma consulta del preview: actualizar el
	 *     pivot cambia qué filas cumplirían la condición (mismo problema de OFFSET que documenta
	 *     sync_existing_articles_percentage()).
	 *  2. UPDATE en bloque del pivot, `WHERE price_type_id = ? AND article_id IN (...)` de a
	 *     PIVOTS_POR_UPDATE: `percentage` = margen nuevo normalizado (o NULL si la lista quedó sin
	 *     margen, mismo criterio que sync_existing_articles_percentage()). Si un artículo tiene la
	 *     lista atada dos veces, se actualizan las dos filas (igual que el método viejo).
	 *  3. Solo con alcance `todos` y el tilde: `setear_precio_final = 0` en las filas de esos
	 *     artículos que lo tenían en 1 (pierden el precio fijado a mano y pasan a calcularse con el
	 *     margen). Las filas con 0 o NULL no se reescriben.
	 *  4. Recálculo en segundo plano de esos artículos con el motor en lote
	 *     (dispatch_recalculate_for_articles(), origen `listas_de_precio`).
	 *
	 * @param  PriceType   $price_type                    La lista, ya guardada con el margen nuevo.
	 * @param  mixed       $porcentaje_actual             El margen que la lista tenía guardado antes de este guardado.
	 * @param  string      $alcance                       ALCANCE_COINCIDEN o ALCANCE_TODOS.
	 * @param  bool        $incluir_precio_fijado_a_mano  Solo cuenta con ALCANCE_TODOS.
	 * @return int  Cantidad de artículos distintos que se actualizaron (y se mandaron a recalcular).
	 */
	static function sincronizar_margen($price_type, $porcentaje_actual, $alcance, $incluir_precio_fijado_a_mano) {

		$porcentaje_actual = Self::porcentaje_o_null($porcentaje_actual);

		// El tilde no aplica al alcance "coinciden": los de precio fijado a mano nunca entran ahí.
		$incluir_precio_fijado_a_mano = $alcance === Self::ALCANCE_TODOS && (bool) $incluir_precio_fijado_a_mano;

		$article_ids = Self::ids_de_articulos(
			Self::consulta_de_articulos_del_margen($price_type, $alcance, $porcentaje_actual, $incluir_precio_fijado_a_mano)
		);

		// El margen nuevo, como lo guarda el pivot (DECIMAL(12,2)), o NULL si la lista quedó sin margen.
		$porcentaje_nuevo = Self::porcentaje_o_null($price_type->percentage);

		/*
		 * Todas las tandas en UNA transacción: si un UPDATE falla a mitad de camino, no queda la mitad
		 * de los artículos con el margen nuevo y la otra mitad con el viejo. Eso no se podría
		 * reintentar: la lista ya quedó guardada con el margen nuevo, así que un segundo
		 * "coinciden" mediría contra el nuevo y los que quedaron atrás ya no entrarían.
		 */
		DB::transaction(function () use ($article_ids, $price_type, $porcentaje_nuevo, $incluir_precio_fijado_a_mano) {

			foreach (array_chunk($article_ids, Self::PIVOTS_POR_UPDATE) as $tanda_de_ids) {

				DB::table('article_price_type')
					->where('price_type_id', $price_type->id)
					->whereIn('article_id', $tanda_de_ids)
					->update(['percentage' => $porcentaje_nuevo]);

				if ($incluir_precio_fijado_a_mano) {

					DB::table('article_price_type')
						->where('price_type_id', $price_type->id)
						->whereIn('article_id', $tanda_de_ids)
						->where('setear_precio_final', 1)
						->update(['setear_precio_final' => 0]);
				}
			}
		});

		Log::info('sincronizar_margen: lista '.$price_type->id.', alcance '.$alcance
			.($incluir_precio_fijado_a_mano ? ' (con precio fijado a mano)' : '')
			.', margen '.(is_null($porcentaje_actual) ? 'null' : $porcentaje_actual).' -> '.(is_null($porcentaje_nuevo) ? 'null' : $porcentaje_nuevo)
			.' en '.count($article_ids).' articulos');

		Self::dispatch_recalculate_for_articles($article_ids, $price_type->user_id, 'listas_de_precio', $price_type->name);

		return count($article_ids);
	}

	/**
	 * La notificación que vuelve en la respuesta del PUT después de sincronizar (la SPA muestra
	 * `response.data.notifications` en src/main.js).
	 *
	 * @param  int $cantidad  Lo que devolvió sincronizar_margen().
	 * @return array{message: string, type: string}
	 */
	static function notificacion_de_sincronizar_margen($cantidad) {

		if ($cantidad == 0) {
			return [
				'message' => 'No habia articulos para actualizar con ese margen.',
				'type'    => 'info',
			];
		}

		$articulos = $cantidad == 1
			? '1 articulo'
			: number_format($cantidad, 0, ',', '.').' articulos';

		return [
			'message' => 'Se actualizo el margen de '.$articulos.'. Los precios se recalculan en segundo plano.',
			'type'    => 'success',
		];
	}

	/**
	 * 🔴 LA consulta de los conjuntos: una sola, para el preview y para la sincronización. Si se
	 * cambia, cambian los dos a la vez y el número que ve el dueño sigue siendo el que se actualiza.
	 *
	 * Base: los pivots `article_price_type` de la lista cuyo artículo NO está borrado (misma
	 * semántica que `$price_type->articles()`, que es un belongsToMany sobre Article con
	 * SoftDeletes). Encima:
	 *  - Sin el tilde (o con alcance `coinciden`, donde el tilde no aplica): afuera los artículos
	 *    que tienen el precio fijado a mano en esta lista, o sea los que tienen ALGUNA fila de esta
	 *    lista con `setear_precio_final = 1`. Se mide por artículo y no por fila para que, si la
	 *    lista quedó atada dos veces con filas distintas, `todos` sin el tilde siga siendo
	 *    exactamente `total - con precio fijado a mano`.
	 *  - Alcance `coinciden`: además, fila con `percentage` igual al margen actual (normalizado) o
	 *    NULL (= usa el margen de la lista). Si el margen actual es NULL, solo los NULL.
	 *
	 * Devuelve el builder sin select: contar_articulos() e ids_de_articulos() le ponen lo suyo.
	 *
	 * @param  PriceType   $price_type
	 * @param  string      $alcance                       ALCANCE_COINCIDEN o ALCANCE_TODOS.
	 * @param  string|null $porcentaje_actual             Ya normalizado (porcentaje_o_null()).
	 * @param  bool        $incluir_precio_fijado_a_mano
	 * @return \Illuminate\Database\Query\Builder
	 */
	protected static function consulta_de_articulos_del_margen($price_type, $alcance, $porcentaje_actual, $incluir_precio_fijado_a_mano) {

		$consulta = Self::consulta_base_de_pivots($price_type);

		$excluir_precio_fijado_a_mano = $alcance === Self::ALCANCE_COINCIDEN || !$incluir_precio_fijado_a_mano;

		if ($excluir_precio_fijado_a_mano) {

			$price_type_id = $price_type->id;

			$consulta->whereNotExists(function ($sub) use ($price_type_id) {
				$sub->select(DB::raw(1))
					->from('article_price_type as fijado')
					->whereColumn('fijado.article_id', 'article_price_type.article_id')
					->where('fijado.price_type_id', $price_type_id)
					->where('fijado.setear_precio_final', 1);
			});
		}

		if ($alcance === Self::ALCANCE_COINCIDEN) {

			if (is_null($porcentaje_actual)) {

				$consulta->whereNull('article_price_type.percentage');

			} else {

				$consulta->where(function ($q) use ($porcentaje_actual) {
					$q->where('article_price_type.percentage', $porcentaje_actual)
						->orWhereNull('article_price_type.percentage');
				});
			}
		}

		return $consulta;
	}

	/**
	 * Los artículos (no borrados) de la lista que tienen el precio fijado a mano en ella: alguna
	 * fila del pivot con `setear_precio_final = 1`.
	 *
	 * @param  PriceType $price_type
	 * @return \Illuminate\Database\Query\Builder
	 */
	protected static function consulta_de_articulos_con_precio_fijado_a_mano($price_type) {

		return Self::consulta_base_de_pivots($price_type)
					->where('article_price_type.setear_precio_final', 1);
	}

	/**
	 * Los pivots de la lista con su artículo vivo (no borrado).
	 *
	 * @param  PriceType $price_type
	 * @return \Illuminate\Database\Query\Builder
	 */
	protected static function consulta_base_de_pivots($price_type) {

		return DB::table('article_price_type')
					->join('articles', 'articles.id', '=', 'article_price_type.article_id')
					->where('article_price_type.price_type_id', $price_type->id)
					->whereNull('articles.deleted_at');
	}

	/**
	 * Cuántos artículos DISTINTOS devuelve una consulta de pivots.
	 *
	 * @param  \Illuminate\Database\Query\Builder $consulta
	 * @return int
	 */
	protected static function contar_articulos($consulta) {

		return (int) $consulta->distinct()->count('article_price_type.article_id');
	}

	/**
	 * Los ids DISTINTOS de artículo de una consulta de pivots, como enteros y ordenados.
	 *
	 * @param  \Illuminate\Database\Query\Builder $consulta
	 * @return int[]
	 */
	protected static function ids_de_articulos($consulta) {

		$ids = $consulta->distinct()
						->orderBy('article_price_type.article_id')
						->pluck('article_price_type.article_id')
						->all();

		return array_map('intval', $ids);
	}

	/**
	 * Un margen tal como puede venir (de la fila, del request, con coma decimal) en el formato del
	 * pivot ("30.00"), o null si está vacío. Mismo criterio que sync_existing_articles_percentage()
	 * para el valor nuevo: null o '' es "sin margen".
	 *
	 * @param  mixed $porcentaje
	 * @return string|null
	 */
	protected static function porcentaje_o_null($porcentaje) {

		if (is_null($porcentaje) || $porcentaje === '') {
			return null;
		}

		return Self::normalize_decimal_percentage($porcentaje);
	}

	/*
	 * ------------------------------------------------------------------------------------------
	 * Lista de precios obligatoria en ventas y presupuestos (misión vender-lista-obligatoria,
	 * 17/9/2026). El porqué de cada decisión está en el docblock de la clase.
	 * ------------------------------------------------------------------------------------------
	 */

	/**
	 * Si a esta cuenta hay que exigirle lista de precios en cada venta y presupuesto.
	 *
	 * Las tres condiciones, en orden de costo: el flag del dueño (sin query si el modelo ya
	 * vino), la extensión de rangos (una query sobre el pivote si la relación no está cargada) y
	 * que exista al menos una lista del dueño (una query). Cualquiera que falle corta.
	 *
	 * @param  \App\Models\User|null  $user  Dueño o empleado; se resuelve al dueño. Null = el autenticado.
	 * @return bool
	 */
	static function requiere_lista_de_precios($user = null) {

		$owner = self::owner_de($user);

		if (is_null($owner)) {
			return false;
		}

		if (!UserHelper::uses_listas_de_precio($owner)) {
			return false;
		}

		if (UserHelper::hasExtencion(self::EXTENCION_RANGOS, $owner)) {
			return false;
		}

		return PriceType::where('user_id', $owner->id)->exists();
	}

	/**
	 * Un `price_type_id` tal como llega del request, convertido a lo único que puede ser: un id
	 * entero positivo, o null.
	 *
	 * null, '' y 0/'0' son "ninguna lista" (ver el docblock de la clase por el 0 de golonorte);
	 * lo no numérico y lo negativo también, porque no hay lista que se llame así. No se tira
	 * ninguna excepción a propósito: el que llama decide si el null es un rechazo o un valor
	 * válido según la cuenta.
	 *
	 * @param  mixed  $valor
	 * @return int|null
	 */
	static function normalizar_price_type_id($valor) {

		if (is_null($valor) || is_bool($valor) || is_array($valor) || is_object($valor)) {
			return null;
		}

		if (!is_numeric($valor)) {
			return null;
		}

		$id = (int) $valor;

		if ($id <= 0) {
			return null;
		}

		return $id;
	}

	/**
	 * La lista «Precio final» de una cuenta que no tiene otra, o null.
	 *
	 * Es lo único que le permite a la API completar un comprobante que llegó sin lista (el porqué está
	 * en el docblock de la clase). Una lista propia, o la «Precio final» junto con otra, dan null: ahí
	 * el renglón depende de la lista y se sigue exigiendo. La extensión de rangos también: esa cuenta
	 * vende sin lista de comprobante a propósito.
	 *
	 * 🔴 El flag se lee de la BASE y no del modelo: `UserHelper::user()` devuelve el usuario que quedó en
	 * la sesión al entrar, y en una pestaña abierta durante la migración sigue diciendo flag 0.
	 *
	 * @param  \App\Models\User|null  $user  Dueño o empleado; se resuelve al dueño. Null = el autenticado.
	 * @return \App\Models\PriceType|null
	 */
	static function lista_precio_final_unica($user = null) {

		$owner = self::owner_de($user);

		if (is_null($owner)) {
			return null;
		}

		$listas = PriceType::where('user_id', $owner->id)->limit(2)->get();

		if (count($listas) !== 1 || !self::es_lista_precio_final($listas[0])) {
			return null;
		}

		if (UserHelper::hasExtencion(self::EXTENCION_RANGOS, $owner)) {
			return null;
		}

		if (!User::where('id', $owner->id)->where('listas_de_precio', 1)->exists()) {
			return null;
		}

		return $listas[0];
	}

	/**
	 * La lista con la que se guarda un alta: la del request, la única «Precio final» de la cuenta, la
	 * del cliente, o ninguna.
	 *
	 * La lista del cliente es el ÚNICO default que se aplica fuera de la «Precio final», y por qué se
	 * puede aplicar está en el docblock de la clase: es la que el front usa para preciar cuando hay
	 * cliente con lista, así que los renglones ya vienen cobrados con ella. Un cliente con
	 * `price_type_id` en 0 cuenta como cliente sin lista. Con la «Precio final» sola, la del cliente no
	 * puede ser otra que esa o una que ya no existe: por eso va primero.
	 *
	 * @param  mixed                    $price_type_id_del_request
	 * @param  \App\Models\Client|null  $client                     El cliente de la venta o del presupuesto, ya cargado; null si es de mostrador.
	 * @param  \App\Models\User|null    $user                       Dueño o empleado; null = el autenticado.
	 * @return int|null
	 */
	static function resolver_price_type_id_para_guardar($price_type_id_del_request, $client, $user = null) {

		$price_type_id = self::resolver_price_type_id_para_actualizar($price_type_id_del_request, $user);

		if (!is_null($price_type_id)) {
			return $price_type_id;
		}

		if (!is_null($client)) {
			return self::normalizar_price_type_id($client->price_type_id);
		}

		return null;
	}

	/**
	 * La lista con la que se guarda una edición cuando el request manda la clave: la del request, la
	 * única «Precio final» de la cuenta, o ninguna. No mira al cliente: los renglones de un comprobante
	 * guardado ya están preciados y solo la «Precio final» sola no cambia lo que dicen.
	 *
	 * @param  mixed                  $price_type_id_del_request
	 * @param  \App\Models\User|null  $user  Dueño o empleado; null = el autenticado.
	 * @return int|null
	 */
	static function resolver_price_type_id_para_actualizar($price_type_id_del_request, $user = null) {

		$price_type_id = self::normalizar_price_type_id($price_type_id_del_request);

		if (!is_null($price_type_id)) {
			return $price_type_id;
		}

		$lista = self::lista_precio_final_unica($user);

		return is_null($lista) ? null : (int) $lista->id;
	}

	/**
	 * El texto del 422 para una venta. Es lo que ve el vendedor, también con la SPA anterior (que
	 * muestra `err.response.data.message` en su catch genérico): por eso dice "recargá la página",
	 * que es a la vez lo que destraba el catálogo de listas que no llegó y lo que trae el bundle
	 * nuevo.
	 *
	 * @return string
	 */
	static function mensaje_sin_lista() {
		return self::armar_mensaje_sin_lista('la venta');
	}

	/**
	 * El mismo texto, para un presupuesto.
	 *
	 * @return string
	 */
	static function mensaje_sin_lista_presupuesto() {
		return self::armar_mensaje_sin_lista('el presupuesto');
	}

	/**
	 * @param  string  $documento  'la venta' o 'el presupuesto'.
	 * @return string
	 */
	protected static function armar_mensaje_sin_lista($documento) {
		return 'Esta cuenta trabaja con listas de precios y '.$documento.' no tiene ninguna. '
			.'Elegí una lista de precios; si no aparece ninguna, recargá la página.';
	}

	/**
	 * El dueño de la cuenta a partir de cualquier usuario: el mismo criterio que
	 * `UserHelper::uses_listas_de_precio()`, porque el flag, las extensiones y las listas
	 * cuelgan todas del dueño y un empleado no tiene ninguna de las tres.
	 *
	 * @param  \App\Models\User|null  $user  Null = el autenticado, resuelto al dueño por UserHelper.
	 * @return \App\Models\User|null
	 */
	protected static function owner_de($user) {

		$candidate = $user ?? UserHelper::user(true);

		if (is_null($candidate)) {
			return null;
		}

		if ($candidate->owner_id) {

			$owner = $candidate->owner ?? User::find($candidate->owner_id);

			return $owner ? $owner : null;
		}

		return $candidate;
	}

	// ═════════════════════════════════════════════════════════════════════════════════════════
	//  La lista «Precio final» (misión prueba-listas-siempre, 3/11/2026)
	// ═════════════════════════════════════════════════════════════════════════════════════════

	/**
	 * Nombre con el que nace la lista «Precio final» (user setup, demo setup y el comando de
	 * migración). Es un nombre, no una clave: la marca es `price_types.es_precio_final`, y el dueño
	 * puede renombrarla sin que deje de ser la de precio final.
	 *
	 * @var string
	 */
	const NOMBRE_PRECIO_FINAL = 'Precio final';

	/**
	 * Memo por proceso de la lista «Precio final» de cada dueño: `setFinalPrice()` la pregunta por
	 * artículo (un recálculo del catálogo son decenas de miles de llamadas) y la lista no cambia en
	 * el medio. `[user_id => ['lista' => PriceType|null, 'desde' => int]]`; null = ese dueño no tiene.
	 *
	 * 🔴 Con vencimiento (MEMO_SEGUNDOS): un worker de la cola es un proceso largo que atiende a
	 * muchos dueños, y si memorizara "no tiene" para siempre, los recálculos que corran después de
	 * que el comando `listas:migrar-a-precio-final` creó la lista seguirían sin espejarla hasta que el
	 * worker se reinicie. Con el vencimiento, lo peor es un minuto. Ver olvidar_precio_final().
	 *
	 * @var array
	 */
	protected static $memo_precio_final = array();

	/** Segundos que vale una entrada del memo. */
	const MEMO_SEGUNDOS = 60;

	/**
	 * ¿Esta lista es la «Precio final» del dueño? Compara con 1 (nunca "!= 0"): NULL y 0 son una
	 * lista común.
	 *
	 * @param  \App\Models\PriceType|object|array|null  $price_type
	 * @return bool
	 */
	static function es_lista_precio_final($price_type) {

		if (is_null($price_type)) {
			return false;
		}

		if (is_array($price_type)) {
			return isset($price_type['es_precio_final']) && (int) $price_type['es_precio_final'] === 1;
		}

		return isset($price_type->es_precio_final) && (int) $price_type->es_precio_final === 1;
	}

	/**
	 * La lista «Precio final» del dueño, o null si no tiene (una cuenta con listas propias, o una
	 * cuenta todavía sin migrar). Un empleado se resuelve a su dueño. Memorizada por proceso.
	 *
	 * @param  int|\App\Models\User|null  $user  Id o modelo del usuario; null = el autenticado.
	 * @return \App\Models\PriceType|null
	 */
	static function lista_precio_final($user = null) {

		$owner_id = self::owner_id_de($user);

		if (is_null($owner_id)) {
			return null;
		}

		if (
			isset(self::$memo_precio_final[$owner_id])
			&& (time() - self::$memo_precio_final[$owner_id]['desde']) < self::MEMO_SEGUNDOS
		) {
			return self::$memo_precio_final[$owner_id]['lista'];
		}

		$lista = PriceType::where('user_id', $owner_id)
							->where('es_precio_final', 1)
							->orderBy('id')
							->first();

		self::$memo_precio_final[$owner_id] = array('lista' => $lista, 'desde' => time());

		return $lista;
	}

	/**
	 * ¿El dueño tiene lista «Precio final»? Azúcar sobre lista_precio_final().
	 *
	 * @param  int|\App\Models\User|null  $user
	 * @return bool
	 */
	static function tiene_lista_precio_final($user = null) {
		return !is_null(self::lista_precio_final($user));
	}

	/**
	 * Olvida el memo de un dueño (o de todos): se llama al crear o borrar la lista «Precio final»,
	 * y lo usan los tests, que crean y borran listas dentro del mismo proceso.
	 *
	 * @param  int|null  $owner_id  Null = todos.
	 * @return void
	 */
	static function olvidar_precio_final($owner_id = null) {

		if (is_null($owner_id)) {
			self::$memo_precio_final = array();
			return;
		}

		unset(self::$memo_precio_final[(int) $owner_id]);
	}

	/**
	 * Crea la lista «Precio final» de un dueño, o devuelve la que ya tiene (idempotente).
	 *
	 * Nace sin margen por defecto (`percentage` null: el margen es el del artículo), con
	 * `setear_precio_final` en 0, visible al público y, salvo que se pida otra, con la `position` más
	 * alta del dueño + 1, que es lo que la hace la lista POR DEFECTO de Vender y del listado
	 * (`ArticlePricesHelper::resolver_precio_de_venta()`, rama 4: la de mayor position). En un negocio
	 * que no tiene otras listas, position 1.
	 *
	 * @param  int       $owner_id
	 * @param  int|null  $position        Si se pasa, se respeta tal cual.
	 * @param  bool      $sin_observers   true = sin disparar el observer de PriceType (no le crea un
	 *                                    diseño de etiquetas): lo usa el comando de migración, para un
	 *                                    dueño que ya tiene su etiqueta genérica.
	 * @return \App\Models\PriceType
	 */
	static function crear_lista_precio_final($owner_id, $position = null, $sin_observers = false) {

		$owner_id = (int) $owner_id;

		$existente = PriceType::where('user_id', $owner_id)->where('es_precio_final', 1)->orderBy('id')->first();

		if (!is_null($existente)) {
			self::olvidar_precio_final($owner_id);
			return $existente;
		}

		if (is_null($position)) {
			$mayor = PriceType::where('user_id', $owner_id)->max('position');
			$position = is_null($mayor) ? 1 : ((int) $mayor) + 1;
		}

		$atributos = array(
			'num'                                   => (int) PriceType::where('user_id', $owner_id)->count() + 1,
			'name'                                  => self::NOMBRE_PRECIO_FINAL,
			'percentage'                            => null,
			'position'                              => (int) $position,
			'ocultar_al_publico'                    => 0,
			'incluir_en_lista_de_precios_de_excel'  => 1,
			'setear_precio_final'                   => 0,
			'apply_percentage_on_existing_articles' => 1,
			'update_existing_articles_percentage_mode' => 'none',
			'es_precio_final'                       => 1,
			'user_id'                               => $owner_id,
		);

		$crear = function () use ($atributos) {
			return PriceType::create($atributos);
		};

		$lista = $sin_observers ? PriceType::withoutEvents($crear) : $crear();

		self::olvidar_precio_final($owner_id);

		return $lista;
	}

	/**
	 * Las listas que entran a los MOTORES de listas (`aplicar_precios_segun_listas_de_precios()` y
	 * `aplicar_precios_por_price_type_y_moneda()`): todas menos la «Precio final», que no se calcula
	 * por ninguna cadena de listas sino que espeja el precio del artículo al final de
	 * `setFinalPrice()`. Acepta una colección o un array y devuelve lo mismo que recibió, filtrado.
	 *
	 * @param  \Illuminate\Support\Collection|array|null  $price_types
	 * @return \Illuminate\Support\Collection|array|null
	 */
	static function sin_la_lista_precio_final($price_types) {

		if (is_null($price_types)) {
			return null;
		}

		if (is_array($price_types)) {
			return array_values(array_filter($price_types, function ($price_type) {
				return !self::es_lista_precio_final($price_type);
			}));
		}

		return $price_types->filter(function ($price_type) {
			return !self::es_lista_precio_final($price_type);
		})->values();
	}

	/**
	 * ¿El dueño trabaja con listas? El flag prendido, salvo que la única lista sea la «Precio final»: ahí
	 * la interfaz se comporta como la de un negocio sin listas —etiquetas de góndola, opciones por lista—,
	 * igual que `muestra_sucursales` de la SPA con una sola sucursal. Con el flag y cero listas da true,
	 * como el flag solo.
	 * Es el gemelo de `price_type/muestra_listas` de la SPA y los dos tienen que decir lo mismo.
	 *
	 * @param  int|\App\Models\User|null  $user
	 * @return bool
	 */
	static function muestra_listas($user = null) {

		$owner = self::owner_de(is_int($user) || is_string($user) ? User::find($user) : $user);

		if (is_null($owner) || !UserHelper::uses_listas_de_precio($owner)) {
			return false;
		}

		return !self::solo_lista_precio_final($owner);
	}

	/**
	 * ¿El precio de esta cuenta se carga en el ARTÍCULO? O sea: tiene la lista «Precio final» y
	 * ninguna otra, que es un negocio que hasta ayer no tenía listas. Es la pregunta de todo lo que
	 * vive FUERA de setFinalPrice() y decide con el flag crudo (la masiva, el asistente, el Excel,
	 * los mails): para esta cuenta el margen y el precio manual del artículo siguen mandando, igual
	 * que antes de prender el flag.
	 *
	 * 🔴 No es la negación de muestra_listas(): una cuenta sin el flag también da muestra_listas() = false
	 * y no tiene que cambiar en nada.
	 *
	 * @param  int|\App\Models\User|null  $user
	 * @return bool
	 */
	static function solo_lista_precio_final($user = null) {

		$lista = self::lista_precio_final($user);

		if (is_null($lista)) {
			return false;
		}

		return !PriceType::where('user_id', $lista->user_id)->where('id', '!=', $lista->id)->exists();
	}

	/**
	 * La moneda NATIVA del precio de un artículo en una cuenta: dólares (2) si el costo está en dólares
	 * y el dueño NO cotiza los precios a pesos (`users.cotizar_precios_en_dolares` apagado), porque en
	 * ese caso `setFinalPrice()` no cotiza y `articles.final_price` queda en dólares; pesos (1) en
	 * cualquier otro caso. Es la moneda en la que está `articles.final_price`, y la que la SPA asume
	 * (`article_simbolo_moneda()`, `convertir_precio_a_moneda_de_la_venta()`).
	 *
	 * @param  \App\Models\Article  $article
	 * @param  \App\Models\User     $user  El dueño.
	 * @return int  1 pesos, 2 dólares.
	 */
	static function moneda_nativa_del_precio($article, $user) {

		if (!empty($article->cost_in_dollars) && empty($user->cotizar_precios_en_dolares)) {
			return 2;
		}

		return 1;
	}

	/**
	 * Un precio en la moneda pedida: el mismo número si ya está en ella o no se pidió ninguna, y si no,
	 * convertido con el dólar de la cuenta. Null si hay que convertir y la cuenta no tiene dólar: no se
	 * inventa una cotización.
	 *
	 * @param  float|string|null  $precio
	 * @param  int                $moneda_del_precio  1 pesos, 2 dólares.
	 * @param  int|string|null    $moneda_pedida
	 * @param  float|string|null  $dolar              `users.dollar`.
	 * @return float|null
	 */
	static function precio_en_moneda($precio, $moneda_del_precio, $moneda_pedida, $dolar) {

		if (is_null($precio) || empty($moneda_pedida) || (int) $moneda_pedida === (int) $moneda_del_precio) {
			return is_null($precio) ? null : (float) $precio;
		}

		if ((float) $dolar <= 0) {
			return null;
		}

		return (int) $moneda_pedida === 2 ? (float) $precio / (float) $dolar : (float) $precio * (float) $dolar;
	}

	/**
	 * La moneda de la fila de «Precio final» que lleva el tilde «Cotizar desde la otra moneda»: la
	 * regla de Lucas (decisión D3), la misma que `PriceTypeMonedas.vue` usa para una fila nueva.
	 * `users.cotizar_precios_en_dolares` prendido → la fila en dólares; apagado → la fila en pesos.
	 * La fila que queda SIN el tilde es la que se edita en la tarjeta.
	 *
	 * @param  \App\Models\User  $user  El dueño.
	 * @return int  1 pesos, 2 dólares.
	 */
	static function moneda_que_se_cotiza($user) {

		return empty($user->cotizar_precios_en_dolares) ? 1 : 2;
	}

	/**
	 * El id del dueño a partir de un id, un modelo o null (el autenticado).
	 *
	 * @param  int|\App\Models\User|null  $user
	 * @return int|null
	 */
	protected static function owner_id_de($user) {

		if (is_int($user) || (is_string($user) && is_numeric($user))) {
			return self::dueno_de_la_cuenta((int) $user);
		}

		$owner = self::owner_de($user);

		return is_null($owner) ? null : (int) $owner->id;
	}
}