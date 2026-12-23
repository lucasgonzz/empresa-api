<?php

namespace App\Models;

use App\Broadcasting\EspacioDeCanales;
use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Valor de condicion_iva_precios para Responsable Inscripto.
     * Comportamiento actual del sistema: costo neto, IVA sumado al vender.
     * (Grupo 231, prompt 01: movida desde UserConfiguration).
     */
    const CONDICION_RRII = 'RRII';

    /**
     * Valor de condicion_iva_precios para Monotributista.
     * El monotributista no recupera IVA: se asume que los precios ya lo incluyen.
     * (Grupo 231, prompt 01: movida desde UserConfiguration).
     */
    const CONDICION_MT = 'MT';

    protected $guarded = [];

    protected $hidden = [
        'password',
        'remember_token',
        // AuthController@get_user (UserHelper::getFullModel) y UserController@update
        // devuelven el modelo User entero sin seleccionar columnas: sin ocultarla aca,
        // la key publica del export de articulos (grupo 211) quedaria filtrada en
        // cualquier respuesta de API que incluya al usuario.
        'articles_export_key',
        // Clave de Serper del comercio (mision serper-en-user-setup, 28/9/2026): la guardan
        // UserSetupHelper y DemoSetupHelper con lo que manda el admin, y la lee solo el servidor
        // (ImageSearchProviderFactory::clave_serper_para) para buscar imagenes. Por el mismo
        // motivo que la de arriba no puede viajar en get_user ni en update -- y un empleado recibe
        // al dueño entero adentro de su get_user (AuthController::set_employee_props) --. La SPA
        // no la necesita: a diferencia de la de Google, el navegador nunca busca en Serper.
        'serper_api_key',
        // El plan de IA en plata (misión plan-ia-por-gasto, 2/11/2026; criterio cambiado en la misión
        // config-asistente-consumo-plan, 14/12/2026). El dueño SÍ ve su saldo y su gasto en dólares, pero por UN solo
        // camino: GET api/mi-consumo-ia/detalle (PlanUsageDetailHelper), que devuelve costos ya calculados. Estas dos
        // columnas siguen ocultas: el tope y, sobre todo, la tabla de precios (las TARIFAS) nunca salen por get_user
        // ni update. Hacen falta acá, y no solo en mi-consumo-ia, porque get_user y update devuelven el modelo entero
        // y un empleado recibe al dueño adentro del suyo. Estar en $hidden también las deja como "[oculto]" en
        // audit_logs (AuditLogRecorder::es_sensible()).
        'plan_ia_tope_gasto_usd_mensual',
        'plan_ia_precios',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'current_acount_consulta' => 'array',
        'vender_exigir_eleccion_medio_pago' => 'boolean',
        'recargos_en_precios_personalizados' => 'boolean',
        // Opción del negocio: línea informativa del descuento por medio de pago en el ticket de venta.
        'sale_ticket_show_payment_discount' => 'boolean',
        // Opción del negocio: botón «Imprimir ticket» (térmico, sin precios) en los movimientos de depósito.
        'deposit_movement_thermal_ticket' => 'boolean',
        // Opción del negocio: elegir el punto de venta fiscal según el medio de pago (apagada por defecto).
        'auto_afip_information_by_payment_method' => 'boolean',
        // Opción del negocio: incluir cliente y número de venta en el nombre sugerido del PDF de cuenta corriente (apagada por defecto).
        'current_acount_sale_pdf_name_with_client_and_num' => 'boolean',
        // Opción del negocio: mostrar en Vender el IVA acumulado de la Factura A mientras se carga (apagada por defecto).
        'vender_factura_a_iva_summary' => 'boolean',
        // Opción del negocio: cargar y ver en Vender los precios unitarios sin IVA en Factura A y presupuestos a responsables inscriptos (apagada por defecto).
        'vender_net_unit_prices' => 'boolean',
        // Opción del negocio: remitir también los servicios de las ventas que se entregan por remitos (misión soporte-t251-m88, apagada por defecto).
        'delivery_notes_include_services' => 'boolean',
        // Opción del negocio: extender el nombre sugerido del PDF (cliente + tipo + número) a ventas, presupuestos y facturas (apagada por defecto).
        'pdf_name_extended_with_client_and_num' => 'boolean',
        // Opción del negocio: la columna Precio de los PDF muestra el unitario con el descuento del renglón (apagada por defecto).
        'pdf_unit_price_with_line_discount' => 'boolean',
        // Opción del negocio: los empleados con el permiso «Ver sólo los clientes asignados» consultan sólo sus clientes (apagada por defecto).
        'assigned_clients_scope_enabled' => 'boolean',
        // Preferencia del negocio: con qué valor arranca «Total de las facturas» en una compra nueva.
        'provider_order_total_from_afip_tickets_default' => 'boolean',
        // Preferencia del negocio para buscar automáticamente después de escribir.
        'global_search_auto_enabled' => 'boolean',
        // Autopartes: un artículo sin vehículos propios toma los de sus equivalentes (encendida por defecto).
        'equivalences_share_vehicles' => 'boolean',
        'cuenta_corriente_como_medio_de_pago' => 'boolean',
        // Id del artículo cuyos precios escritos en Personalizado reciben el descuento del medio de pago (null = apagada).
        'custom_price_payment_discount_article_id' => 'integer',
        // Bloqueo administrativo del sistema y marcas de cobro de la mensualidad (misión cobranza-sincronia-y-bloqueo).
        // Las tres marcas `mensualidad_tiene_*` NO llevan cast a propósito: son nullable (null = el admin todavía no
        // decidió, se cobra por conteo vivo) y el cast `boolean` convertiría null en false. Las lee MensualidadHelper.
        'sistema_bloqueado' => 'boolean',
        'sistema_bloqueado_at' => 'datetime',
        // Si es true, descuentos/recargos de la venta se aplican al costo en cálculos de SaleHelper.
        // 'aplicar_descuentos_de_venta_a_costos' => 'boolean',
    ];
    
    protected $dates = ['expired_at', 'payment_expired_at', 'last_activity'];

    /**
     * Tarea 4 — `modo_redondeo` es una FACHADA de solo lectura sobre las cinco columnas booleanas
     * de redondeo. No existe como columna y no debe existir: colapsar las combinaciones a un valor
     * unico le moveria los precios de todo el catalogo a los clientes que hoy tienen dos flags
     * prendidos, sin que lo hayan pedido. La fuente de verdad del calculo sigue siendo
     * `ArticleHelper::redondear()`, que lee las cinco columnas y no se toco.
     *
     * `canales_en_vivo` (misión pusher-canales-por-sistema, 19/10/2026): el espacio de nombres de los
     * canales de Pusher de ESTE sistema. Va en `$appends` y no en una respuesta puntual porque el SPA
     * lo necesita antes de su primera suscripción y el usuario viaja en el login, en GET api/user y en
     * cualquier otra serialización: así llega siempre, sin depender de qué endpoint lo trajo. Ver
     * `getCanalesEnVivoAttribute()`.
     *
     * @var array<int, string>
     */
    protected $appends = ['modo_redondeo', 'canales_en_vivo', 'soporte_agentes_privado'];

    /**
     * Columnas de redondeo, en el orden en que las aplica `ArticleHelper::redondear()`, con el
     * valor de `modo_redondeo` que le corresponde a cada una.
     *
     * Se declara aca y no en el controller porque la lectura (este accessor) y la escritura
     * (`UserController@update`) tienen que traducir con la MISMA tabla: si se separan, un valor
     * que se escribe con una clave y se lee con otra deja al select mostrando cualquier cosa.
     *
     * @var array<string, string>
     */
    const COLUMNAS_MODO_REDONDEO = [
        'redondear_miles_en_vender'      => 'miles',
        'redondear_centenas_en_vender'   => 'centenas',
        'redondear_precios_en_decenas'   => 'decenas',
        'redondear_de_a_50'              => 'cincuenta',
        'redondear_precios_en_centavos'  => 'centavos',
    ];

    /**
     * Los dos modos que NO corresponden a ninguna columna, y por eso no estan en la tabla de arriba.
     *
     * 🔴 Estan como constantes por un bug real, no por prolijidad. `sin_redondeo` vivia como literal
     * suelto en el accessor de lectura, y la escritura validaba el modo recibido SOLO contra
     * `COLUMNAS_MODO_REDONDEO` — donde no esta. Resultado: el select ofrecia "Sin redondeo" como
     * primera opcion, el usuario la elegia, el controller la trataba como valor desconocido y no
     * escribia nada. 200 OK, ningun mensaje, y el select volvia solo a la opcion anterior. Un
     * cliente no tenia forma de apagar el redondeo desde la interfaz.
     *
     * O sea: la mitad de los valores que este modelo EMITE en el GET no eran los mismos que el
     * controller ACEPTA en el PUT. Nombrarlos una sola vez es lo que impide que se vuelvan a
     * separar; los dos son parte del contrato del atributo `modo_redondeo`, no casos de borde.
     *
     * La diferencia entre los dos: `sin_redondeo` es un estado que se puede ELEGIR (apaga las
     * cinco), `personalizado` es un estado que solo se puede MOSTRAR (dos o mas columnas prendidas,
     * y el select lo ofrece deshabilitado). Ver `UserController::aplicar_modo_redondeo()`.
     */
    const MODO_SIN_REDONDEO = 'sin_redondeo';
    const MODO_PERSONALIZADO = 'personalizado';

    /**
     * Deriva el modo de redondeo a partir de las cinco columnas booleanas.
     *
     * - exactamente una prendida  -> el valor de esa opcion
     * - ninguna prendida          -> 'sin_redondeo'
     * - dos o mas prendidas       -> 'personalizado'
     *
     * El caso de dos o mas es real y no es un borde defensivo: las cinco columnas se ENCADENAN en
     * `ArticleHelper::redondear()` (no hay ningun return temprano), asi que la combinacion da un
     * resultado propio que ningun valor unico del select puede representar. Con precio 104,
     * `centenas` + `cincuenta` da 100, mientras que `cincuenta` solo da 150. Por eso
     * 'personalizado' es un estado legitimo que se muestra y no se puede elegir, en vez de un
     * valor que se normaliza.
     *
     * @return string
     */
    public function getModoRedondeoAttribute() {

        $prendidas = [];

        foreach (Self::COLUMNAS_MODO_REDONDEO as $columna => $modo) {
            if ((int) $this->getAttribute($columna) === 1) {
                $prendidas[] = $modo;
            }
        }

        if (count($prendidas) === 0) {
            return Self::MODO_SIN_REDONDEO;
        }

        if (count($prendidas) > 1) {
            return Self::MODO_PERSONALIZADO;
        }

        return $prendidas[0];
    }

    /**
     * Con qué nombres escucha el SPA los canales en vivo de este sistema (misión
     * pusher-canales-por-sistema, 19/10/2026).
     *
     * Toda la flota emite a una sola app de Pusher; desde esta misión cada canal sale con el sufijo
     * `@{espacio}` (lo pega `App\Broadcasting\PusherBroadcasterConEspacio`). El SPA tiene que escuchar
     * el MISMO nombre físico, y el espacio sale de la base y el secret de la API, que el navegador no
     * conoce: por eso viaja acá.
     *
     * Es contrato con empresa-spa (`src/utils/canales_en_vivo.js` lo guarda en `setUser`) y tiene la
     * misma forma que `Buyer::$appends` de tienda-api: `espacio` y `canales_viejos_de_tienda`, con esos
     * nombres exactos. Un SPA nuevo contra una API vieja no recibe esta clave y escucha como antes.
     *
     * No sale de una columna ni hace una query: el espacio se calcula una vez por proceso.
     *
     * 🔴 El try/catch no es decorativo: este atributo va en CADA serialización del usuario, incluido
     * el login y `GET /api/user`. Si calcular el espacio tirara (una config rota), sin la guarda se
     * caería el login entero; con ella, el SPA recibe `espacio: null` y escucha como antes (sin
     * avisos en vivo, pero entrando). Mismo criterio que el accessor de `Buyer` en tienda-api.
     *
     * @return array{espacio: string|null, canales_viejos_de_tienda: bool}
     */
    public function getCanalesEnVivoAttribute() {
        try {
            return EspacioDeCanales::para_el_spa();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('canales_en_vivo: no se pudo calcular el espacio de los canales: ' . $e->getMessage());

            return [
                'espacio'                  => null,
                'canales_viejos_de_tienda' => true,
            ];
        }
    }

    public function getSoporteAgentesPrivadoAttribute(): bool
    {
        return true;
    }

    function scopeWithAll($query) {
        $query->with('afip_information.iva_condition', 'permissions', 'plan', 'addresses', 'extencions', 'addresses', 'configuration', 'online_configuration', 'owner', 'inputs_size', 'custom_price_payment_discount_article');
    }

    /**
     * Artículo elegido por el dueño para que sus precios escritos en Personalizado reciban el descuento
     * del medio de pago (opción por negocio; null = apagada). Sirve para mostrar el nombre en el buscador.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function custom_price_payment_discount_article() {
        return $this->belongsTo(Article::class, 'custom_price_payment_discount_article_id');
    }

    /**
     * Indica si la cuenta calcula precios/costos como Monotributista.
     * (No recupera IVA: se asume que los precios de compra ya lo incluyen).
     * (Grupo 231, prompt 01: movido desde UserConfiguration).
     *
     * @return bool
     */
    public function es_monotributista() {
        return $this->condicion_iva_precios == self::CONDICION_MT;
    }

    /**
     * Indica si la cuenta calcula precios/costos como Responsable Inscripto.
     * (El usuario indica por compra si el precio ya incluye IVA; el costo base queda neto).
     * (Grupo 231, prompt 01: movido desde UserConfiguration).
     *
     * @return bool
     */
    public function es_responsable_inscripto() {
        return $this->condicion_iva_precios == self::CONDICION_RRII;
    }

    public function inputs_size() {
        return $this->belongsTo(InputsSize::class);
    }

    public function article_ticket_info() {
        return $this->belongsTo(ArticleTicketInfo::class);
    }

    public function user_payments() {
        return $this->hasMany('App\Models\UserPayment');
    }

    public function configuration() {
        return $this->hasOne('App\Models\UserConfiguration');
    }

    public function online_configuration() {
        return $this->hasOne('App\Models\OnlineConfiguration');
    }

    public function delivery_zones() {
        return $this->hasOne('App\Models\DeliveryZone');
    }

    public function extencions() {
        return $this->belongsToMany('App\Models\ExtencionEmpresa');
    }

    public function plan() {
        return $this->belongsTo('App\Models\Plan');
    }

    public function afip_information() {
        return $this->hasOne('App\Models\AfipInformation');
    }

    public function permissions() {
        return $this->belongsToMany(PermissionEmpresa::class);
    }

    public function articles() {
        return $this->hasMany('App\Models\Article');
    }

    function sale_types() {
        return $this->hasMany('App\Models\SaleType');
    }

    public function addresses() {
        return $this->hasMany('App\Models\Address');
    }

    // public function subscription() {
    //     return $this->hasOne('App\Models\Subscription');
    // }

    public function articles_sub_user() {
        return $this->hasMany('App\Models\Article', 'sub_user_id');
    }

    public function employees() {
        return $this->hasMany('App\Models\User', 'owner_id');
    }

    public function schedules() {
        return $this->hasMany('App\Models\Schedule');
    }

    public function collections() {
        $status = Auth()->user()->status;
        if ($status == 'admin' || $status == 'super') {
            return $this->hasMany('App\Models\Collection', 'admin_id');
        } else {
            return $this->hasMany('App\Models\Collection', 'commerce_id');
        }
    }

    public function owner() {
        return $this->belongsTo('App\Models\User', 'owner_id');  
    }

    public function admin() {
        return $this->belongsTo('App\Models\User', 'id');  
    }

    public function commerces() {
        return $this->hasMany('App\Models\User', 'admin_id');
    }

    public function questions() {
        return $this->hasMany('App\Models\Question');
    }

    public function workdays() {
        return $this->belongsToMany('App\Models\Workday');
    }

    public function whatsapp_bot_config() {
        return $this->hasOne(WhatsappBotConfig::class);
    }

    /**
     * Chats de WhatsApp de los clientes de esta empresa (módulo grupo 137).
     */
    public function whatsapp_chats() {
        return $this->hasMany(WhatsappChat::class);
    }
}
