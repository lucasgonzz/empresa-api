<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\MetaPixelConfiguracionHelper;
use App\Http\Controllers\Helpers\OnlineStoreSeoHelper;
use App\Http\Controllers\Helpers\TenenciaDeLaTiendaHelper;
use App\Http\Controllers\Helpers\asistente_ia\AvisosDelDuenoIaHelper;
use App\Exceptions\MailRechazadoPorElServidorException;
use App\Http\Controllers\CommonLaravel\ImageController;
use App\Services\Mail\PruebaDeCorreoService;
use App\Models\OnlineConfiguration;
use App\Services\LogoPaletteAiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class OnlineConfigurationController extends Controller
{

    public function index() {
        $models = OnlineConfiguration::where('user_id', $this->userId())
                            ->orderBy('created_at', 'DESC')
                            ->withAll()
                            ->get();
        return response()->json(['models' => $models], 200);
    }

    public function update(Request $request, $id) {
        $ajeno = $this->registro_ajeno_o_404($id);
        if ($ajeno) {
            return $ajeno;
        }
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $id) {
            \App\Http\Controllers\Helpers\Order\ReservaStockWebHelper::bloquear_configuracion($this->userId());
            return $this->guardar_configuracion($request, $id);
        });
    }

    private function guardar_configuracion(Request $request, $id) {
        $ajeno = $this->registro_ajeno_o_404($id);
        if ($ajeno) {
            return $ajeno;
        }

        $model = OnlineConfiguration::where('id', $id)->lockForUpdate()->first();
        OnlineStoreSeoHelper::apply_request($model, $request, OnlineStoreSeoHelper::HOME_FIELDS);
        $this->guardar_contactos_whatsapp($model, $request);
        $this->guardar_textos_footer($model, $request);
        if ($request->has('reservar_stock_pedidos_web') && Schema::hasColumn('online_configurations', 'reservar_stock_pedidos_web')) {
            $nuevo = $request->boolean('reservar_stock_pedidos_web');
            if ($nuevo !== (bool) $model->reservar_stock_pedidos_web) {
                if (!$this->is_owner()) {
                    return response()->json(['message' => 'Solo el dueño puede cambiar la reserva de stock de los pedidos web.'], 403);
                }
                if ($nuevo) {
                    if ((int) $model->reserva_stock_tienda_protocolo !== 1 || !$model->reserva_stock_tienda_url) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['reservar_stock_pedidos_web' => 'Esta tienda todavía no está verificada para reservar stock. Pedile al soporte de ComercioCity que la verifique y después volvé a activar esta opción.']);
                    }
                    \App\Http\Controllers\Helpers\Order\ReservaStockWebHelper::comprobar_tienda($model->reserva_stock_tienda_url, $model->user_id);
                } else {
                    \App\Http\Controllers\Helpers\Order\ReservaStockWebHelper::apagar($model->user_id);
                }
                $model->reservar_stock_pedidos_web = $nuevo;
            }
        }
        $model->pausar_tienda_online            = $request->pausar_tienda_online;    
        $model->register_to_buy                 = $request->register_to_buy;    
        $model->scroll_infinito_en_home         = $request->scroll_infinito_en_home;    
        $model->online_price_type_id            = $request->online_price_type_id;                     
        $model->online_price_surchage           = $request->online_price_surchage;                      
        $model->instagram                       = $request->instagram;                     
        $model->facebook                        = $request->facebook;                     
        $model->quienes_somos                   = $request->quienes_somos;
        $model->aviso_antes_de_confirmar_compra = $request->aviso_antes_de_confirmar_compra;
        $model->default_article_image_url       = $request->default_article_image_url;                     
        $model->logo_url                        = $request->logo_url;                     
        $model->primary_color                   = $request->primary_color;
        $model->secondary_color                 = $request->secondary_color;
        $model->text_color                      = $request->text_color;
        $model->hover_text_color                = $request->hover_text_color;
        $model->background_color                = $request->background_color;
        $model->add_to_cart_button_color        = $request->add_to_cart_button_color;
        $model->mensaje_contacto                = $request->mensaje_contacto;
        $model->show_articles_without_images    = $request->show_articles_without_images;
        $model->text_precio_pausado             = $request->text_precio_pausado;
        $model->save_sale_after_finish_order    = $request->save_sale_after_finish_order;
                             
        $model->show_articles_without_stock     = $request->show_articles_without_stock;
        $model->stock_null_equal_0              = $request->stock_null_equal_0;

        // Texto "Stock disponible" en la ficha del articulo de la tienda: arranca en true porque
        // hoy en tienda no existe ningun toggle y ese texto siempre se muestra. Mismo criterio que
        // los booleanos de mas abajo: una pantalla vieja que manda el PUT sin la clave nueva no
        // tiene que apagar el flag solo.
        $model->mostrar_stock_disponible        = $request->boolean('mostrar_stock_disponible', $model->mostrar_stock_disponible ?? true);

        // Seccion "Novedades" del home y item "Marca" de la barra de navegacion de la tienda:
        // arrancan en true porque hoy las dos cosas siempre se ven. Mismo criterio que
        // mostrar_stock_disponible: una pantalla vieja que manda el PUT sin la clave nueva no tiene
        // que apagar el flag solo.
        $model->mostrar_novedades_en_home       = $request->boolean('mostrar_novedades_en_home', $model->mostrar_novedades_en_home ?? true);
        $model->mostrar_marca_en_nav            = $request->boolean('mostrar_marca_en_nav', $model->mostrar_marca_en_nav ?? true);

        // Diseño de la portada de la tienda, que lee tienda-spa (Home.vue): 'ultimos_ingresos' es
        // el inicio de siempre (Destacados, Novedades y Ultimos ingresos) y 'lista_categorias'
        // muestra, debajo del banner, todas las categorias en una lista desplegable. Mismo
        // criterio que mostrar_novedades_en_home: si el PUT no trae la clave (pantalla vieja de
        // empresa-spa), se conserva lo guardado. Si la trae con un valor que no es ninguno de los
        // dos (o vacio), vuelve al de siempre.
        if ($request->has('diseno_home')) {
            $diseno_home = $request->input('diseno_home');
            if (!in_array($diseno_home, ['ultimos_ingresos', 'lista_categorias'], true)) {
                $diseno_home = 'ultimos_ingresos';
            }
            $model->diseno_home = $diseno_home;
        }

        // Ignorar stock en la tienda online: si esta prendido, ningun articulo se muestra agotado
        // ni tiene tope de cantidad al comprar (mismo comportamiento que ya existe hoy para un
        // articulo con stock null). Arranca en false, al reves que el toggle de arriba: es un
        // comportamiento nuevo y mas agresivo, asi que una pantalla vieja que manda el PUT sin la
        // clave nueva no tiene que prenderlo solo.
        if ($model->reservar_stock_pedidos_web && $request->boolean('ignorar_stock', $model->ignorar_stock ?? false)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['ignorar_stock' => 'Primero apagá la reserva de pedidos web para ignorar el stock de la tienda.']);
        }
        $model->ignorar_stock                   = $request->boolean('ignorar_stock', $model->ignorar_stock ?? false);

        // Un formulario anterior puede guardar la configuración sin conocer esta opción.
        if ($request->has('permitir_pedidos_sin_stock') && Schema::hasColumn('online_configurations', 'permitir_pedidos_sin_stock')) {
            $model->permitir_pedidos_sin_stock = $request->boolean('permitir_pedidos_sin_stock');
        }

        // Leyenda de descuento por medio de pago (misión tienda-cobro-tarjeta, 24/11/2026). Solo se
        // asigna si el PUT trae la clave y la columna existe: una pantalla vieja de empresa-spa que no
        // la conoce no puede apagarla sola, y un deploy que sube el código antes de migrar no rompe.
        if ($request->has('mostrar_leyenda_de_descuento') && Schema::hasColumn('online_configurations', 'mostrar_leyenda_de_descuento')) {
            $model->mostrar_leyenda_de_descuento = $request->boolean('mostrar_leyenda_de_descuento');
        }

        // Confirmación de contraseña en el registro de la tienda (misión soporte-t201-m55, ticket #201).
        // Solo se asigna si el PUT trae la clave y la columna existe: una pantalla vieja que no la
        // conoce no puede apagarla sola, y un deploy que sube el código antes de migrar no rompe.
        if ($request->has('repetir_contrasena_al_registrarse') && Schema::hasColumn('online_configurations', 'repetir_contrasena_al_registrarse')) {
            $model->repetir_contrasena_al_registrarse = $request->boolean('repetir_contrasena_al_registrarse');
        }

        // Leyenda de retiro por depósito en la ficha de la tienda (misión soporte-t190-m66, ticket #190).
        // Solo se asigna si el PUT trae la clave y la columna existe: una pantalla vieja no la apaga sola
        // y un deploy que sube el código antes de migrar no rompe.
        if ($request->has('leyenda_retiro_deposito') && Schema::hasColumn('online_configurations', 'leyenda_retiro_deposito')) {
            $model->leyenda_retiro_deposito = $request->boolean('leyenda_retiro_deposito');
        }

        // Foto completa en las tarjetas de la tienda (misión soporte-t234-m72, ticket #234).
        // Solo se asigna si el PUT trae la clave y la columna existe: una pantalla vieja no la apaga
        // sola y un deploy que sube el código antes de migrar no rompe.
        if ($request->has('mostrar_foto_completa_en_tarjetas') && Schema::hasColumn('online_configurations', 'mostrar_foto_completa_en_tarjetas')) {
            $model->mostrar_foto_completa_en_tarjetas = $request->boolean('mostrar_foto_completa_en_tarjetas');
        }

        $model->online_description              = $request->online_description;

        // Descripción para vista previa al compartir el link de la tienda (og:description /
        // twitter:description). Grupo 270 · prompt 01. Distinta de online_description (columna
        // vieja no expuesta en la UI, no reutilizada a propósito, ver prompt).
        // Recorte defensivo a 300 caracteres (coincide con el largo de la columna): un texto
        // pegado desde otro lado que exceda el límite no debe tirar un error de base de datos.
        // String vacío o solo espacios se normaliza a null (no queremos "" persistido).
        if ($request->has('meta_description')) {
            $meta_description = $request->meta_description;
            if (!is_null($meta_description)) {
                $meta_description = trim($meta_description);
                if ($meta_description === '') {
                    $meta_description = null;
                } elseif (mb_strlen($meta_description) > 300) {
                    $meta_description = mb_substr($meta_description, 0, 300);
                }
            }
            $model->meta_description = $meta_description;
        }

        $model->has_delivery                    = $request->has_delivery;

        $this->guardar_ofrecer_envio_zipnova($model, $request);

        // Boton "Comprar ahora" en la ficha del articulo de la tienda: si esta activo, el boton
        // agrega el articulo al carrito y lleva directo a terminar la compra; si esta apagado,
        // la ficha muestra solo "Agregar al carrito" y el comprador sigue navegando. Arranca en
        // false (decision de Lucas). Se lee con $request->boolean() y default al valor actual
        // del modelo por el mismo motivo que los booleanos de mas abajo: una pantalla abierta
        // desde antes del deploy manda el PUT sin la clave, y ese PUT no tiene que apagar el
        // flag solo.
        $model->mostrar_comprar_ahora           = $request->boolean('mostrar_comprar_ahora', $model->mostrar_comprar_ahora ?? false);

        $model->order_description               = $request->order_description;
        $model->online_template_id               = $request->online_template_id;                     
        $model->cantidad_tarjetas_en_telefono               = $request->cantidad_tarjetas_en_telefono;                     
        $model->cantidad_tarjetas_en_tablet               = $request->cantidad_tarjetas_en_tablet;                     
        $model->cantidad_tarjetas_en_notebook               = $request->cantidad_tarjetas_en_notebook;                     
        $model->cantidad_tarjetas_en_escritorio               = $request->cantidad_tarjetas_en_escritorio;


        $model->titulo_quienes_somos                = $request->titulo_quienes_somos;                     
        $model->default_amount_add_to_cart          = $request->default_amount_add_to_cart;       
        $model->pedir_barrio_al_registrarse         = $request->pedir_barrio_al_registrarse;       
        $model->logear_cliente_al_registrar         = $request->logear_cliente_al_registrar;       
        $model->auto_scroll_home                    = $request->auto_scroll_home;       
        $model->auto_scroll_home_init               = $request->auto_scroll_home_init;       
        $model->auto_scroll_home_interval           = $request->auto_scroll_home_interval;       
        $model->article_description_font_size       = $request->article_description_font_size;
        $model->mostrar_catalogo                    = $request->mostrar_catalogo;
        $model->mostrar_catalogo_categorias_home    = $request->mostrar_catalogo_categorias_home;
        $model->mostrar_subcategorias_al_click_categoria = $request->mostrar_subcategorias_al_click_categoria;

        $model->enviar_whatsapp_al_terminar_pedido  = $request->enviar_whatsapp_al_terminar_pedido;

        // Correo propio por cliente (prompt 358): master switch y datos de la casilla SMTP.
        $model->mail_enabled                        = $request->mail_enabled;
        $model->mail_host                           = $request->mail_host;
        $model->mail_port                           = $request->mail_port;
        $model->mail_encryption                     = $request->mail_encryption;
        $model->mail_username                       = $request->mail_username;
        $model->mail_from_address                   = $request->mail_from_address;
        $model->mail_from_name                      = $request->mail_from_name;

        // Notificaciones por mail configurables desde la UI (prompt 382).
        // Estos 3 son booleanos NOT NULL con default true. Si el front todavia no tiene la
        // clave (por ejemplo, la pantalla quedo abierta desde antes de que se agregara el
        // campo) el request llega sin el valor. $request->boolean() nunca devuelve null: si
        // la clave no viene, cae al default indicado (el valor actual del modelo), asi el save
        // nunca pisa un true existente con null y no puede romper la constraint NOT NULL.
        $model->notificar_pedido_al_negocio         = $request->boolean('notificar_pedido_al_negocio', $model->notificar_pedido_al_negocio ?? true);
        $model->mail_notificacion_pedidos           = $request->mail_notificacion_pedidos;
        $model->notificar_pedido_al_cliente         = $request->boolean('notificar_pedido_al_cliente', $model->notificar_pedido_al_cliente ?? true);
        $model->avisar_ingreso_stock_por_mail       = $request->boolean('avisar_ingreso_stock_por_mail', $model->avisar_ingreso_stock_por_mail ?? true);

        // Ajuste de los carritos por stock (misión carritos-ajuste-stock, 25/11/2026). Las tres opciones son
        // booleanos prendidos por defecto: sólo se asignan si la columna existe (un deploy que sube el código
        // antes de migrar no rompe) y, si el PUT no trae la clave (una pantalla vieja), conservan su valor.
        foreach (['ajustar_carritos_por_stock', 'avisar_ajuste_carrito_por_mail', 'avisar_puede_agotarse'] as $opcion_de_carritos) {
            if (Schema::hasColumn('online_configurations', $opcion_de_carritos)) {
                $model->$opcion_de_carritos = $request->boolean($opcion_de_carritos, $model->$opcion_de_carritos ?? true);
            }
        }

        // Misión whatsapp-aviso-pedido (25/11/2026): casilla «Recibir por WhatsApp el aviso de pedido nuevo de tu
        // agente personal». Booleano NOT NULL con default true: si la clave no viene (pantalla abierta desde
        // antes del deploy) se conserva el valor actual y nunca se pisa con null. Sólo se guarda si la columna
        // existe (una base a medio actualizar no rompe el guardado de la configuración).
        $casilla_aviso_pedido_antes = null;
        $hay_casilla_aviso_pedido   = Schema::hasColumn('online_configurations', 'notificar_pedido_por_whatsapp');

        if ($hay_casilla_aviso_pedido) {
            // Valor que tenía antes de este guardado (null si el modelo todavía no la trae cargada).
            $casilla_aviso_pedido_antes = (bool) ($model->notificar_pedido_por_whatsapp ?? true);

            $model->notificar_pedido_por_whatsapp = $request->boolean('notificar_pedido_por_whatsapp', $casilla_aviso_pedido_antes);
        }

        // mail_password es write-only: solo se pisa si viene con contenido. Si el request no
        // trae el campo o llega vacio (la UI lo muestra siempre en blanco por seguridad), se
        // conserva la contraseña ya guardada en vez de borrarla.
        if ($request->filled('mail_password')) {
            $model->mail_password = $request->mail_password;
        }

        // Misión meta-campanas-agente (E2): píxel de Meta y token de la API de conversiones de la tienda. La lógica (token
        // de sólo escritura, formato del píxel, claves ausentes que no pisan lo guardado) vive en el helper.
        MetaPixelConfiguracionHelper::aplicar($model, $request);

        // Login con Google de la tienda online (prompt 589, grupo 164): credenciales que carga
        // el dueño del comercio desde el modal (prompt 588), reemplazando el .env compartido de
        // tienda-api. $request->boolean() nunca devuelve null: si la clave no viene en el
        // request, cae al valor actual del modelo (o false si todavia no existe), asi el save
        // nunca pisa un true existente con null.
        $model->google_login_enabled = $request->boolean('google_login_enabled', $model->google_login_enabled ?? false);
        $model->google_client_id     = $request->google_client_id;
        // google_client_secret no se loguea ni se expone en ningun response de este controller
        // fuera de fullModel() (igual que mail_password), pero a diferencia de mail_password no
        // tiene cast 'encrypted' ni esta en $hidden: el dueño necesita poder ver/copiar el valor
        // ya guardado para editarlo desde la UI, no es una contraseña de un tercero.
        $model->google_client_secret  = $request->google_client_secret;

        // Mercado Pago / Zippin (grupo 169, prompt 597): desde el panel solo se togglea el
        // master switch de cada integracion. Los tokens OAuth (*_access_token, *_refresh_token)
        // y los datos que devuelve el propio OAuth (mp_user_id, mp_public_key, zippin_account_id,
        // *_token_expires_at) los escriben unicamente los callbacks de OAuth (prompts 598/599),
        // nunca este endpoint: por eso no se leen esos campos del $request aca. $request->boolean()
        // nunca devuelve null: si la clave no viene, cae al valor actual del modelo (o false si
        // todavia no existe), asi el save nunca pisa un true existente con null.
        $model->mp_enabled      = $request->boolean('mp_enabled', $model->mp_enabled ?? false);
        $model->zippin_enabled  = $request->boolean('zippin_enabled', $model->zippin_enabled ?? false);

        $model->save();

        // Misión whatsapp-aviso-pedido: al pasar la casilla de apagada a prendida el aviso arranca desde ese
        // momento (cursor en el último pedido): lo que entró mientras estaba apagada no se avisa. La lógica
        // vive en el helper; acá sólo se detecta la transición.
        if ($hay_casilla_aviso_pedido && !$casilla_aviso_pedido_antes && $model->notificar_pedido_por_whatsapp) {
            AvisosDelDuenoIaHelper::al_prender_desde_la_configuracion($model->user_id);
        }

        $this->sendAddModelNotification('OnlineConfiguration', $model->id);
        // $this->fullModel() ya devuelve el modelo con mail_password oculto por el $hidden del
        // modelo (Eloquent lo excluye al serializar a JSON), asi que nunca se filtra por esta via.
        return response()->json(['model' => $this->fullModel('OnlineConfiguration', $model->id)], 200);
    }

    protected function guardar_textos_footer($model, Request $request) {
        $limites = [
            'footer_contacto_titulo' => 80,
            'footer_contacto_email'  => 150,
            'footer_contacto_texto'  => 2000,
        ];
        foreach ($limites as $campo => $maximo) {
            if (!$request->has($campo) || !Schema::hasColumn('online_configurations', $campo)) {
                continue;
            }
            $valor = $request->input($campo);
            if (!is_null($valor) && !is_string($valor)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $campo => 'Ingresá texto, no números, listas ni objetos.',
                ]);
            }
            $valor = is_null($valor) ? '' : trim($valor);
            if ($valor === '') {
                $model->{$campo} = null;
                continue;
            }
            if (strip_tags($valor) !== $valor || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $valor)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $campo => 'Ingresá texto plano, sin etiquetas HTML ni controles.',
                ]);
            }
            if (mb_strlen($valor) > $maximo) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $campo => 'Este texto puede tener hasta '.$maximo.' caracteres.',
                ]);
            }
            if ($campo === 'footer_contacto_email' && filter_var($valor, FILTER_VALIDATE_EMAIL) === false) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $campo => 'Ingresá un correo válido, por ejemplo ventas@tutienda.com.',
                ]);
            }
            $model->{$campo} = $valor;
        }
    }

    protected function guardar_contactos_whatsapp($model, Request $request) {
        foreach (['whatsapp_consultations_phone', 'whatsapp_seller_phone'] as $campo) {
            // Una pantalla anterior omite estos destinos; un despliegue parcial puede no tener
            // las columnas todavía. Ninguno de los dos casos debe cambiar el contacto guardado.
            if (!$request->has($campo) || !Schema::hasColumn('online_configurations', $campo)) {
                continue;
            }
            $valor = $request->input($campo);
            if (is_null($valor) || (is_string($valor) && trim($valor) === '')) {
                $model->{$campo} = null;
                continue;
            }
            if (!is_string($valor) || !preg_match('/^\+?[0-9 ().-]+$/D', trim($valor))) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $campo => 'Ingresá un número internacional de WhatsApp, con código de país y sin extensiones.',
                ]);
            }
            $numero = preg_replace('/[ ().-]/', '', trim($valor));
            if (substr($numero, 0, 1) === '+') {
                $numero = substr($numero, 1);
            } elseif (substr($numero, 0, 2) === '00') {
                $numero = substr($numero, 2);
            }
            if (!preg_match('/^[1-9][0-9]{7,14}$/D', $numero)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $campo => 'Ingresá entre 8 y 15 dígitos, incluyendo el código de país y sin el cero local.',
                ]);
            }
            // Son contactos adicionales: no reemplazan el teléfono general ni el de pedidos.
            $model->{$campo} = $numero;
        }
    }

    /**
     * "Ofrecer envío por correo con Zipnova" en la tienda (misión formas-envio-direcciones-maps,
     * 19/10/2026): con 0 la tienda ofrece solo las formas de envío propias (`delivery_zones`)
     * aunque el conector de Zipnova esté conectado; con 1, o null, Zipnova se ofrece como hasta
     * ahora. Lo lee `tienda-api`; el ERP solo lo guarda.
     *
     * Se toca SOLO cuando hace falta, y si no se deja lo guardado:
     *  - Si el PUT no trae la clave: una pantalla de empresa-spa abierta desde antes del deploy no
     *    la conoce, y no tiene que apagar (ni prender) Zipnova por omisión. Mismo criterio que
     *    `mostrar_comprar_ahora` y los demás booleanos de arriba.
     *  - Si la trae en null: `$request->boolean()` la leería como false y apagaría Zipnova sin que
     *    nadie lo pidiera (un modelo cargado en la SPA antes de que existiera la columna la manda
     *    así).
     *  - Si la columna no existe: un deploy sube el código antes de correr las migraciones, y en
     *    esa ventana asignarla haría caer el guardado de TODA la configuración online.
     *
     * Se guarda como 0/1, igual que `has_delivery` (el modelo no la castea).
     *
     * @param  \App\Models\OnlineConfiguration  $model
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    protected function guardar_ofrecer_envio_zipnova($model, Request $request) {

        if (!$request->has('ofrecer_envio_zipnova') || is_null($request->input('ofrecer_envio_zipnova'))) {
            return;
        }

        if (!Schema::hasColumn('online_configurations', 'ofrecer_envio_zipnova')) {
            return;
        }

        $model->ofrecer_envio_zipnova = $request->boolean('ofrecer_envio_zipnova') ? 1 : 0;
    }

    /** Prueba el remitente efectivo guardado, sin modificar los envíos normales. */
    public function testMail(Request $request) {
        $validator = Validator::make($request->all(), [
            'email_destino' => 'required|email',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $detalle = [];
        try {
            $prueba = app(PruebaDeCorreoService::class);
            $configuracion = $prueba->configuracion($this->userId());
            $mail = $configuracion['mail'];
            $detalle = [
                'origen' => $configuracion['origen'],
                'remitente' => $mail['mailers'][$mail['default']]['from']['address'] ?? ($mail['from']['address'] ?? null),
            ];
            $transporte = $mail['mailers'][$mail['default']]['transport'] ?? null;
            if (in_array($transporte, ['log', 'array'], true)) {
                return response()->json(array_merge($detalle, [
                    'message' => 'El correo de prueba no se envió: el envío de correo está deshabilitado en este entorno.',
                ]), 422);
            }
            $detalle['remitente'] = $prueba->enviar($configuracion, $request->email_destino);

            return response()->json(array_merge($detalle, ['message' => 'Mail de prueba enviado correctamente']), 200);
        } catch (MailRechazadoPorElServidorException $e) {
            $consejo = ($detalle['origen'] ?? null) === 'propia'
                ? 'Probá con otra casilla de destino; si se repite, revisá la configuración de tu servidor de correo.'
                : 'Probá con otra casilla de destino; si se repite, contactá a ComercioCity.';
            return response()->json(array_merge($detalle, [
                'message' => 'Error al enviar el mail de prueba: '.$e->getMessage().'. '.$consejo,
            ]), 422);
        } catch (\Throwable $e) {
            // El error del transporte puede incluir credenciales, hosts o diálogo SMTP.
            // Informar el fallo real sin devolver el texto interno al navegador.
            $consejo = ($detalle['origen'] ?? null) === 'propia'
                ? 'Revisá la configuración guardada de tu correo y volvé a probar.'
                : 'Volvé a probar en unos minutos; si se repite, contactá a ComercioCity.';
            return response()->json(array_merge($detalle, [
                'message' => 'Error al enviar el mail de prueba. '.$consejo,
            ]), 422);
        }
    }

    /**
     * Genera hasta 3 propuestas de paleta de colores para la tienda online a partir del logo
     * del comercio (tienda si tiene, si no el de empresa), usando IA con vision + validacion
     * determinista de contraste (grupo 202, prompt 02).
     *
     * El user_id se resuelve siempre por sesion ($this->userId()): nunca se acepta por request,
     * para que no se pueda pedir la paleta de un logo ajeno.
     *
     * @param Request $request  No se lee ningun campo del body; se deja por firma estandar.
     * @return \Illuminate\Http\JsonResponse
     */
    public function generatePalette(Request $request) {
        $result = (new LogoPaletteAiService())->generate($this->userId());

        if (!$result['ok']) {
            // El mensaje ya viene en español y apto para el usuario (nunca el error crudo de la
            // API de Anthropic ni el texto que devolvio Claude).
            return response()->json(['message' => $result['message']], 422);
        }

        return response()->json([
            'palettes'           => $result['palettes'],
            'logo_source'        => $result['logo_source'],
            'logo_is_monochrome' => $result['logo_is_monochrome'],
        ], 200);
    }

    /**
     * La configuración online tiene que ser la del comercio de la sesión.
     *
     * Devuelve null si el registro es del dueño de la sesión y, si no, el 404 que el método contesta
     * tal cual (ajeno, inexistente y no-id dan lo mismo). Ver `TenenciaDeLaTiendaHelper`.
     *
     * @param  mixed  $id  Lo que llegó en la ruta.
     * @return \Illuminate\Http\JsonResponse|null
     */
    protected function registro_ajeno_o_404($id) {
        return TenenciaDeLaTiendaHelper::respuesta_si_no_es_del_dueno(OnlineConfiguration::class, $id, $this->userId(), 'La configuración de la tienda no existe o no es de tu cuenta.');
    }
}
