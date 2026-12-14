<?php

namespace App\Http\Controllers\Helpers;

use App\Events\CompanyOwnerContextUpdated;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Log;

class UserHelper {

    /**
     * Valida el artículo que el dueño elige para que sus precios escritos en Personalizado reciban el
     * descuento del medio de pago (`users.custom_price_payment_discount_article_id`).
     *
     * @param User $owner Dueño del negocio que guarda la opción.
     * @param mixed $article_id Valor recibido: vacío, 0 o null apagan la opción.
     * @return int|null|false null si se apaga, el id si el artículo es del negocio, false si es de otro negocio o no existe.
     */
    static function articulo_para_descuento_de_pago_en_personalizado($owner, $article_id) {
        // Vacío, 0 o null: la opción queda apagada.
        if ($article_id === null || $article_id === '' || (int) $article_id === 0) {
            return null;
        }

        // El artículo debe pertenecer al negocio (articles.user_id = dueño).
        $article = \App\Models\Article::where('id', (int) $article_id)
                                        ->where('user_id', $owner->id)
                                        ->first();

        return $article ? (int) $article->id : false;
    }

    static function user($from_owner = true) {
        if (session()->has('auth_user')) {
            return $from_owner ? session('owner') : session('auth_user');
        }

        $auth_user = Auth::user();

        if ($auth_user) {
            $user_id = $from_owner && $auth_user->owner_id ? $auth_user->owner_id : $auth_user->id;
            return User::find($user_id);
        }

        return null;
    }

    static function userId($from_owner = true) {
        $user = self::user($from_owner);
        return $user ? $user->id : config('app.USER_ID');
    }

    static function getFullModel($from_owner = true) {
        $id = self::userId($from_owner);
        return User::where('id', $id)->withAll()->first();
    }

    static function default_user() {
        return User::where('company_name', 'Autopartes Boxes')->first();
    }

    static function checkUserTrial($user = null) {
        $user = $user ?: self::getFullModel();
        $expired_at = $user->expired_at;
        $user->trial_expired = $expired_at && $expired_at->lte(Carbon::now());
        return $user;
    }

    static function hasExtencion($extencion_slug, $user = null) {
        $user = $user ?? self::user();
        if (is_null($user)) {
            return false;
        }

        // «Vender en dólares» ya no es sólo la extensión: es la configuración del dueño (misión
        // venta-en-dolares). El resto de los slugs se siguen leyendo de la fila de extensiones.
        if ($extencion_slug === 'ventas_en_dolares') {
            return self::vende_en_dolares($user);
        }

        return collect($user->extencions)->contains('slug', $extencion_slug);
    }

    /**
     * El dueño del negocio a partir de un usuario cualquiera (dueño o empleado).
     *
     * @param  \App\Models\User|null  $user  Sin dato usa el dueño de la sesión.
     * @return \App\Models\User|null  null si no hay usuario o su dueño no existe.
     */
    protected static function dueno_de_la_cuenta($user = null) {
        $candidate = $user ?? self::user(true);

        if (!$candidate) {
            return null;
        }

        if ($candidate->owner_id) {
            return $candidate->owner ?? User::find($candidate->owner_id);
        }

        return $candidate;
    }

    /**
     * Memoria por proceso de la columna `users.vende_en_dolares`: `[user_id => [valor|null, instante]]`.
     *
     * La usa HistorialPreciosService::foto(), que corre por cada tanda de artículos y necesita saber si el
     * dueño vende en dólares SIN agregar consultas (hay tests que miden las consultas exactas de la ficha, de
     * la compra, del recálculo en lote y de la sincronización de descuentos). Se llena sola cada vez que se
     * carga o se guarda un User (eventos `retrieved` y `saved`, registrados en AppServiceProvider), incluida la
     * foto del dueño en sesión; sólo para un dueño que nadie cargó, foto() hace UNA lectura (query builder) por
     * proceso y por dueño.
     *
     * 🔴 RIESGO Y MITIGACIÓN. Un worker de cola largo podría quedarse con un valor viejo si OTRO proceso cambia
     * la opción. Se mitiga con una vigencia corta (VIGENCIA_FLAG_EN_SEGUNDOS): pasada, se relee. Un cambio en
     * el mismo proceso se ve al instante (`saved`). Ante la duda, `olvidar_flag_en_memoria()` la vacía.
     *
     * @var array
     */
    protected static $flag_en_memoria = [];

    /** Segundos que se confía en un valor memorizado antes de releerlo de la base. */
    const VIGENCIA_FLAG_EN_SEGUNDOS = 30;

    /**
     * Anota el flag de un User recién cargado o guardado, si su foto trae la columna.
     *
     * @param  \App\Models\User  $user
     * @return void
     */
    public static function recordar_flag_en_memoria($user)
    {
        if (!$user || !array_key_exists('vende_en_dolares', $user->getAttributes())) {
            return;
        }

        $valor = $user->getAttributes()['vende_en_dolares'];

        self::$flag_en_memoria[(int) $user->id] = [is_null($valor) ? null : (int) $valor, time()];
    }

    /**
     * Vacía la memoria del flag (tests y procesos largos).
     *
     * @return void
     */
    public static function olvidar_flag_en_memoria()
    {
        self::$flag_en_memoria = [];
    }

    /**
     * El flag `vende_en_dolares` de varios dueños (null, 0 o 1 por id), de memoria; los que no estén (o estén
     * vencidos) se leen en UNA consulta y quedan memorizados.
     *
     * @param  int[]  $user_ids
     * @return array  [user_id => int|null]
     */
    public static function flags_vende_en_dolares_de(array $user_ids)
    {
        $resultado = [];
        $faltan = [];
        $ahora = time();

        foreach ($user_ids as $user_id) {
            $user_id = (int) $user_id;
            if (isset(self::$flag_en_memoria[$user_id]) && ($ahora - self::$flag_en_memoria[$user_id][1]) <= self::VIGENCIA_FLAG_EN_SEGUNDOS) {
                $resultado[$user_id] = self::$flag_en_memoria[$user_id][0];
            } else {
                $faltan[] = $user_id;
            }
        }

        if (count($faltan) > 0) {
            $leidos = DB::table('users')->whereIn('id', $faltan)->pluck('vende_en_dolares', 'id');
            foreach ($faltan as $user_id) {
                $valor = $leidos->has($user_id) && !is_null($leidos[$user_id]) ? (int) $leidos[$user_id] : null;
                self::$flag_en_memoria[$user_id] = [$valor, $ahora];
                $resultado[$user_id] = $valor;
            }
        }

        return $resultado;
    }

    /**
     * La columna `users.vende_en_dolares` del dueño: null (todavía no migrado), 0 o 1.
     *
     * 🔴 La foto del dueño que guarda la sesión puede ser ANTERIOR a la columna (una sesión abierta
     * antes del despliegue): ahí el atributo directamente no existe y se relee de la base. Con la
     * columna en la foto, que es el caso normal, no cuesta ninguna consulta (el recálculo en lote
     * cuenta sus consultas por tanda).
     *
     * @param  \App\Models\User  $owner
     * @return int|null
     */
    protected static function flag_vende_en_dolares($owner) {
        if (array_key_exists('vende_en_dolares', $owner->getAttributes())) {
            $valor = $owner->getAttributes()['vende_en_dolares'];
        } else {
            try {
                $valor = User::where('id', $owner->id)->value('vende_en_dolares');
            } catch (\Throwable $e) {
                // El código llegó antes que la migración: sin columna es «todavía no migrado».
                Log::warning('vende_en_dolares: no se pudo leer users.vende_en_dolares del dueño '.$owner->id.': '.$e->getMessage());
                $valor = null;
            }
        }

        return is_null($valor) ? null : (int) $valor;
    }

    /**
     * ¿El dueño tiene la fila de la extensión `ventas_en_dolares`? Es la lectura CRUDA, sin pasar por
     * la configuración: sirve para saber si la cuenta es «legada» (motor de listas por moneda de
     * siempre) y para que el comando de migración de datos decida el valor inicial.
     *
     * @param  \App\Models\User|null  $user  Dueño, empleado o null (el dueño de la sesión).
     * @return bool
     */
    static function tiene_extension_ventas_en_dolares_cruda($user = null) {
        $owner = self::dueno_de_la_cuenta($user);

        if (!$owner) {
            return false;
        }

        return collect($owner->extencions)->contains('slug', 'ventas_en_dolares');
    }

    /**
     * ¿Este negocio vende en dólares? Es lo que contesta `hasExtencion('ventas_en_dolares')`:
     * 1 = sí, 0 = no (aunque tenga la extensión: manda lo que eligió el dueño) y NULL = todavía no
     * migrado, se lee como la extensión de siempre.
     *
     * Para TODO lo de presentación y lectura (cuentas en dólares, moneda en ventas, exportes,
     * asistente). Para elegir el MOTOR de precios usar motor_precios_por_moneda().
     *
     * @param  \App\Models\User|null  $user  Dueño o empleado; se resuelve al dueño.
     * @return bool
     */
    static function vende_en_dolares($user = null) {
        $owner = self::dueno_de_la_cuenta($user);

        if (!$owner) {
            return false;
        }

        $flag = self::flag_vende_en_dolares($owner);

        if (!is_null($flag)) {
            return $flag === 1;
        }

        return self::tiene_extension_ventas_en_dolares_cruda($owner);
    }

    /**
     * ¿Las listas de la cuenta se calculan con el motor LEGADO por moneda (article_price_type_monedas)?
     * Sólo la cuenta que vende en dólares Y tiene la extensión desde antes: su motor queda exactamente
     * como siempre. Es lo que reemplaza a `hasExtencion('ventas_en_dolares')` donde la pregunta es
     * «con qué motor calculo», porque un negocio que sólo prendió la configuración (sin extensión) no
     * puede cambiar los precios en pesos que hoy calcula el motor en pesos.
     *
     * @param  \App\Models\User|null  $user
     * @return bool
     */
    static function motor_precios_por_moneda($user = null) {
        return self::vende_en_dolares($user) && self::tiene_extension_ventas_en_dolares_cruda($user);
    }

    /**
     * ¿La cuenta es «híbrida»? Vende en dólares pero NO tiene la extensión: los pesos los calcula el
     * motor en pesos de siempre (y escribe la pivot que lee la tienda) y los dólares se agregan arriba
     * (ArticlePriceTypeMonedaHelper::aplicar_otra_moneda_sobre_la_pivot()).
     *
     * @param  \App\Models\User|null  $user
     * @return bool
     */
    static function listas_en_dolares_sobre_pesos($user = null) {
        return self::vende_en_dolares($user) && !self::tiene_extension_ventas_en_dolares_cruda($user);
    }

    /**
     * Indica si la empresa (usuario dueño) trabaja con listas de precio / márgenes por lista.
     * Usa la columna users.listas_de_precio del owner, no la extensión.
     *
     * @param User|null $user Usuario autenticado, dueño o cualquier modelo User; se resuelve al owner si tiene owner_id.
     * @return bool
     */
    static function uses_listas_de_precio($user = null) {
        $candidate = $user ?? self::user(true);
        if (!$candidate) {
            return false;
        }

        if ($candidate->owner_id) {
            $owner = $candidate->owner ?? User::find($candidate->owner_id);
            if (!$owner) {
                return false;
            }
            return (bool) $owner->listas_de_precio;
        }

        return (bool) $candidate->listas_de_precio;
    }

    /**
     * Memo por proceso de opera_en_dolares(): `[owner_id => ['opera' => bool, 'desde' => int]]`.
     *
     * @var array
     */
    protected static $memo_opera_en_dolares = array();

    /** Segundos que vale una entrada del memo (el mismo criterio que la lista «Precio final»). */
    const MEMO_OPERA_EN_DOLARES_SEGUNDOS = 60;

    /**
     * ¿Este negocio opera en dólares? Reemplaza a los gates de PRESENTACIÓN sobre la extensión
     * `ventas_en_dolares` (misión prueba-listas-siempre, 3/11/2026, C8): las ventas en dólares pasaron
     * al núcleo, así que un negocio sin la extensión que vende o gasta en dólares tiene que ver esa
     * dimensión en el asistente y en los reportes, y uno que nunca los usó sigue viendo lo de siempre.
     *
     * 🔴 La elección del MOTOR de precios NO sale de acá ni de `hasExtencion('ventas_en_dolares')` (que desde la
     * misión venta-en-dolares contesta la configuración «Vendo en dólares»): la decide `motor_precios_por_moneda()`.
     * Esto es solo para qué se muestra.
     *
     * Las dos consultas se memorizan: el asistente pregunta en cada herramienta, y `expenses` no tiene
     * índice para esto (se recorre entera). Un minuto de atraso, en el peor caso, para el primer
     * comprobante en dólares de un negocio. `expenses` no tiene borrado lógico; `sales`, sí.
     *
     * @param  \App\Models\User|null  $user
     * @return bool
     */
    static function opera_en_dolares($user) {

        if (is_null($user)) {
            return false;
        }

        if (self::hasExtencion('ventas_en_dolares', $user)) {
            return true;
        }

        $owner_id = $user->owner_id ? (int) $user->owner_id : (int) $user->id;

        if (
            isset(self::$memo_opera_en_dolares[$owner_id])
            && (time() - self::$memo_opera_en_dolares[$owner_id]['desde']) < self::MEMO_OPERA_EN_DOLARES_SEGUNDOS
        ) {
            return self::$memo_opera_en_dolares[$owner_id]['opera'];
        }

        $opera = DB::table('sales')->where('user_id', $owner_id)->where('moneda_id', 2)->whereNull('deleted_at')->exists()
            || DB::table('expenses')->where('user_id', $owner_id)->where('moneda_id', 2)->exists();

        self::$memo_opera_en_dolares[$owner_id] = array('opera' => $opera, 'desde' => time());

        return $opera;
    }

    /**
     * Olvida el memo de opera_en_dolares() (lo usan los tests, que crean ventas en el mismo proceso).
     *
     * @return void
     */
    static function olvidar_opera_en_dolares() {
        self::$memo_opera_en_dolares = array();
    }

    /**
     * Cómo lee VENDER los tickets de balanza en este comercio (misión balanzas-configurables,
     * 3/10/2026): 'plu', 'balanzas' o null (no lee ninguno).
     *
     * Es preferencia del COMERCIO y vive en el usuario dueño (`users.tickets_de_balanza`), mismo
     * patrón que `uses_listas_de_precio()`: para un empleado se lee la fila del dueño. Reemplaza a
     * las extensiones `plu_balanza_bar_code` / `balanza_bar_code`, que el código ya no mira.
     *
     * NULL (nunca se configuró), 'ninguno' y cualquier valor desconocido devuelven null: un valor
     * raro en la columna no puede prender una lectura que nadie eligió.
     *
     * Sin `$user` usa `self::user(true)`, o sea la foto del dueño que guarda la sesión: se refresca
     * en cada arranque de la SPA (`auth/me`) y cuando el dueño guarda la configuración, igual que
     * las extensiones que reemplaza. Si esa foto es anterior a la columna, se relee de la base (ver
     * el comentario de adentro).
     *
     * @param User|null $user Usuario autenticado, dueño o cualquier modelo User; se resuelve al dueño si tiene owner_id.
     * @return string|null 'plu' | 'balanzas' | null
     */
    static function modo_tickets_de_balanza($user = null) {
        $candidate = $user ?? self::user(true);
        if (!$candidate) {
            return null;
        }

        $owner = $candidate;

        if ($candidate->owner_id) {
            $owner = $candidate->owner ?? User::find($candidate->owner_id);
            if (!$owner) {
                return null;
            }
        }

        /*
         * 🔴 La foto del dueño que guarda la sesión puede ser ANTERIOR a la columna: una sesión
         * abierta antes del despliegue, en un frente que recibe el código nuevo con gente adentro.
         * Ahí el atributo directamente no existe, leerlo da null y VENDER dejaría de leer los
         * tickets hasta que la SPA se recargue (el comando ya migró al comercio, pero la sesión no
         * se entera). Solo en ese caso se relee de la base; con la columna en la foto, que es el
         * caso normal, no cuesta ninguna consulta.
         */
        if (array_key_exists('tickets_de_balanza', $owner->getAttributes())) {
            $modo = $owner->tickets_de_balanza;
        } else {
            $modo = self::tickets_de_balanza_de_la_base($owner->id);
        }

        if ($modo === BalanzaHelper::MODO_PLU || $modo === BalanzaHelper::MODO_BALANZAS) {
            return $modo;
        }

        return null;
    }

    /**
     * `users.tickets_de_balanza` del dueño, leído de la base. Si la columna todavía no existe (el
     * código llegó antes que la migración) no hay modo: devuelve null en vez de tumbar el escaneo.
     *
     * @param int $owner_id
     * @return string|null
     */
    private static function tickets_de_balanza_de_la_base($owner_id) {
        try {
            return User::where('id', $owner_id)->value('tickets_de_balanza');
        } catch (\Throwable $e) {
            Log::warning('modo_tickets_de_balanza: no se pudo leer users.tickets_de_balanza del dueño '.$owner_id.': '.$e->getMessage());
            return null;
        }
    }

    static function set_sessions($auth_user) {
        $auth_user = User::where('id', $auth_user->id)->withAll()->first();
        $owner = $auth_user->owner_id
            ? User::where('id', $auth_user->owner_id)->withAll()->first()
            : $auth_user;

        session([
            'auth_user' => $auth_user,
            'owner'     => $owner,
        ]);
    }

    /**
     * Programa el broadcast inmediatamente después de enviar la respuesta HTTP (sin cola de jobs),
     * para no demorar el PUT y aun así notificar a Pusher en el mismo request.
     *
     * @param int $company_owner_id Id del dueño (canal `global_notification.{id}`).
     * @param int $updated_by_user_id Usuario que guardó el perfil.
     * @param array<int, string> $change_descriptions Textos para el modal en otras sesiones; vacío no emite.
     * @return void
     */
    static function schedule_company_owner_context_updated_broadcast($company_owner_id, $updated_by_user_id, array $change_descriptions)
    {
        if ($change_descriptions === []) {
            return;
        }

        app()->terminating(function () use ($company_owner_id, $updated_by_user_id, $change_descriptions) {
            try {
                broadcast(new CompanyOwnerContextUpdated($company_owner_id, $updated_by_user_id, $change_descriptions));
            } catch (\Throwable $e) {
                Log::warning('CompanyOwnerContextUpdated broadcast falló: '.$e->getMessage());
            }
        });
    }
}

