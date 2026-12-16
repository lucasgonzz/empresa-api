<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OnlineConfiguration extends Model
{
    protected $guarded = [];

    /** @var array Lecturas ya hechas de esta instancia (no se serializa ni se guarda). */
    protected $metaCache = [];

    /**
     * mail_password nunca debe viajar en una respuesta JSON de la API: se guarda encriptada
     * (cast 'encrypted', prompt 358) y ademas se oculta de toda serializacion. La UI se entera
     * de si ya hay una contraseña guardada a traves del atributo calculado has_mail_password.
     *
     * Los tokens OAuth de Mercado Pago y Zippin (grupo 169, prompt 597) siguen el mismo criterio:
     * se guardan cifrados (cast 'encrypted') y se ocultan de toda serializacion. El frontend solo
     * se entera del estado de conexion a traves de los atributos calculados mp_connected /
     * zippin_connected, nunca del token crudo.
     *
     * Misión meta-campanas-agente (E2, enmienda 17): el token de la API de conversiones de Meta y el código de pruebas NO
     * están en esta tabla sino en `meta_conversiones_credenciales` (la tienda ya publicada serializa esta tabla entera
     * salvo su `$hidden`). La pantalla sólo sabe si hay token o código por `has_meta_capi_token` y
     * `has_meta_capi_test_event_code`.
     */
    protected $hidden = ['mail_password', 'mp_access_token', 'mp_refresh_token', 'zippin_access_token', 'zippin_refresh_token'];

    /**
     * NOTA (prompt 597): el modelo usa $guarded = [] mas abajo (mass assignment abierto), igual
     * que las credenciales de Google (ver comentario de google_client_id/google_client_secret).
     * Deliberadamente NO se declara $fillable con las columnas de Mercado Pago/Zippin: el
     * codebase tiene multiples OnlineConfiguration::create([...]) (UserController, UserSeeder,
     * DemoSetupHelper, HelperController, etc.) con arrays que no incluyen estas columnas nuevas.
     * Si se declarara $fillable no vacio, Eloquent deja de tratar el modelo como "totalmente
     * desguardado" (la regla es: fillable no vacio -> ya no cae al fallback de guarded=[] para
     * las claves ausentes) y esos create() existentes perderian silenciosamente el resto de sus
     * campos. Se prioriza no romper esos call-sites por sobre agregar un $fillable redundante.
     */

    /**
     * Atributo calculado que se agrega siempre a la serializacion del modelo, para que la UI
     * pueda saber si ya existe una contraseña de mail guardada sin necesidad de exponerla.
     *
     * mp_connected / zippin_connected (prompt 597): estado de conexion derivado, para que la UI
     * sepa si el comercio ya conecto su cuenta de Mercado Pago / Zippin sin exponer el token.
     */
    protected $appends = [
        'has_mail_password',
        'mp_connected',
        'zippin_connected',
        'has_meta_capi_token',
        'has_meta_capi_test_event_code',
        'online_store_seo_editable',
    ];

    /**
     * Distingue el soporte explícito de edición de la presencia de una columna ya migrada.
     *
     * @return bool
     */
    public function getOnlineStoreSeoEditableAttribute()
    {
        return array_key_exists('home_seo_title', $this->attributes);
    }

    protected $casts = [
        'auto_scroll_home' => 'integer',
        'auto_scroll_home_init' => 'integer',
        'auto_scroll_home_interval' => 'integer',
        'article_description_font_size' => 'integer',
        // Master switch de correo propio por cliente (prompt 358).
        'mail_enabled' => 'boolean',
        // Leyenda de descuento por medio de pago en la tienda (misión tienda-cobro-tarjeta, 24/11/2026).
        'mostrar_leyenda_de_descuento' => 'boolean',
        // Pedir que el comprador confirme la contraseña al registrarse en la tienda (misión soporte-t201-m55, ticket #201). Apagada por defecto.
        'repetir_contrasena_al_registrarse' => 'boolean',
        // Leyenda de retiro por depósito en la ficha de producto de la tienda (misión soporte-t190-m66, ticket #190). Apagada por defecto.
        'leyenda_retiro_deposito' => 'boolean',
        // Foto completa (sin recortar) en las tarjetas de búsqueda y de categoría de la plantilla ComercioCity (misión soporte-t234-m72, ticket #234). Apagada por defecto.
        'mostrar_foto_completa_en_tarjetas' => 'boolean',
        'mail_port' => 'integer',
        // Cast nativo de Laravel: encripta/desencripta automaticamente con la APP_KEY al leer y
        // escribir el atributo. Verificado soportado en esta version de Laravel (8.75).
        'mail_password' => 'encrypted',
        // Notificaciones por mail configurables desde la UI (prompt 382).
        'notificar_pedido_al_negocio' => 'boolean',
        'notificar_pedido_al_cliente' => 'boolean',
        'avisar_ingreso_stock_por_mail' => 'boolean',
        // Ajuste de los carritos de la tienda cuando baja el stock (misión carritos-ajuste-stock, 25/11/2026):
        // ajustar los carritos, avisar por mail al comprador y avisar en el carrito que el producto puede agotarse.
        'ajustar_carritos_por_stock' => 'boolean',
        'avisar_ajuste_carrito_por_mail' => 'boolean',
        'avisar_puede_agotarse' => 'boolean',
        // Misión whatsapp-aviso-pedido (25/11/2026): recibir por WhatsApp (agente personal) el aviso de pedido nuevo.
        // Sólo tiene efecto con la extensión Agentes de IA; default 1 en la base.
        'notificar_pedido_por_whatsapp' => 'boolean',
        // Muestra u oculta el texto "Stock disponible" en la ficha del articulo de la tienda.
        'mostrar_stock_disponible' => 'boolean',
        // Muestra u oculta la seccion "Novedades" del home de la tienda.
        'mostrar_novedades_en_home' => 'boolean',
        // Muestra u oculta el item "Marca" de la barra de navegacion de la tienda.
        'mostrar_marca_en_nav' => 'boolean',
        // Si esta prendido, la tienda ignora el stock real de los articulos: ninguno se muestra
        // agotado ni tiene tope de cantidad al comprar. Arranca en false (ver la migracion): es
        // un comportamiento mas agresivo que el default de mostrar_stock_disponible.
        'ignorar_stock' => 'boolean',
        'permitir_pedidos_sin_stock' => 'boolean',
        'reservar_stock_pedidos_web' => 'boolean',
        // Login con Google de la tienda online (prompt 589, grupo 164): master switch. No hace
        // falta agregar google_client_id/google_client_secret a $fillable: el modelo usa
        // $guarded = [] (mass assignment abierto), y ademas el controller las asigna una por una.
        'google_login_enabled' => 'boolean',
        // Credenciales de Mercado Pago y Zippin (grupo 169, prompt 597): cada comercio conecta su
        // propia cuenta via OAuth para cobrar (Mercado Pago) y gestionar envios (Zippin).
        'mp_enabled' => 'boolean',
        // Cast nativo de Laravel: encripta/desencripta con la APP_KEY, igual que mail_password.
        // Nunca debe viajar en texto plano ni en BD ni en un response (ver $hidden mas arriba).
        'mp_access_token' => 'encrypted',
        'mp_refresh_token' => 'encrypted',
        'mp_token_expires_at' => 'datetime',
        'zippin_enabled' => 'boolean',
        'zippin_access_token' => 'encrypted',
        'zippin_refresh_token' => 'encrypted',
        'zippin_token_expires_at' => 'datetime',
        // Misión meta-campanas-agente (E2): el píxel de Meta de la tienda. Apagado por defecto (la columna es NOT NULL default 0).
        'meta_eventos_activos' => 'boolean',
    ];

    function scopeWithAll($q) {

    }

    /**
     * Indica si ya hay una contraseña de mail guardada, sin desencriptarla ni exponerla.
     * Se lee el atributo crudo (ciphertext) para evitar el costo/riesgo de desencriptar solo
     * para chequear si esta vacio.
     *
     * @return bool
     */
    function getHasMailPasswordAttribute() {
        return !empty($this->attributes['mail_password']);
    }

    /**
     * Indica si ya hay un token de la API de conversiones de Meta guardado, sin descifrarlo ni exponerlo (misión
     * meta-campanas-agente, E2). Lo usa la pantalla para avisar «ya hay uno guardado» en el campo de contraseña.
     *
     * @return bool
     */
    function getHasMetaCapiTokenAttribute() {
        $credencial = $this->credencial_meta();
        return $credencial ? !empty($credencial->getRawOriginal('capi_token')) : false;
    }

    /**
     * Indica si ya hay un código de eventos de prueba de Meta cargado, sin exponerlo.
     *
     * @return bool
     */
    function getHasMetaCapiTestEventCodeAttribute() {
        $credencial = $this->credencial_meta();
        return $credencial ? !empty($credencial->test_event_code) : false;
    }

    /**
     * La fila de credenciales de la API de conversiones de esta configuración (null si no hay o si la tabla no existe
     * todavía). Se lee una sola vez por instancia.
     *
     * @return \App\Models\MetaConversionesCredencial|null
     */
    protected function credencial_meta() {
        if (!$this->exists || empty($this->attributes['id'])) {
            return null;
        }
        if (!array_key_exists('credencial_meta_leida', $this->metaCache)) {
            $this->metaCache['credencial_meta_leida'] = \Illuminate\Support\Facades\Schema::hasTable('meta_conversiones_credenciales')
                ? MetaConversionesCredencial::where('online_configuration_id', $this->attributes['id'])->first()
                : null;
        }
        return $this->metaCache['credencial_meta_leida'];
    }

    /**
     * Indica si el comercio ya conecto su cuenta de Mercado Pago via OAuth, sin exponer el
     * token. Se considera conectado si hay access_token guardado y (no tiene fecha de
     * vencimiento registrada, o esa fecha todavia es futura). El criterio de "por vencer"
     * (por ejemplo, avisar unos dias antes) queda a criterio del controller/UI que consuma este
     * valor, no de este accessor.
     *
     * @return bool
     */
    function getMpConnectedAttribute() {
        // Se lee el atributo crudo (attributes) en vez de $this->mp_access_token para no forzar
        // el desencriptado del cast 'encrypted' solo para chequear si esta vacio.
        $has_token = !empty($this->attributes['mp_access_token']);
        // Sin fecha de expiracion guardada se asume vigente (token que no vence o aun no se
        // registro vencimiento); con fecha, solo vale si todavia no paso.
        $not_expired = empty($this->mp_token_expires_at) || $this->mp_token_expires_at->isFuture();
        return $has_token && $not_expired;
    }

    /**
     * Analogo a getMpConnectedAttribute() pero para la cuenta de Zippin conectada del comercio.
     *
     * @return bool
     */
    function getZippinConnectedAttribute() {
        $has_token = !empty($this->attributes['zippin_access_token']);
        $not_expired = empty($this->zippin_token_expires_at) || $this->zippin_token_expires_at->isFuture();
        return $has_token && $not_expired;
    }
}
