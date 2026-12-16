<?php

namespace App\Models;

use App\Services\MercadoLibre\MercadoLibreConexionService;
use App\Services\MercadoLibre\MercadoLibreService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Conector OAuth de un usuario del ERP hacia una `Platform` (ML, TN, etc.).
 *
 * Responsabilidad:
 * - Vincular `user_id` + `platform_id` y persistir tokens OAuth del tenant.
 * - Exponer `auth_url` (appended) usando las credenciales de la plataforma asociada.
 */
class PlatformConnector extends Model
{
    use HasFactory;

    /** Estado inicial: falta completar OAuth en el navegador. */
    public const STATUS_SIN_CONECTAR = 'sin_conectar';

    /** OAuth completado y tokens válidos guardados. */
    public const STATUS_CONECTADO = 'conectado';

    /** Último intento de token/callback falló (ver `error_message`). */
    public const STATUS_ERROR = 'error';

    protected $guarded = [];

    /**
     * Atributos virtuales incluidos en la serialización JSON de la API.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'auth_url',
    ];

    /**
     * Secretos que nunca deben viajar en una respuesta JSON de la API.
     *
     * Mismo criterio que `OnlineConfiguration::$hidden` (mail_password, mp_access_token): los
     * tokens OAuth del comercio se guardan cifrados y ademas se ocultan de toda serializacion.
     * La UI se entera del estado de la conexion por `GET /api/integraciones`
     * (`IntegracionesController`), nunca del token crudo.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'access_token',
        'refresh_token',
        // `auth_code` es el code de OAuth ya canjeado. Es de un solo uso y no sirve para volver
        // a pedir un token, pero es material de OAuth y no tiene por qué viajar en el JSON de
        // `GET /api/platform-connector`. Se sigue guardando (sirve para diagnosticar un canje
        // fallido), solo deja de serializarse.
        'auth_code',
    ];

    /**
     * Casts de columnas nativas.
     *
     * `access_token` / `refresh_token` usan el cast nativo `encrypted` de Laravel (encripta y
     * desencripta con la APP_KEY al escribir y leer el atributo), igual que
     * `OnlineConfiguration::$casts['mp_access_token']`. Hasta esta mision estos dos se guardaban
     * en texto plano: mudar Mercado Pago aca sin llevarse el cifrado habria sido un retroceso.
     * La migracion `encrypt_platform_connector_tokens` cifra las filas de ML/TN que ya existian.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'expires_at'    => 'datetime',
        'access_token'  => 'encrypted',
        'refresh_token' => 'encrypted',
        // Preferencias no secretas de la plataforma, por comercio (Zipnova: cuenta, depósito de
        // origen, bulto por defecto, envío gratis, webhook). Ver la migración
        // `2026_09_14_100000_add_extra_config_to_platform_connectors_table`.
        'extra_config'  => 'array',
    ];

    /**
     * Scope estándar del proyecto: carga la plataforma para URLs y callbacks.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query base.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithAll($query)
    {
        return $query->with('platform');
    }

    /**
     * Filtra conectores de Mercado Libre en estado conectado.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query base.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeMercadoLibreConnected($query)
    {
        return $query
            ->where('status', self::STATUS_CONECTADO)
            ->whereHas('platform', function ($platform_query) {
                $platform_query->where('slug', Platform::SLUG_MERCADO_LIBRE);
            });
    }

    /**
     * Conector ML conectado del usuario del ERP (polling, listados, etc.).
     *
     * @param int $user_id Usuario interno dueño del conector.
     * @return self|null
     */
    public static function find_connected_mercado_libre_for_user(int $user_id): ?self
    {
        $platform_connector = static::with('platform')
            ->mercadoLibreConnected()
            ->where('user_id', $user_id)
            ->whereNotNull('access_token')
            ->where('access_token', '!=', '')
            ->first();

        if (!$platform_connector || empty($platform_connector->platform_user_id)) {
            return null;
        }

        return $platform_connector;
    }

    /**
     * Conector ML por id de vendedor en Mercado Libre (webhooks `user_id` del payload).
     *
     * @param string $platform_user_id Identificador del vendedor en ML (`platform_user_id`).
     * @return self|null
     */
    public static function find_connected_mercado_libre_by_platform_user_id(string $platform_user_id): ?self
    {
        return static::mercadoLibreConnected()
            ->where('platform_user_id', $platform_user_id)
            ->first();
    }

    /**
     * Conector del comercio hacia una plataforma dada por slug, sin crearlo si no existe.
     *
     * @param int $user_id Comercio (owner) dueño del conector.
     * @param string $platform_slug Slug de `platforms` (ver constantes de `Platform`).
     * @return self|null
     */
    public static function find_for_user_and_slug(int $user_id, string $platform_slug): ?self
    {
        return static::with('platform')
            ->where('user_id', $user_id)
            ->whereHas('platform', function ($platform_query) use ($platform_slug) {
                $platform_query->where('slug', $platform_slug);
            })
            ->orderBy('id', 'DESC')
            ->first();
    }

    /**
     * Igual que `find_for_user_and_slug()`, pero si el comercio todavia no tiene conector para
     * esa plataforma lo crea en estado `sin_conectar`. Devuelve null solo si la plataforma no
     * existe en el catalogo (`platforms`), caso en el que no hay a que apuntar `platform_id`.
     *
     * @param int $user_id Comercio (owner) dueño del conector.
     * @param string $platform_slug Slug de `platforms`.
     * @return self|null
     */
    public static function find_or_create_for_user_and_slug(int $user_id, string $platform_slug): ?self
    {
        $platform_connector = static::find_for_user_and_slug($user_id, $platform_slug);

        if ($platform_connector) {
            return $platform_connector;
        }

        $platform = Platform::where('slug', $platform_slug)->first();

        if (!$platform) {
            return null;
        }

        $platform_connector = static::create([
            'user_id'          => $user_id,
            'platform_id'      => $platform->id,
            'status'           => self::STATUS_SIN_CONECTAR,
            'auth_code'        => null,
            'access_token'     => null,
            'refresh_token'    => null,
            'expires_at'       => null,
            'platform_user_id' => null,
            'error_message'    => null,
        ]);

        $platform_connector->setRelation('platform', $platform);

        return $platform_connector;
    }

    /**
     * Indica si el conector tiene una credencial usable, sin exponer ni desencriptar el token.
     *
     * Mismo criterio exacto que `OnlineConfiguration::getMpConnectedAttribute()`, que es de
     * donde se muda Mercado Pago: hay access_token guardado Y (no hay fecha de vencimiento
     * registrada, o esa fecha todavia es futura). Se lee el atributo crudo (`attributes`) en vez
     * de `$this->access_token` para no forzar el desencriptado del cast solo para ver si esta
     * vacio.
     *
     * @return bool
     */
    public function is_connected(): bool
    {
        $has_token = !empty($this->attributes['access_token']);

        // Mercado Libre (misión mercado-libre-integracion, 27/10/2026): el access_token dura unas
        // horas y el módulo lo renueva solo con el refresh_token (que dura 6 meses). Que el access
        // haya vencido no es "desconectado": lo es el `status` (un refresh rechazado lo pasa a
        // `error`) o que no haya refresh_token con qué renovar.
        if ($this->es_de_mercado_libre()) {
            return $this->status === self::STATUS_CONECTADO
                && $has_token
                && !empty($this->attributes['refresh_token']);
        }

        $not_expired = empty($this->expires_at) || $this->expires_at->isFuture();

        return $has_token && $not_expired;
    }

    /**
     * True si el conector apunta a la plataforma Mercado Libre. Usa la relación si ya está cargada
     * (el listado de integraciones la carga para todos) y si no la consulta.
     *
     * @return bool
     */
    public function es_de_mercado_libre(): bool
    {
        $platform = $this->platform;

        return $platform && $platform->slug === Platform::SLUG_MERCADO_LIBRE;
    }

    /**
     * Lee el motivo de conexión para la interfaz. Las filas anteriores pueden contener detalles
     * técnicos o valores ajenos a la causa, por lo que solo mostramos textos propios conocidos.
     */
    public function mensaje_publico_de_error_mercado_libre(): string
    {
        $mensaje_guardado = $this->attributes['error_message'] ?? '';
        $mensajes_publicos = [
            MercadoLibreService::MENSAJE_CONEXION_CORTADA,
            MercadoLibreConexionService::MENSAJE_REAUTORIZAR,
            MercadoLibreConexionService::MENSAJE_CONEXION_TEMPORAL,
            MercadoLibreConexionService::MENSAJE_CONEXION_FALLIDA,
            MercadoLibreConexionService::MENSAJE_SIN_CREDENCIALES,
        ];

        if (in_array($mensaje_guardado, $mensajes_publicos, true)) {
            return $mensaje_guardado;
        }

        // El callback anterior guardaba el código de OAuth entre paréntesis.
        if (preg_match('/^Mercado Libre rechazó la conexión \((?:invalid_client|unauthorized_application)\)/', $mensaje_guardado)) {
            return MercadoLibreConexionService::MENSAJE_SIN_CREDENCIALES;
        }

        return 'La conexión con Mercado Libre falló. Volvé a conectar la cuenta titular desde Mercado Libre → Cuenta.';
    }

    /**
     * Conserva el contrato de integraciones y el diagnóstico en la base. El listado ya carga
     * platform de una vez; auth_url también la carga al serializar un conector individual.
     *
     * @return array
     */
    public function attributesToArray()
    {
        $atributos = parent::attributesToArray();
        if (isset($atributos['error_message']) && $atributos['error_message'] !== '' && $this->es_de_mercado_libre()) {
            $atributos['error_message'] = $this->mensaje_publico_de_error_mercado_libre();
        }

        return $atributos;
    }

    /**
     * Usuario dueño del conector (tenant del ERP).
     *
     * @return BelongsTo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Plataforma (app Comercio City) a la que apunta este conector.
     *
     * @return BelongsTo
     */
    public function platform(): BelongsTo
    {
        return $this->belongsTo(Platform::class, 'platform_id');
    }

    /**
     * URL que el operador debe abrir para autorizar la app en la plataforma.
     *
     * Notas:
     * - Mercado Libre: `redirect_uri` debe coincidir con `MERCADO_LIBRE_REDIRECT_URI`.
     * - Tienda Nube: `app_id` en `platform.extra_config['app_id']` o el `client_id` de la plataforma.
     * - `state` transporta el id del conector para correlacionar el callback.
     *
     * @return string
     */
    public function getAuthUrlAttribute(): string
    {
        if (!$this->relationLoaded('platform')) {
            $this->load('platform');
        }
        $platform = $this->platform;
        if (!$platform) {
            return '';
        }

        if ($platform->slug === Platform::SLUG_MERCADO_LIBRE) {
            // LEGACY (el ABM viejo de conectores): state = id del conector y la callback propia.
            // El connect nuevo es `GET integraciones/mercadolibre/connect`, con state aleatorio y el
            // relay del admin. Desde la misión mercado-libre-integracion el client_id sale de
            // `MercadoLibreAppCredentials` (puede estar en el .env y no en `platforms`).
            //
            // Con el relay central configurado este link NO se ofrece: su state (el id del conector)
            // ya no se acepta en el callback de Mercado Libre (ver
            // PlatformConnectorOAuthService::resolver_conector_del_state). Se conecta desde el módulo
            // Mercado Libre → solapa Cuenta.
            if (\App\Services\MercadoLibre\MercadoLibreAppCredentials::usa_relay()) {
                return '';
            }
            $client_id = \App\Services\MercadoLibre\MercadoLibreAppCredentials::client_id();
            $redirect_uri = \App\Services\MercadoLibre\MercadoLibreAppCredentials::redirect_uri_legacy();
            if (empty($client_id) || empty($redirect_uri)) {
                return '';
            }
            $query = http_build_query([
                'response_type' => 'code',
                'client_id'     => $client_id,
                'redirect_uri'  => $redirect_uri,
                'state'         => (string) $this->id,
            ]);

            return 'https://auth.mercadolibre.com.ar/authorization?' . $query;
        }

        if (empty($platform->client_id)) {
            return '';
        }

        if ($platform->slug === Platform::SLUG_TIENDA_NUBE) {
            $app_id = null;
            if (is_array($platform->extra_config) && !empty($platform->extra_config['app_id'])) {
                $app_id = $platform->extra_config['app_id'];
            }
            if (empty($app_id)) {
                $app_id = $platform->client_id;
            }
            if (empty($app_id)) {
                return '';
            }
            $query = http_build_query([
                'state' => (string) $this->id,
            ]);

            return 'https://www.tiendanube.com/apps/' . rawurlencode((string) $app_id) . '/authorize?' . $query;
        }

        return '';
    }
}
