<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\AuthController;
use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\BalanzaHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Http\Controllers\Helpers\VentaEnDolaresHelper;
use App\Jobs\ProcessSetFinalPrices;
use App\Models\DolarCotizacionRegistro;
use App\Models\OnlineConfiguration;
use App\Models\PdfColumnProfile;
use App\Models\User;
use App\Models\UserConfiguration;
use App\Models\Article;
use App\Models\PriceType;
use App\Notifications\GlobalNotification;
use App\Services\StockSuggestion\CoberturaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class UserController extends Controller
{

    function store(Request $request) {
        if (!$this->docNumberRegistered($request->doc_number)) {
            $model = User::create([
                'name'          => $request->name,
                'doc_number'    => $request->doc_number,
                'phone'         => $request->phone,
                'company_name'  => $request->company_name,
                'email'         => $request->email,
                'expired_at'    => Carbon::now()->addMonth(),
                'password'      => bcrypt($request->password),
            ]);
            $model->extencions()->attach([6, 8, 9]);
            // UserConfiguration::create([
            //     'user_id'       => $model->id,
            //     'iva_included'  => 1,
            //     'current_acount_pagado_details' => 'Se saldo',
            //     'current_acount_pagandose_details'  => 'Pagandose',
            // ]);
            OnlineConfiguration::create([
                'user_id'       => $model->id,
            ]);
            Auth::login($model);
            return response()->json(['model' => $model], 201);
        } else {
            return response()->json(['repeated' => true], 200);
        }
    }

    function update(Request $request, $id) {
        /** @var User|null $model Usuario autenticado (puede ser owner o empleado). */
        $model = Auth()->user();

        /**
         * Artículo elegido para el descuento del medio de pago en Personalizado (sólo dueño y sólo si el request
         * trae la clave). Se valida ANTES de cualquier asignación o efecto: si es de otro negocio se responde 422
         * sin guardar nada y el valor anterior queda intacto.
         *
         * @var int|null $custom_price_payment_discount_article_id
         */
        $custom_price_payment_discount_article_id = null;
        $guardar_articulo_descuento_en_personalizado = is_null($model->owner_id)
            && $request->has('custom_price_payment_discount_article_id');
        if ($guardar_articulo_descuento_en_personalizado) {
            /** @var mixed $article_id_recibido Valor que manda el formulario del perfil. */
            $article_id_recibido = $request->input('custom_price_payment_discount_article_id');
            // Si el id es el mismo que ya está guardado (comparado como entero) no se valida de nuevo:
            // el artículo pudo haberse borrado (soft delete) y eso no debe bloquear el resto del perfil.
            $id_guardado = (int) $model->custom_price_payment_discount_article_id;
            if ($id_guardado > 0 && $article_id_recibido !== null && $article_id_recibido !== ''
                && (int) $article_id_recibido === $id_guardado) {
                $custom_price_payment_discount_article_id = $id_guardado;
            } else {
                $custom_price_payment_discount_article_id = UserHelper::articulo_para_descuento_de_pago_en_personalizado(
                    $model,
                    $article_id_recibido
                );
            }
            if ($custom_price_payment_discount_article_id === false) {
                return response()->json([
                    'message' => 'El artículo elegido para el descuento por medio de pago no es de este negocio.',
                ], 422);
            }
        }
        
        /** @var User|null $owner_user Usuario dueño (owner) al que se le aplica el flag listas_de_precio. */
        // El flag listas_de_precio vive en el usuario dueño (owner). El auth_user puede ser empleado.
        $owner_user = $model->owner_id ? User::find($model->owner_id) : $model;
        $current_lists_de_precio = (int) ($owner_user ? (bool) $owner_user->listas_de_precio : false);

        /**
         * Array de notificaciones para devolver al frontend en respuestas exitosas.
         *
         * - Se usa para feedback inmediato cuando se encola un recálculo masivo de precios.
         * - Formato esperado por el interceptor del frontend: array de objetos con `message` y `type`.
         *
         * @var array<int, array{message:string,type:string}>
         */
        $notifications = [];

        $current_dolar                          = $model->dollar;
        $current_iva_included                   = $model->iva_included;
        $current_percentage_gain                = $model->percentage_gain;
        $current_cotizar_precios_en_dolares     = $model->cotizar_precios_en_dolares;
        $current_redondear_precios_en_decenas   = (int) $model->redondear_precios_en_decenas;
        $current_redondear_de_a_50              = (int) $model->redondear_de_a_50;
        $current_redondear_precios_en_centavos  = (int) $model->redondear_precios_en_centavos;
        // Tarea 4: faltaban en el snapshot, ver el comentario de check_actualizar_articulos().
        $current_redondear_centenas_en_vender   = (int) $model->redondear_centenas_en_vender;
        $current_redondear_miles_en_vender      = (int) $model->redondear_miles_en_vender;
        // Sentido del redondeo por centenas (ceil en vez de round): mueve precios, va en el snapshot.
        $current_redondear_centenas_para_arriba = (int) $model->redondear_centenas_para_arriba;
        $current_aplicar_iva_al_costo           = (int) $model->aplicar_iva_al_costo;
        // Condicion de IVA para precios (RRII/MT) previa al guardado, para detectar si cambio y disparar el recalculo masivo.
        $current_condicion_iva_precios          = $model->condicion_iva_precios;
        // Flag previo que indica si el costeo depende de la condicion fiscal de la cuenta, para el mismo chequeo de cambios.
        $current_usar_condicion_fiscal_en_costeo = (int) $model->usar_condicion_fiscal_en_costeo;

        $current_default_version                = (int) $model->default_version;

        /**
         * Snapshot de atributos rastreados antes de aplicar el request (para armar el detalle del broadcast).
         *
         * @var array<string, mixed>
         */
        $before_auth_attrs = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($model);

        $model->name                            = $request->name;
        $model->doc_number                      = $request->doc_number;
        $model->dollar                          = $request->dollar;
        $model->company_name                    = $request->company_name;
        $model->phone                           = $request->phone;
        $model->email                           = $request->email;
        $model->download_articles               = $request->download_articles;
        $model->iva_included                    = $request->iva_included;
        $model->ask_amount_in_vender            = $request->ask_amount_in_vender;
        $model->sale_ticket_width               = $request->sale_ticket_width;
        if ($request->has('default_current_acount_payment_method_id')) {
            $model->default_current_acount_payment_method_id = $request->default_current_acount_payment_method_id;
        }
        if (is_null($model->owner_id) && $request->has('vender_exigir_eleccion_medio_pago')) {
            $request->validate(['vender_exigir_eleccion_medio_pago' => 'required|boolean']);
            $model->vender_exigir_eleccion_medio_pago = $request->boolean('vender_exigir_eleccion_medio_pago');
        }
        // Son opciones del dueño. Los perfiles que no envían una opción conservan su valor.
        if (is_null($model->owner_id) && $request->has('recargos_en_precios_personalizados')) {
            $model->recargos_en_precios_personalizados = $request->boolean('recargos_en_precios_personalizados');
        }
        if (is_null($model->owner_id) && $request->has('cuenta_corriente_como_medio_de_pago')) {
            $model->cuenta_corriente_como_medio_de_pago = $request->boolean('cuenta_corriente_como_medio_de_pago');
        }
        // Artículo cuyos precios escritos en Personalizado reciben el descuento del medio de pago (null = apagada).
        // Ya viene validado al inicio del método; una SPA anterior que no manda la clave no lo toca.
        if ($guardar_articulo_descuento_en_personalizado) {
            $model->custom_price_payment_discount_article_id = $custom_price_payment_discount_article_id;
        }
        $model->discount_stock_from_recipe_after_advance_to_next_status               = $request->discount_stock_from_recipe_after_advance_to_next_status;
        $model->article_ticket_info_id          = $request->article_ticket_info_id;

        $model->dias_alertar_empleados_ventas_no_cobradas          = $request->dias_alertar_empleados_ventas_no_cobradas;

        $model->aplicar_descuentos_en_articulos_antes_del_margen_de_ganancia          = $request->aplicar_descuentos_en_articulos_antes_del_margen_de_ganancia;
        
       
        $model->dias_alertar_administradores_ventas_no_cobradas          = $request->dias_alertar_administradores_ventas_no_cobradas;

        $model->str_limint_en_vender          = $request->str_limint_en_vender;
        $model->sale_ticket_description          = $request->sale_ticket_description;
        $model->sale_ticket_name_font_size       = $request->sale_ticket_name_font_size;
        $model->sale_ticket_price_font_size      = $request->sale_ticket_price_font_size;
        $model->siempre_omitir_en_cuenta_corriente          = $request->siempre_omitir_en_cuenta_corriente;

        // Tarea 4: las cuatro tildes de redondeo se reemplazaron por el select "Opciones de
        // redondeo" (`modo_redondeo`), que es una fachada sobre las cinco columnas booleanas.
        // La traduccion vive en un metodo aparte para que la garantia de no-op quede en un solo
        // lugar y con su explicacion al lado.
        $this->aplicar_modo_redondeo($model, $request);

        // Opción "Redondear centenas hacia arriba". Solo se escribe si el request la trae: una SPA
        // vieja (o un PUT parcial) no la manda, y asignar null pisaría la preferencia del cliente
        // (y la columna es NOT NULL). No es una de las cinco columnas del select, así que
        // `aplicar_modo_redondeo()` no la toca: elegir otro modo la deja como estaba, y sin
        // centenas prendido no tiene ningún efecto.
        if ($request->has('redondear_centenas_para_arriba')) {
            $model->redondear_centenas_para_arriba = $request->boolean('redondear_centenas_para_arriba') ? 1 : 0;
        }

        $model->header_articulos_pdf            = $request->header_articulos_pdf;
        $model->default_version                 = $request->default_version;
        $model->estable_version                 = $request->estable_version;

        if ($request->default_version) {
            $api_url = str_replace('https://', 'https://api-', $request->default_version);
            // Normalizacion centralizada e idempotente en ApiUrlHelper (grupo 237, prompt 01):
            // evita que un valor ya duplicado ("/public/public") pase el guard y quede persistido.
            $model->api_url = ApiUrlHelper::canonical_public_url($api_url);
        }

        $model->text_omitir_cc                  = $request->text_omitir_cc;
        $model->percentage_gain                  = $request->percentage_gain;
        $model->scroll_en_tablas                  = $request->scroll_en_tablas;
        $model->cotizar_precios_en_dolares        = $request->cotizar_precios_en_dolares;
        $model->cc_ultimas_arriba        = $request->cc_ultimas_arriba;

        
        $model->show_stock_min_al_iniciar       = $request->show_stock_min_al_iniciar;
        $model->show_afip_errors_al_iniciar     = $request->show_afip_errors_al_iniciar;
        $model->usar_articles_cache             = $request->usar_articles_cache;

        /**
         * Minutos de duración del reporte de inventario. Desde la 4.0.24 la columna NO se lee:
         * el reporte se calcula una vez por noche (`inventario:generar`) y a pedido con el botón
         * "Actualizar", y la SPA sacó el campo del formulario de configuración. Se conserva solo
         * por compatibilidad: una SPA anterior a la 4.0.24 todavía la manda y se le respeta el
         * valor (numérico y mayor a 0, como antes). Cuando la clave no viene, NO se escribe nada:
         * antes acá se guardaba un default de 30, y con el campo fuera del formulario eso dejaba
         * en el historial del perfil un cambio espurio "X → 30" en cada guardado.
         */
        if ($request->has('duracion_reporte_inventario')) {
            $duracion_reporte_inventario = $request->duracion_reporte_inventario;
            if (is_numeric($duracion_reporte_inventario) && (int) $duracion_reporte_inventario >= 1) {
                $model->duracion_reporte_inventario = (int) $duracion_reporte_inventario;
            }
        }
        /**
         * Flag para habilitar/deshabilitar trabajo offline en frontend.
         */
        $model->sync_offline_articles           = $request->sync_offline_articles;
        $model->clave_eliminar_article          = $request->clave_eliminar_article;
        $model->img_auto_timeout                = $request->img_auto_timeout;

        /**
         * Con guard desde la mision pdf-direccion-sucursales (23/10/2026): la SPA ya no muestra estos
         * dos campos en el perfil (la direccion del PDF sale de las sucursales). Un request que no los
         * traiga no los pisa: address_company se usa para precargar el domicilio de la sucursal principal.
         */
        if ($request->has('address_company')) {
            $model->address_company             = $request->address_company;
        }
        if ($request->has('all_addresses_in_sale_pdf')) {
            $model->all_addresses_in_sale_pdf   = $request->all_addresses_in_sale_pdf;
        }
        $model->mostrar_vendedor_en_venta_pdf   = $request->mostrar_vendedor_en_venta_pdf;
        $model->pdf_image_size                  = $request->pdf_image_size;
        $model->inputs_size_id                  = $request->inputs_size_id;
        /**
         * Tilde historica de costeo. Va con guard, igual que `condicion_iva_precios` mas abajo y
         * que `usar_condicion_fiscal_en_costeo`: un request que no traiga la clave la dejaba en
         * null, que en la columna boolean se persiste como 0, o sea que un update cualquiera
         * apagaba el flag sin que nadie lo pidiera. Y no queda latente: los tres campos entran en
         * la comparacion de check_actualizar_articulos(), asi que el apagado silencioso dispara el
         * recalculo de precios de TODOS los articulos de la cuenta en el acto.
         *
         * Ademas del `has()` se descarta el null explicito, porque `has()` devuelve true con la
         * clave presente en null y ese null no puede significar "apagar": apagar se manda como 0.
         * El campo sigue siendo editable — cuando viene con valor, se guarda.
         */
        if ($request->has('aplicar_iva_al_costo') && !is_null($request->aplicar_iva_al_costo)) {
            $model->aplicar_iva_al_costo = (int) $request->aplicar_iva_al_costo;
        }
        $model->aplicar_descuentos_de_venta_a_costos = $request->aplicar_descuentos_de_venta_a_costos;

        /**
         * Condicion de IVA para precios (Grupo 231): define si la cuenta es Monotributista o
         * Responsable Inscripto y de eso depende el calculo de costeo (via
         * ArticlePricesHelper::iva_va_al_costo). Se valida acotado porque un valor corrupto en
         * esta columna descalibra el costeo de toda la cuenta en silencio (misma validacion que
         * antes vivia en UserConfigurationController, movida aca en el prompt 01). Si llega algo
         * distinto de RRII/MT no se guarda nada y se corta el request con 422. Se chequea con
         * `has()` (a diferencia del resto de los campos de este metodo) para no romper el guardado
         * del formulario de propiedades mientras el prompt 06 (empresa-spa) todavia no manda este
         * campo nuevo: sin el guard, cualquier request viejo sin `condicion_iva_precios` llegaria
         * como null y tiraria 422 en TODO guardado de configuracion, no solo en el de esta feature.
         */
        if ($request->has('condicion_iva_precios')) {
            if ($request->condicion_iva_precios !== User::CONDICION_RRII && $request->condicion_iva_precios !== User::CONDICION_MT) {
                return response()->json(['error' => true, 'message' => 'condicion_iva_precios invalida'], 422);
            }
            $model->condicion_iva_precios = $request->condicion_iva_precios;
        }

        /**
         * Flag que activa la nueva dinamica de costeo dependiente de la condicion fiscal de la
         * cuenta. Mismo guard y mismo motivo que `aplicar_iva_al_costo` mas arriba: sin el, un
         * request que no mande la clave lo apaga en silencio y dispara el recalculo masivo de
         * precios por check_actualizar_articulos(). No sacar el guard pensando que es redundante.
         */
        if ($request->has('usar_condicion_fiscal_en_costeo') && !is_null($request->usar_condicion_fiscal_en_costeo)) {
            $model->usar_condicion_fiscal_en_costeo = (int) $request->usar_condicion_fiscal_en_costeo;
        }

        /**
         * Permite `provider_code` repetido en artículos.
         * Esta configuración se usa desde el front solo por el owner, por eso se persiste en el auth_user.
         */
        if ($request->has('usa_provider_codes_repetidos')) {
            $model->usa_provider_codes_repetidos = (bool) $request->usa_provider_codes_repetidos;
        }

        /**
         * Configuración de sugerencias de stock (v2): periodicidad de la
         * generación automática y valores por defecto de cada sugerencia.
         * Con guard has() (mismo criterio que usar_condicion_fiscal_en_costeo):
         * el form sin la extensión agentes_ia no manda estas
         * claves, y un request viejo no puede pisar la configuración con null
         * (la periodicidad en null apagaría la generación en silencio).
         *
         * sugerencias_ultima_generacion_at NO se asigna acá a propósito: esa
         * marca la escribe únicamente el comando sugerencias:generar. El form
         * de configuración manda el modelo entero, así que aceptarla por
         * request hacía que cada guardado retrocediera la marca y adelantara
         * la próxima generación automática.
         */
        if ($request->has('sugerencias_periodicidad') && !is_null($request->sugerencias_periodicidad)) {
            $model->sugerencias_periodicidad = $request->sugerencias_periodicidad;
        }
        if ($request->has('sugerencias_modo') && !is_null($request->sugerencias_modo)) {
            $model->sugerencias_modo = $request->sugerencias_modo;
        }
        if ($request->has('sugerencias_origen') && !is_null($request->sugerencias_origen)) {
            $model->sugerencias_origen = $request->sugerencias_origen;
        }
        if ($request->has('sugerencias_limite_origen') && !is_null($request->sugerencias_limite_origen)) {
            $model->sugerencias_limite_origen = $request->sugerencias_limite_origen;
        }
        /**
         * Prioridad al repartir desde el depósito madre (misión deposito-madre): mismo guard que
         * las de arriba, más LISTA BLANCA. Este valor decide quién se lleva el stock cuando el
         * madre no alcanza; uno desconocido se ignora (queda el que estaba) en vez de guardarse y
         * caer en silencio al default en cada cálculo. Y sin la columna todavía (deploy a medio
         * migrar, CoberturaService::columna_prioridad_existe()) no se asigna: el save sería un 500.
         */
        if (CoberturaService::columna_prioridad_existe()
            && $request->has('sugerencias_prioridad_destino') && !is_null($request->sugerencias_prioridad_destino)
            && in_array($request->sugerencias_prioridad_destino, CoberturaService::PRIORIDADES_DESTINO, true)) {
            $model->sugerencias_prioridad_destino = $request->sugerencias_prioridad_destino;
        }

        /**
         * Configuración de sugerencias de compra a proveedores: periodicidad
         * de la generación automática (comando compras:generar). Mismo
         * criterio que el bloque de sugerencias de stock de arriba: guard
         * has() para que un form sin la extensión agentes_ia no
         * mande esta clave, y descarte explícito del null para que ese "no
         * mandó nada" nunca apague la generación en silencio (la
         * periodicidad en null se comporta como 'nunca' en compras:generar).
         *
         * sugerencias_compras_ultima_generacion_at NO se asigna acá, mismo
         * motivo que la marca de stock: la escribe únicamente el comando
         * compras:generar. Si el PUT la aceptara, cada guardado del form
         * retrocedería la marca y adelantaría la próxima generación
         * automática.
         */
        if ($request->has('sugerencias_compras_periodicidad') && !is_null($request->sugerencias_compras_periodicidad)) {
            $model->sugerencias_compras_periodicidad = $request->sugerencias_compras_periodicidad;
        }

        /**
         * Motor de ofertas por cliente: periodicidad de la generación automática
         * (ofertas:generar). Mismo criterio que los dos bloques de arriba: guard
         * has() para que un form sin la extensión motor_de_ofertas no mande la
         * clave, y descarte del null para que "no mandó nada" no apague nada.
         *
         * ofertas_ultima_generacion_at NO se asigna acá, mismo motivo que sus dos
         * hermanas: la escribe SOLO el comando. Si el PUT la aceptara, cada guardado
         * del form retrocedería la marca y adelantaría la próxima corrida.
         */
        if ($request->has('ofertas_periodicidad') && !is_null($request->ofertas_periodicidad)) {
            $model->ofertas_periodicidad = $request->ofertas_periodicidad;
        }

        /*
         * Misión aviso-precio-compras: umbral (%) del aviso de cambio de costo en compras. Sólo lo guarda el
         * dueño (un empleado postea su propia fila, que no es la del comercio), sólo si la clave viene y sólo
         * si está entre 0,01 y 1000: cualquier otra cosa se ignora y queda el valor que había.
         */
        if (is_null($model->owner_id)
            && $request->has('umbral_aviso_precio_porcentaje')
            && is_numeric($request->umbral_aviso_precio_porcentaje)
            && (float) $request->umbral_aviso_precio_porcentaje >= 0.01
            && (float) $request->umbral_aviso_precio_porcentaje <= 1000) {
            $model->umbral_aviso_precio_porcentaje = round((float) $request->umbral_aviso_precio_porcentaje, 2);
        }

        // La búsqueda automática se configura en el perfil del dueño. Un guardado que no envía
        // la opción la conserva, incluso si viene de una SPA anterior.
        if (is_null($model->owner_id)
            && (int) $id === (int) $model->id
            && $request->filled('global_search_auto_enabled')) {
            $model->global_search_auto_enabled = $request->boolean('global_search_auto_enabled');
        }

        $model->save();

        /*
         * Misión prueba-listas-siempre (3/11/2026): todo negocio trabaja con listas, así que el flag
         * solo puede PRENDERSE desde acá, nunca apagarse. La tilde ya no está en el formulario, pero
         * una SPA vieja cacheada en la PWA sigue mandando el modelo entero con `listas_de_precio: 0`
         * para un dueño que el seeder acaba de prender, y el 1 → 0 de más abajo
         * (check_update_articles_price_types_relations_on_lists_de_precio) BORRA todos los pivotes
         * de listas del catálogo. Un 0 se ignora y queda anotado.
         */
        if ($owner_user && $request->has('listas_de_precio')) {

            if ((int) $request->listas_de_precio === 1) {
                $owner_user->listas_de_precio = 1;
                $owner_user->save();
            } else if ((int) $owner_user->listas_de_precio === 1) {
                Log::info('UserController::update: se ignora listas_de_precio = 0 para el dueño '.$owner_user->id.' (todo negocio trabaja con listas, misión prueba-listas-siempre)');
            }
        }

        /**
         * Preferencia del dueño sobre qué PDF/ticket abre el botón de imprimir de la factura ARCA
         * (tarjetita en Ventas y en "problemas al facturar"). Igual que `listas_de_precio`, vive
         * siempre en el usuario dueño aunque quien guarda el formulario sea un empleado.
         */
        if ($owner_user && $request->has('sale_factura_print_option')) {
            $owner_user->sale_factura_print_option = $this->resolve_sale_factura_print_option($request->sale_factura_print_option);
            $owner_user->save();
        }

        /**
         * Opción del negocio: mostrar en el ticket de venta una línea informativa con el descuento
         * automático por medio de pago. Es del dueño y sólo la cambia el dueño.
         *
         * 🔴 Mismo criterio que `fechar_ventas_por_fecha_de_entrega`: `ModelForm` postea el modelo
         * entero, campos ocultos incluidos, y la columna propia de un empleado vale 0 (nadie se la
         * escribe ni se la copia `set_employee_props`). Sin `is_null($model->owner_id)`, un empleado
         * que entra a Configuración a cambiarse la contraseña le apagaría la opción al dueño sin
         * ningún error. Un request sin la clave tampoco la cambia.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('sale_ticket_show_payment_discount')) {
            $owner_user->sale_ticket_show_payment_discount = $request->boolean('sale_ticket_show_payment_discount');
            $owner_user->save();
        }

        /**
         * Opción del negocio: botón «Imprimir ticket» (térmico, sin precios) en los movimientos de
         * depósito (misión soporte-t249-m80). Es del dueño y sólo la cambia el dueño, con el mismo
         * guard (y el mismo motivo) que la opción de arriba. El `hasColumn` cubre la ventana en la
         * que se subió el código y todavía no corrió la migración: sin él, guardar Configuración
         * daría un error SQL.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('deposit_movement_thermal_ticket') && \Illuminate\Support\Facades\Schema::hasColumn('users', 'deposit_movement_thermal_ticket')) {
            $owner_user->deposit_movement_thermal_ticket = $request->boolean('deposit_movement_thermal_ticket');
            $owner_user->save();
        }

        /**
         * Opción del negocio: elegir el punto de venta fiscal según el medio de pago de la venta.
         * Es del dueño y sólo la cambia el dueño, con el mismo guard (y el mismo motivo) que la
         * opción de arriba: un empleado no se la apaga al guardar su formulario y un request sin
         * la clave no la cambia.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('auto_afip_information_by_payment_method')) {
            $owner_user->auto_afip_information_by_payment_method = $request->boolean('auto_afip_information_by_payment_method');
            $owner_user->save();
        }

        /**
         * Opción del negocio: incluir el cliente y el número de venta en el nombre sugerido del PDF
         * de cuenta corriente. Es del dueño y sólo la cambia el dueño, con el mismo guard (y el mismo
         * motivo) que la opción de arriba: un empleado no se la apaga al guardar su formulario y un
         * request sin la clave no la cambia.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('current_acount_sale_pdf_name_with_client_and_num')) {
            $owner_user->current_acount_sale_pdf_name_with_client_and_num = $request->boolean('current_acount_sale_pdf_name_with_client_and_num');
            $owner_user->save();
        }

        /**
         * Opción del negocio: mostrar en Vender el resumen fiscal (subtotal sin IVA, IVA por alícuota y total
         * con IVA) mientras se carga una Factura A. Es del dueño y sólo la cambia el dueño, con el mismo guard
         * que las opciones de arriba: un empleado no se la apaga al guardar su formulario y un request sin la
         * clave no la cambia.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('vender_factura_a_iva_summary')) {
            $owner_user->vender_factura_a_iva_summary = $request->boolean('vender_factura_a_iva_summary');
            $owner_user->save();
        }

        /**
         * Opción del negocio: extender el nombre sugerido del PDF (cliente + tipo + número) a ventas de
         * contado y a cuenta corriente, presupuestos y facturas (ticket 205, misión 76). Es del dueño y
         * sólo la cambia el dueño, con el mismo guard que la opción de arriba: un empleado no la apaga al
         * guardar su formulario y un request sin la clave no la cambia. No toca la opción previa.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('pdf_name_extended_with_client_and_num')) {
            $owner_user->pdf_name_extended_with_client_and_num = $request->boolean('pdf_name_extended_with_client_and_num');
            $owner_user->save();
        }

        /**
         * Opción del negocio: mostrar en la columna «Precio» de los PDF de ventas, presupuestos y facturas el
         * precio unitario con el descuento del renglón (ticket 205, misión 77). Es del dueño y sólo la cambia
         * el dueño, con el mismo guard que las opciones de arriba: un empleado no la apaga al guardar su
         * formulario y un request sin la clave no la cambia.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('pdf_unit_price_with_line_discount')) {
            $owner_user->pdf_unit_price_with_line_discount = $request->boolean('pdf_unit_price_with_line_discount');
            $owner_user->save();
        }

        /**
         * Opción del negocio: cargar y ver en Vender los precios unitarios sin IVA en Factura A y en
         * presupuestos a responsables inscriptos (ticket 251, misión 83). Es del dueño y sólo la cambia el
         * dueño, con el mismo guard que las opciones de arriba: un empleado no la apaga al guardar su
         * formulario y un request sin la clave no la cambia.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('vender_net_unit_prices')) {
            $owner_user->vender_net_unit_prices = $request->boolean('vender_net_unit_prices');
            $owner_user->save();
        }

        /**
         * Opción del negocio: remitir también los servicios de las ventas que se entregan por remitos (ticket 251,
         * misión soporte-t251-m88). Es del dueño y sólo la cambia el dueño, con el mismo guard que las opciones de
         * arriba: un empleado no la apaga al guardar su formulario y un request sin la clave no la cambia.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('delivery_notes_include_services')) {
            $owner_user->delivery_notes_include_services = $request->boolean('delivery_notes_include_services');
            $owner_user->save();
        }

        /**
         * Opción del negocio: consulta de cuentas corrientes limitada a los clientes asignados al vendedor
         * (ticket 241, misión 78). Es del dueño y sólo la cambia el dueño, con el mismo guard que las opciones
         * de arriba: un empleado no la apaga al guardar su formulario y un request sin la clave no la cambia.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('assigned_clients_scope_enabled')) {
            $owner_user->assigned_clients_scope_enabled = $request->boolean('assigned_clients_scope_enabled');
            $owner_user->save();
        }

        /**
         * Preferencia del negocio: con qué valor arranca «Total de las facturas» en una compra
         * nueva. La aplica la SPA al abrir el formulario; acá sólo se guarda.
         *
         * Mismo guard que la opción de arriba y por el mismo motivo: es del dueño, `ModelForm`
         * postea el modelo entero (la columna propia de un empleado vale 0) y un request sin la
         * clave no la tiene que tocar.
         */
        if ($owner_user && is_null($model->owner_id) && $request->has('provider_order_total_from_afip_tickets_default')) {
            $owner_user->provider_order_total_from_afip_tickets_default = $request->boolean('provider_order_total_from_afip_tickets_default');
            $owner_user->save();
        }

        /**
         * Autopartes: herencia de vehículos por equivalencias. Es del dueño y sólo la cambia el dueño (mismo criterio
         * que la opción anterior: un empleado postea el modelo entero con la columna propia sin tocar). Además el
         * perfil que se guarda (`$id`) tiene que ser el del propio dueño autenticado.
         */
        if ($owner_user && is_null($model->owner_id) && (int) $id === (int) $model->id && $request->has('equivalences_share_vehicles')) {
            $owner_user->equivalences_share_vehicles = $request->boolean('equivalences_share_vehicles');
            $owner_user->save();
        }

        /**
         * Preferencia del comercio sobre por qué fecha se fechan las ventas en el listado y en los
         * reportes (`Sale::scopeEnRangoDeFechas`).
         *
         * 🔴 Va en `$owner_user` y no en `$model`, igual que `listas_de_precio` y que
         * `sale_factura_print_option`: quien guarda el formulario puede ser un empleado, y
         * `Sale::fechaDeReportePorPedido()` siempre resuelve al dueño. Escribirla en la fila del
         * empleado la guardaría en un lugar que ningún reporte lee, y el tilde quedaría prendido en
         * pantalla sin cambiar un solo número.
         *
         * Guard `has()` + descarte del null, mismo motivo que `aplicar_iva_al_costo`: `ModelForm`
         * postea el modelo entero, así que un request viejo sin esta clave la dejaría en null, que
         * en una columna boolean se persiste como 0 — o sea, un guardado cualquiera de otro campo
         * le apagaría el criterio de fechado al comercio sin que nadie lo pidiera.
         *
         * 🔴 Y SOLO SI QUIEN GUARDA ES EL DUEÑO. Este es el guard que importa y no es teórico:
         * `AuthController::set_employee_props()` copia del dueño al empleado solo `owner_extencions`,
         * `owner_configuration`, `iva_included`, `ask_amount_in_vender` y el objeto `owner` — esta
         * columna NO. O sea que el modelo que la SPA tiene para un empleado trae la columna PROPIA
         * del empleado, que es 0 y que nadie escribe nunca. Sin este guard, el empleado que entra a
         * Configuración a cambiarse la contraseña postea ese 0, se lo escribe al dueño, y el
         * comercio pierde el criterio de fechado sin ningún error: los reportes vuelven solos a
         * fecha de carga.
         *
         * Esconder el control en la SPA (que también se hace, con `is_owner_v_if_function`) NO
         * alcanza: `ModelForm` postea el modelo entero, props ocultas incluidas. El arreglo tiene
         * que estar de este lado.
         */
        if ($owner_user && is_null($model->owner_id)
            && $request->has('fechar_ventas_por_fecha_de_entrega')
            && !is_null($request->fechar_ventas_por_fecha_de_entrega)) {
            $owner_user->fechar_ventas_por_fecha_de_entrega = (int) $request->fechar_ventas_por_fecha_de_entrega;
            $owner_user->save();
        }

        /**
         * Opción del comercio "contar en la caja del día lo cobrado de las ventas pendientes de
         * entrega" (`cobros_por_entregar_en_fecha_de_cobro`, misión soporte-t211-m85).
         *
         * Mismos guards y mismo motivo que `fechar_ventas_por_fecha_de_entrega`: es del comercio, se
         * lee siempre del dueño, `ModelForm` postea el modelo entero y el empleado trae su propia
         * columna en 0. Sólo el dueño la cambia, sólo si la clave vino y no es null; un PUT sin la
         * clave (o de un empleado) no la apaga. Se escribe en `$owner_user`.
         *
         * El `hasColumn` cubre la ventana en la que se subió el código y todavía no corrió la
         * migración: sin él, guardar Configuración daría un error SQL (500).
         */
        if ($owner_user && is_null($model->owner_id)
            && $request->has('cobros_por_entregar_en_fecha_de_cobro')
            && !is_null($request->cobros_por_entregar_en_fecha_de_cobro)
            && \Illuminate\Support\Facades\Schema::hasColumn('users', 'cobros_por_entregar_en_fecha_de_cobro')) {
            $owner_user->cobros_por_entregar_en_fecha_de_cobro = (int) $request->cobros_por_entregar_en_fecha_de_cobro;
            $owner_user->save();
        }

        /**
         * Preferencia del comercio sobre si asignarle un proveedor a un articulo le aplica
         * automaticamente los descuentos de ese proveedor
         * (`ArticleProviderDiscountHelper::debe_aplicar_al_asignar`). Es la dinamica anterior al
         * merge de refractor, apagada por defecto.
         *
         * 🔴 Los tres guards son los mismos que los de `fechar_ventas_por_fecha_de_entrega` y por
         * los mismos motivos, medidos en la mision ventas-fecha-de-pedido (4/9/2026):
         *
         * 1. Va en `$owner_user` y no en `$model`: es preferencia del comercio y la lectura siempre
         *    resuelve al dueño. Escribirla en la fila del empleado la guardaria en un lugar que
         *    nadie lee, y el tilde quedaria prendido en pantalla sin cambiar un solo costo.
         *
         * 2. `has()` + descarte del null: `ModelForm` postea el modelo entero, asi que un request
         *    viejo sin esta clave la dejaria en null, que en una columna boolean se persiste como 0
         *    — o sea, un guardado cualquiera de otro campo le apagaria la preferencia al comercio.
         *
         * 3. 🔴 Y SOLO SI QUIEN GUARDA ES EL DUEÑO. `AuthController::set_employee_props()` copia del
         *    dueño al empleado solo `owner_extencions`, `owner_configuration`, `iva_included`,
         *    `ask_amount_in_vender` y el objeto `owner` — esta columna NO. El modelo que la SPA
         *    tiene para un empleado trae la columna PROPIA del empleado, que es 0 y que nadie
         *    escribe nunca. Sin este guard, el empleado que entra a Configuracion a cambiarse la
         *    contraseña postea ese 0, se lo escribe al dueño, y el comercio pierde la preferencia
         *    sin ningun error.
         *
         * Esconder el control en la SPA (que tambien se hace, con `is_owner_v_if_function`) NO
         * alcanza: `ModelForm` postea el modelo entero, props ocultas incluidas.
         */
        if ($owner_user && is_null($model->owner_id)
            && $request->has('aplicar_descuentos_proveedor_al_asignar')
            && !is_null($request->aplicar_descuentos_proveedor_al_asignar)) {
            $owner_user->aplicar_descuentos_proveedor_al_asignar = (int) $request->aplicar_descuentos_proveedor_al_asignar;
            $owner_user->save();
        }

        /**
         * Preferencia del comercio "el precio de etiqueta ya incluye el recargo de la tarjeta más
         * cara" (`ArticlePricesHelper::build_payment_method_layer3_cache` la lee del dueño en cada
         * request; no hay nada que recalcular al cambiarla). Hasta acá ningún bloque la guardaba:
         * el tilde se prendía, decía "Actualizado" y al reabrir volvía apagado.
         *
         * Los tres guards de `aplicar_descuentos_proveedor_al_asignar`, por los mismos motivos:
         * vive en el dueño, `has()` + descarte del null (un request viejo sin la clave no la
         * apaga) y solo si quien guarda es el dueño (el modelo de un empleado trae su propia
         * columna en 0, que nadie escribe).
         */
        if ($owner_user && is_null($model->owner_id)
            && $request->has('precio_base_incluye_tarjeta')
            && !is_null($request->precio_base_incluye_tarjeta)) {
            $owner_user->precio_base_incluye_tarjeta = (int) $request->precio_base_incluye_tarjeta;
            $owner_user->save();
        }

        /**
         * Cómo lee VENDER los tickets de balanza (misión balanzas-configurables, 3/10/2026):
         * 'ninguno', 'plu' o 'balanzas'. Reemplaza a las extensiones `plu_balanza_bar_code` /
         * `balanza_bar_code` (ver UserHelper::modo_tickets_de_balanza()).
         *
         * 🔴 Los tres guards de `aplicar_descuentos_proveedor_al_asignar`, por los mismos motivos:
         *
         * 1. Va en `$owner_user`: es preferencia del comercio y la lectura siempre resuelve al dueño.
         * 2. `has()` + descarte del null: `ModelForm` postea el modelo entero, y un request viejo
         *    sin esta clave (o con la columna en null porque nunca se configuró) no puede borrarle
         *    la elección al comercio.
         * 3. SOLO SI QUIEN GUARDA ES EL DUEÑO: el modelo que la SPA tiene para un empleado trae la
         *    columna PROPIA del empleado (NULL, nadie la escribe), y `ModelForm` la postearía.
         *
         * Y además lista blanca (BalanzaHelper::MODOS): cualquier otro valor se ignora. Un valor
         * desconocido en la columna dejaría al comercio sin leer sus tickets sin ningún error.
         */
        if ($owner_user && is_null($model->owner_id)
            && $request->has('tickets_de_balanza')
            && !is_null($request->tickets_de_balanza)
            && in_array($request->tickets_de_balanza, BalanzaHelper::MODOS, true)) {
            $owner_user->tickets_de_balanza = $request->tickets_de_balanza;
            $owner_user->save();
        }

        /**
         * «Vendo en dólares» (misión venta-en-dolares, 14/12/2026): si el negocio opera en dólares. Prende la
         * cuenta corriente en dólares, la moneda en Ventas y en Vender y el precio en dólares por lista.
         * Ver UserHelper::vende_en_dolares().
         *
         * 🔴 Los tres guards de `aplicar_descuentos_proveedor_al_asignar`, por los mismos motivos:
         *
         * 1. Va en `$owner_user`: es preferencia del comercio y la lectura siempre resuelve al dueño.
         * 2. `has()` + descarte del null: `ModelForm` postea el modelo entero, y un request viejo sin esta
         *    clave (o con la columna en null porque todavía no se migró) no puede cambiarle la elección.
         * 3. SOLO SI QUIEN GUARDA ES EL DUEÑO: el modelo que la SPA tiene para un empleado trae la columna
         *    PROPIA del empleado (NULL, nadie la escribe) y `ModelForm` la postearía.
         *
         * Pasar de apagado a prendido siembra las filas por moneda de las listas (sin recalcular un solo
         * precio en pesos). Apagar sólo cambia el flag: no borra ninguna fila, así al volver a prender se
         * recupera lo que ya estaba cargado.
         */
        if ($owner_user && is_null($model->owner_id)
            && $request->has('vende_en_dolares')
            && !is_null($request->vende_en_dolares)) {

            // Valor anterior leído de la base (la foto en memoria puede ser anterior a la columna).
            $vendia_en_dolares_antes = UserHelper::vende_en_dolares(User::find($owner_user->id));

            $owner_user->vende_en_dolares = $request->boolean('vende_en_dolares') ? 1 : 0;
            $owner_user->save();

            if ((int) $owner_user->vende_en_dolares === 1 && !$vendia_en_dolares_antes) {
                VentaEnDolaresHelper::activar($owner_user);
            }
        }


        /**
         * Marca de cotización manual cuando el dólar se cambió a mano desde el formulario de
         * configuración (misión cotizacion-dolar).
         *
         * 🔴 Solo cuando el auth_user ES el owner. Este método escribe `dollar` en `Auth()->user()`,
         * que para un empleado admin es SU PROPIA FILA y no la del dueño (bug preexistente de
         * develop; esta misión NO lo arregla). Escribir el marcador en la fila del owner mientras
         * `dollar` se guardó en la del empleado dejaría las dos filas contando historias distintas.
         *
         * 🔴 El guard de null es aparte del `!=`: un PUT parcial sin `dollar` deja `$model->dollar`
         * en null, que es "distinto" del anterior y marcaría una cotización manual sin valor.
         *
         * 🔴 PROHIBIDO asignar acá `dolar_avisar_cambios` ni `dolar_variacion_minima` desde el
         * request: `ModelForm` postea el modelo ENTERO, así que un cliente que entra a cambiarse el
         * teléfono pisaría sus preferencias de aviso con lo que el front tenga en memoria. Es el
         * mismo agujero que ya documentan `ofertas_ultima_generacion_at` y sus hermanas.
         */
        if ($owner_user && $model->id === $owner_user->id
            && !is_null($model->dollar) && $model->dollar != $current_dolar) {
            DolarCotizacionRegistro::marcar_manual_desde_formulario($model, $current_dolar);
        }

        UserHelper::set_sessions($model);

        $this->check_update_articles_price_types_relations_on_lists_de_precio($owner_user, $current_lists_de_precio);

        $this->check_cambio_version($model, $current_default_version);

        // Si se encola recálculo masivo de precios, devolvemos feedback inmediato al usuario.
        if (
            $this->check_actualizar_articulos(
                $model,
                $current_dolar,
                $current_iva_included,
                $current_percentage_gain,
                $current_cotizar_precios_en_dolares,
                $current_redondear_precios_en_decenas,
                $current_redondear_de_a_50,
                $current_redondear_precios_en_centavos,
                $current_aplicar_iva_al_costo,
                $current_condicion_iva_precios,
                $current_usar_condicion_fiscal_en_costeo,
                $current_redondear_centenas_en_vender,
                $current_redondear_miles_en_vender,
                $current_redondear_centenas_para_arriba
            )
        ) {
            $notifications[] = [
                'message' => 'Se inició la actualización de precios en segundo plano. Te avisaremos cuando termine.',
                'type'    => 'info',
            ];
        }

        $model = UserHelper::getFullModel();

        /**
         * Refresca el usuario autenticado desde BD y compara con el snapshot para notificar a otras sesiones.
         */
        $auth_after_save = Auth::user();
        if ($auth_after_save) {
            $auth_after_save->refresh();
            $after_auth_attrs = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($auth_after_save);
            /** @var int $company_owner_id Id del comercio (mismo que usa Echo en el SPA). */
            $company_owner_id = $auth_after_save->owner_id ? (int) $auth_after_save->owner_id : (int) $auth_after_save->id;
            /** @var int|null $listas_after_val Estado actual de listas de precio en el registro del owner. */
            $listas_after_val = (int) (bool) User::where('id', $company_owner_id)->value('listas_de_precio');
            /** @var array<int, string> $change_descriptions Líneas para el modal de otras sesiones. */
            $change_descriptions = UserProfileChangeDescriptionHelper::build_change_descriptions(
                $before_auth_attrs,
                $after_auth_attrs,
                $owner_user ? (int) $current_lists_de_precio : null,
                $listas_after_val
            );
            UserHelper::schedule_company_owner_context_updated_broadcast(
                $company_owner_id,
                (int) $auth_after_save->id,
                $change_descriptions
            );
        }

        return response()->json([
            'model' => $model,
            'notifications' => $notifications,
        ], 200);
    }

    /**
     * Normaliza y valida el valor de sale_factura_print_option antes de guardarlo en el owner.
     * Devuelve el valor normalizado a guardar, o null si el valor recibido no es válido
     * (en cuyo caso se guarda null en vez de dejar un valor corrupto/inexistente).
     *
     * Vocabulario aceptado (reutiliza las claves de `vender_print_shortcut_options.js` del SPA):
     * - 'factura_ticket_pdf': ticket común (equivalente explícito al default).
     * - 'ticket_2': Ticket 2.0.
     * - 'factura_a4:{id}': perfil PdfColumnProfile fiscal de tipo A4 con ese id (debe existir, ser
     *   del dueño, pertenecer al modelo 'sale', estar marcado como is_afip_ticket y ser de HOJA: un ticket de
     *   comandera nunca se abre como PDF, misión diseno-ticket-comandera, decisión D4).
     * - 'ticket:{id}': un diseño de ticket de comandera fiscal del dueño (misión
     *   diseno-ticket-comandera, 9/10/2026, plan §7.4): el botón imprime ese ticket por el Ticket
     *   2.0. Un SPA viejo nunca lo manda.
     * - Cualquier otro valor (o vacío): se descarta y se guarda null.
     *
     * @param mixed $value Valor recibido desde el request.
     * @return string|null
     */
    private function resolve_sale_factura_print_option($value) {
        // Valor vacío o no enviado: sin preferencia, comportamiento default (ticket común).
        if (empty($value)) {
            return null;
        }

        // Claves fijas del vocabulario: se aceptan tal cual.
        if ($value === 'factura_ticket_pdf' || $value === 'ticket_2') {
            return $value;
        }

        // Perfil de PDF A4 fiscal: 'factura_a4:{id}'. Se valida que el id exista y sea un perfil
        // fiscal (is_afip_ticket) del modelo 'sale', para no guardar una referencia inexistente.
        if (strpos($value, 'factura_a4:') === 0) {
            $profile_id = (int) str_replace('factura_a4:', '', $value);

            if ($profile_id <= 0) {
                return null;
            }

            /**
             * Del DUEÑO (misión diseno-ticket-comandera, pedido de la sesión madre): antes no se
             * filtraba por user_id y se podía guardar el id de un diseño de otro comercio.
             */
            $profile_valido = PdfColumnProfile::where('id', $profile_id)
                ->where('user_id', $this->userId())
                ->where('model_name', 'sale')
                ->where('is_afip_ticket', true)
                ->deHoja()
                ->exists();

            if (!$profile_valido) {
                return null;
            }

            return $value;
        }

        // Diseño de ticket de comandera fiscal: 'ticket:{id}' (misión diseno-ticket-comandera). Tiene
        // que ser un ticket del dueño, de venta y de factura: es el botón Imprimir de la factura.
        if (preg_match('/^ticket:(\d+)$/', (string) $value, $partes)) {
            $profile_id = (int) $partes[1];

            $ticket_valido = $profile_id > 0 && PdfColumnProfile::where('id', $profile_id)
                ->where('user_id', $this->userId())
                ->where('model_name', 'sale')
                ->where('is_afip_ticket', true)
                ->deTicket()
                ->exists();

            return $ticket_valido ? 'ticket:'.$profile_id : null;
        }

        // Cualquier otro valor no reconocido se ignora silenciosamente.
        return null;
    }

    function check_cambio_version($model, $current_default_version) {
        if ($current_default_version != $model->default_version) {
            /**
             * Obtiene el owner real de la empresa.
             * - Si el auth user es empleado, usa su owner.
             * - Si el auth user es owner, usa su propio id.
             */
            $owner_id = $model->owner_id ? $model->owner_id : $model->id;

            /**
             * Libera sesiones del owner y todos sus empleados para que
             * puedan iniciar sesión en la nueva versión.
             */
            User::where(function ($query) use ($owner_id) {
                    $query->where('id', $owner_id)
                        ->orWhere('owner_id', $owner_id);
                })
                ->update([
                    'session_id' => null,
                    'last_activity' => null,
                ]);

            Log::info('Se liberaron sesiones por cambio de version para owner_id: '.$owner_id);
        }
    }

    /**
     * Si el usuario dueño cambia el flag `listas_de_precio`, sincroniza las relaciones en `article_price_type`
     * y dispara recálculo para que `final_price` quede consistente.
     *
     * - 0 -> 1: crea (o completa) relaciones para todos los artículos actuales contra todos los `price_types`
     *   creados por el dueño, setea el porcentaje por defecto del `price_type` cuando exista.
     * - 1 -> 0: elimina relaciones de artículos contra los `price_types` del dueño.
     *
     * @param User|null $owner_user Usuario dueño (owner) al que se le aplica el flag.
     * @param int $current_lists_de_precio Valor previo antes de guardar.
     * @return void
     */
    function check_update_articles_price_types_relations_on_lists_de_precio($owner_user, $current_lists_de_precio) {
        if (!$owner_user) {
            return;
        }

        $new_lists_de_precio = (int) ($owner_user->listas_de_precio ? 1 : 0);
        $current_lists_de_precio = (int) ($current_lists_de_precio ? 1 : 0);

        if ($new_lists_de_precio === $current_lists_de_precio) {
            return;
        }

        $price_types = PriceType::where('user_id', $owner_user->id)
            ->orderBy('position', 'ASC')
            ->get(['id', 'percentage', 'setear_precio_final', 'incluir_en_lista_de_precios_de_excel', 'position']);

        // Última posición = la mayor de las listas ya cargadas arriba. Antes era una segunda query con
        // `->first()->position`, que con CERO listas creadas (el caso de las demos) tiraba "Trying to
        // get property 'position' of non-object" y devolvía 500 DESPUÉS de haber guardado el flag:
        // el segundo guardado "andaba" solo porque ya veía el flag sin cambios y salía antes.
        // Sin listas queda null, y con null ningún `price_type` coincide (no hay ninguno).
        $last_position = $price_types->max('position');

        Log::info('Last position: '.$last_position);

        $price_type_ids = $price_types->pluck('id')->values()->all();
        $articles_chunk_size = 200;

        // 0 -> 1
        if ($current_lists_de_precio === 0 && $new_lists_de_precio === 1) {

            Log::info('Agregando listas de precio');
            $pivot_table = 'article_price_type';
            $now = now();

            // Inserta relaciones por chunk para evitar queries y payloads gigantes.
            Article::where('user_id', $owner_user->id)
                ->select('id', 'percentage_gain', 'cost', 'final_price')
                ->chunk($articles_chunk_size, function ($articles_chunk) use ($price_types, $pivot_table, $now, $articles_chunk_size, $last_position) {

                    if ($price_types->isEmpty()) {
                        return;
                    }

                    $rows = [];

                    foreach ($articles_chunk as $article) {


                        foreach ($price_types as $price_type) {

                            $percentage = $price_type->percentage;
                            $final_price = null;

                            $setear_precio_final = $price_type->setear_precio_final;

                            if ((int)$price_type->position == (int)$last_position) {

                                if (!is_null($article->cost) && !is_null($article->percentage_gain)) {
                                    $percentage = $article->percentage_gain;
                                } else if (!is_null($article->final_price)) {
                                    $percentage = null;
                                    $final_price = (float)$article->final_price;
                                    $setear_precio_final = 1;
                                    // Log::info('usando precio manual para la lista '.$price_type->name.' de '.$final_price);
                                }
                                // Log::info('last_position de article: '.$article->name);
                            }
                            
                            $rows[] = [
                                'article_id' => (int) $article->id,
                                'price_type_id' => (int) $price_type->id,
                                // Por defecto, seteamos el porcentaje del price_type. Si el usuario no completó
                                // percentage en el price_type, quedará null y el cálculo lo normaliza en 0.
                                'percentage' => $percentage,
                                'final_price' => $final_price,
                                'previus_final_price' => null,
                                'incluir_en_excel_para_clientes' => (int) ($price_type->incluir_en_lista_de_precios_de_excel ? 1 : 0),
                                'setear_precio_final' => (int) $setear_precio_final,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }

                    if (count($rows)) {
                        \App\Services\HistorialPreciosService::ejecutar(
                            $articles_chunk->pluck('id')->all(), null, 'activar_listas',
                            function () use ($pivot_table, $rows) {
                                DB::table($pivot_table)->insertOrIgnore($rows);
                            }
                        );
                    }
                });

            // Recalcula precios para que `final_price` refleje listas activadas.
            ProcessSetFinalPrices::dispatch($owner_user->id, null, null, false, 'configuracion_usuario');
            return;
        }

        // 1 -> 0
        if ($current_lists_de_precio === 1 && $new_lists_de_precio === 0) {
            Log::info('Quitando listas de precio');
            if (!empty($price_type_ids)) {
                Article::where('user_id', $owner_user->id)->select('id')->chunkById(200, function ($articulos) use ($price_type_ids) {
                    $ids = $articulos->pluck('id')->all();
                    \App\Services\HistorialPreciosService::ejecutar($ids, null, 'desactivar_listas', function () use ($ids, $price_type_ids) {
                        DB::table('article_price_type')->whereIn('article_id', $ids)->whereIn('price_type_id', $price_type_ids)->delete();
                    });
                });
            }

            // Recalcula precios para que `final_price` deje de depender de los price_types.
            ProcessSetFinalPrices::dispatch($owner_user->id, null, null, false, 'configuracion_usuario');
        }
    }

    /** Guarda el modo de consulta de cuenta corriente de la persona autenticada. */
    function set_current_acount_consulta(Request $request) {
        $request->validate([
            'modo' => 'required|in:defecto,atajo,personalizado,ultimos',
            'cantidad' => 'required|integer|min:1|max:2000',
            'clave' => 'required|in:defecto,este_mes,mes_anterior,ultimos_30_dias,ultimos_3_meses,este_anio,todo,personalizado,ultimos',
        ]);

        $modo = $request->modo;
        $claves = ['este_mes', 'mes_anterior', 'ultimos_30_dias', 'ultimos_3_meses', 'este_anio', 'todo'];
        $clave_correcta = $modo === 'atajo' ? in_array($request->clave, $claves, true) : $request->clave === $modo;
        if (!$clave_correcta) {
            return response()->json(['message' => 'El modo y el período elegido no coinciden.'], 422);
        }

        if ($modo === 'personalizado') {
            $request->validate([
                'desde' => 'required|date_format:Y-m-d|after_or_equal:2000-01-01|before_or_equal:2099-12-31',
                'hasta' => 'required|date_format:Y-m-d|after_or_equal:desde|before_or_equal:2099-12-31',
            ]);
        }

        // Auth::user(), nunca userId(): un empleado conserva SU elección, sin pisar al dueño.
        // Solo se guardan filtros. Ningún identificador ni movimiento puede entrar en este JSON.
        $model = Auth::user();
        $model->current_acount_consulta = [
            'modo' => $modo,
            'clave' => $request->clave,
            'desde' => $modo === 'personalizado' ? $request->desde : null,
            'hasta' => $modo === 'personalizado' ? $request->hasta : null,
            'cantidad' => (int) $request->cantidad,
        ];
        $model->save();
        UserHelper::set_sessions($model);

        return response()->json(['current_acount_consulta' => $model->current_acount_consulta], 200);
    }

    /**
     * Guarda la preferencia de modo oscuro del usuario AUTENTICADO (dueño o empleado).
     *
     * A diferencia de set_img_auto_timeout, que resuelve con $this->userId() (siempre el dueño,
     * porque esa preferencia es de la cuenta), acá resolvemos con Auth::user() a propósito: el
     * modo oscuro es de CADA PERSONA. Si se usara $this->userId(), la preferencia de un empleado
     * quedaría grabada en el dueño y el síntoma sería desconcertante (el empleado prende el modo
     * oscuro y a quien le cambia la pantalla al recargar es al dueño).
     */
    function set_dark_mode($value) {
        $model = Auth::user();
        $model->dark_mode = (int) ((bool) $value);
        $model->save();

        UserHelper::set_sessions($model);

        return response()->json(['dark_mode' => (int) $model->dark_mode], 200);
    }

    /**
     * Guarda la impresora del Ticket 2.0 de la persona AUTENTICADA.
     *
     * Mismo criterio que set_dark_mode: se resuelve con Auth::user() y no con
     * $this->userId(), porque cada persona imprime en la suya y con el userId la
     * eleccion de un empleado quedaria grabada en la fila del dueño.
     *
     * Hasta esta version la columna `impresora` no tenia NINGUN camino de escritura:
     * se llenaba una sola vez al crear la cuenta con el literal 'comerciocity'
     * (UserSetupHelper), y de ahi salia la obligacion de renombrar la impresora en
     * Windows para que el nombre coincidiera.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    function set_impresora(Request $request) {
        $request->validate([
            'impresora' => 'nullable|string|max:255',
        ]);

        $model = Auth::user();
        $model->impresora = $request->impresora;
        $model->save();

        UserHelper::set_sessions($model);

        return response()->json(['impresora' => $model->impresora], 200);
    }

    /**
     * Guarda las preferencias de UI del chat con el asistente de IA de la
     * persona AUTENTICADA (dueño o empleado): la posición del botón flotante
     * y el ancho de la sidebar del panel.
     *
     * Mismo criterio que set_dark_mode, y a diferencia de set_img_auto_timeout:
     * se resuelve con Auth::user() a propósito porque estas preferencias son
     * de CADA PERSONA. Con $this->userId(), la posición que arrastra un
     * empleado quedaría grabada en la fila del dueño y el botón se le movería
     * de lugar al dueño al recargar.
     *
     * `chat_ia_fab_position` viaja como string "left,top" en px (D3 del plan:
     * string corto en vez de JSON; parse con explode y guard de dos enteros
     * 0..20000). `chat_ia_sidebar_width` en px, mismo rango 180..420 que la
     * SPA permite arrastrar. `chat_ia_panel_width` es el ancho del MODAL
     * ENTERO (19/8/2026), también en px y con el mismo rango 720..1600 que
     * clampa la SPA. Las tres claves son opcionales: se persiste solo lo que
     * llega con valor, y un valor inválido corta con 422 SIN guardar nada
     * (por eso se valida todo antes de escribir).
     *
     * 🔴 Los rangos de acá y los de la SPA tienen que decir el MISMO número.
     * Si divergen, el usuario arrastra hasta un ancho que la SPA acepta y este
     * endpoint rechaza, y como savePreferences() se traga el 422 en un
     * console.log, el ancho se pierde en silencio recién al recargar.
     */
    function set_chat_ia_preferencias(Request $request) {
        $model = Auth::user();

        $tiene_posicion     = $request->has('chat_ia_fab_position') && !is_null($request->chat_ia_fab_position);
        $tiene_ancho        = $request->has('chat_ia_sidebar_width') && !is_null($request->chat_ia_sidebar_width);
        $tiene_ancho_panel  = $request->has('chat_ia_panel_width') && !is_null($request->chat_ia_panel_width);

        if ($tiene_posicion && !$this->es_posicion_de_fab_valida($request->chat_ia_fab_position)) {
            return response()->json([
                'error'   => true,
                'message' => 'chat_ia_fab_position invalida: se espera "left,top" con dos enteros entre 0 y 20000.',
            ], 422);
        }

        if ($tiene_ancho && !$this->es_ancho_valido($request->chat_ia_sidebar_width, 180, 420)) {
            return response()->json([
                'error'   => true,
                'message' => 'chat_ia_sidebar_width invalido: se espera un entero entre 180 y 420.',
            ], 422);
        }

        if ($tiene_ancho_panel && !$this->es_ancho_valido($request->chat_ia_panel_width, 720, 1600)) {
            return response()->json([
                'error'   => true,
                'message' => 'chat_ia_panel_width invalido: se espera un entero entre 720 y 1600.',
            ], 422);
        }

        if ($tiene_posicion) {
            $model->chat_ia_fab_position = (string) $request->chat_ia_fab_position;
        }

        if ($tiene_ancho) {
            $model->chat_ia_sidebar_width = (int) $request->chat_ia_sidebar_width;
        }

        if ($tiene_ancho_panel) {
            $model->chat_ia_panel_width = (int) $request->chat_ia_panel_width;
        }

        $model->save();

        UserHelper::set_sessions($model);

        return response()->json([
            'chat_ia_fab_position'  => $model->chat_ia_fab_position,
            'chat_ia_sidebar_width' => is_null($model->chat_ia_sidebar_width) ? null : (int) $model->chat_ia_sidebar_width,
            'chat_ia_panel_width'   => is_null($model->chat_ia_panel_width) ? null : (int) $model->chat_ia_panel_width,
        ], 200);
    }

    /**
     * true si el valor es un entero (o su string) adentro del rango cerrado [$min, $max].
     *
     * La comparacion `(int) $valor != $valor` es la que voltea los decimales: sin ella,
     * "300.7" pasaria como 300. Es floja (!=) a proposito, porque el valor llega del
     * request como string y "300" tiene que valer igual que 300.
     *
     * @param mixed $valor Valor recibido desde el request.
     * @param int $min
     * @param int $max
     * @return bool
     */
    private function es_ancho_valido($valor, $min, $max) {
        if (!is_numeric($valor) || (int) $valor != $valor) {
            return false;
        }

        return (int) $valor >= $min && (int) $valor <= $max;
    }

    /**
     * true si el valor es un "left,top" válido: exactamente dos enteros no
     * negativos de hasta 20000, separados por una coma. ctype_digit y no
     * is_numeric: "12.5" o "1e3" no son coordenadas de pantalla.
     *
     * @param mixed $valor Valor recibido desde el request.
     * @return bool
     */
    private function es_posicion_de_fab_valida($valor) {
        if (!is_string($valor)) {
            return false;
        }

        $partes = explode(',', $valor);

        if (count($partes) !== 2) {
            return false;
        }

        foreach ($partes as $parte) {
            if (!ctype_digit($parte) || (int) $parte > 20000) {
                return false;
            }
        }

        return true;
    }

    function set_img_auto_timeout($value) {
        $model = User::find($this->userId());
        $model->img_auto_timeout = $value;
        $model->save();

        return response()->json(['model' => $model], 200);
    }

    function actualizar_empleados($user) {
        
        $functions_to_execute = [
            [
                'btn_text'      => 'Recargar pagina',
                'function_name' => 'recargar_pagina',
                'btn_variant'   => 'primary',
            ],
        ];

        $info_to_show = [];

        $user->notify(new GlobalNotification([
            'message_text'              => 'Informacion de la cuenta actualizada',
            'color_variant'             => 'success',
            'functions_to_execute'      => $functions_to_execute,
            'info_to_show'              => $info_to_show,
            'owner_id'                  => $user->id,
            'is_only_for_auth_user'     => false,
        ]));
    }

    /**
     * Detecta cambios de configuración que requieren recálculo masivo de precios y encola el proceso.
     *
     * Nota: el recálculo se ejecuta en segundo plano vía queue, por eso este método devuelve un boolean
     * para que el controller pueda retornar feedback inmediato al frontend (campo `notifications`).
     *
     * @param User $model Usuario autenticado.
     * @param mixed $current_dolar Valor previo de dólar.
     * @param mixed $current_iva_included Valor previo de iva_included.
     * @param mixed $current_percentage_gain Valor previo de percentage_gain.
     * @param mixed $current_cotizar_precios_en_dolares Valor previo de cotizar_precios_en_dolares.
     * @param int $current_redondear_precios_en_decenas Valor previo del flag redondear_precios_en_decenas.
     * @param int $current_redondear_de_a_50 Valor previo del flag redondear_de_a_50.
     * @param int $current_redondear_precios_en_centavos Valor previo del flag redondear_precios_en_centavos.
     * @param int $current_aplicar_iva_al_costo Valor previo del flag aplicar_iva_al_costo.
     * @param mixed $current_condicion_iva_precios Valor previo de condicion_iva_precios (RRII/MT).
     * @param int $current_usar_condicion_fiscal_en_costeo Valor previo del flag usar_condicion_fiscal_en_costeo.
     * @param int $current_redondear_centenas_en_vender Valor previo del flag redondear_centenas_en_vender.
     * @param int $current_redondear_miles_en_vender Valor previo del flag redondear_miles_en_vender.
     * @param int $current_redondear_centenas_para_arriba Valor previo del flag redondear_centenas_para_arriba
     *            (sentido del redondeo por centenas). Opcional para no romper a quien llame con la firma vieja:
     *            null equivale a "sin dato previo" y no cuenta como cambio.
     * @return bool true si se encoló un recálculo; false si no hubo cambios relevantes.
     *
     * 🔴 Tarea 4 — `redondear_centenas_en_vender` y `redondear_miles_en_vender` se agregaron acá el
     * 10/8/2026. Faltaban, y era un bug real: `ArticleHelper::redondear()` lee las CINCO columnas,
     * pero esta comparación miraba solo tres, así que prender o apagar "de a centenas" no
     * despachaba `ProcessSetFinalPrices` y los precios quedaban con el redondeo viejo hasta que
     * otra cosa los recalculara.
     *
     * Con el select "Opciones de redondeo" deja de ser un bug silencioso y pasa a ser una falla
     * evidente: el cliente elige "de a 100", guarda, y no pasa nada. La regla que ordena esto es
     * simple y hay que sostenerla si mañana aparece una sexta columna: **cualquier cambio de modo
     * de redondeo tiene que disparar el recálculo**, así que toda columna que lea
     * `ArticleHelper::redondear()` va también en esta comparación.
     */
    function check_actualizar_articulos(
        $model,
        $current_dolar,
        $current_iva_included,
        $current_percentage_gain,
        $current_cotizar_precios_en_dolares,
        $current_redondear_precios_en_decenas,
        $current_redondear_de_a_50,
        $current_redondear_precios_en_centavos,
        $current_aplicar_iva_al_costo,
        $current_condicion_iva_precios,
        $current_usar_condicion_fiscal_en_costeo,
        $current_redondear_centenas_en_vender,
        $current_redondear_miles_en_vender,
        $current_redondear_centenas_para_arriba = null
    ) {

        /** @var bool $cambio_el_dolar El dólar de la cuenta cambió en este guardado. */
        $cambio_el_dolar = $model->dollar != $current_dolar;

        /**
         * @var bool $cambio_otro_parametro Cambió en este mismo guardado algún OTRO parámetro que
         *      mueve precios. Son los mismos de siempre de esta comparación, sin el dólar.
         */
        $cambio_otro_parametro = $model->iva_included != $current_iva_included
            || $model->percentage_gain != $current_percentage_gain
            || $model->cotizar_precios_en_dolares != $current_cotizar_precios_en_dolares
            || (int) $model->redondear_precios_en_decenas !== (int) $current_redondear_precios_en_decenas
            || (int) $model->redondear_de_a_50 !== (int) $current_redondear_de_a_50
            || (int) $model->redondear_precios_en_centavos !== (int) $current_redondear_precios_en_centavos
            || (int) $model->aplicar_iva_al_costo !== (int) $current_aplicar_iva_al_costo
            || $model->condicion_iva_precios != $current_condicion_iva_precios
            || (int) $model->usar_condicion_fiscal_en_costeo !== (int) $current_usar_condicion_fiscal_en_costeo
            || (int) $model->redondear_centenas_en_vender !== (int) $current_redondear_centenas_en_vender
            || (int) $model->redondear_miles_en_vender !== (int) $current_redondear_miles_en_vender
            || (!is_null($current_redondear_centenas_para_arriba)
                && (int) $model->redondear_centenas_para_arriba !== (int) $current_redondear_centenas_para_arriba);

        if ($cambio_el_dolar || $cambio_otro_parametro) {
            Log::info($model->dollar.' | '.$current_dolar);
            Log::info($model->iva_included.' | '.$current_iva_included);
            Log::info($model->percentage_gain.' | '.$current_percentage_gain);
            Log::info($model->cotizar_precios_en_dolares.' | '.$current_cotizar_precios_en_dolares);
            Log::info((int) $model->redondear_precios_en_decenas.' | '.(int) $current_redondear_precios_en_decenas);
            Log::info((int) $model->redondear_de_a_50.' | '.(int) $current_redondear_de_a_50);
            Log::info((int) $model->redondear_precios_en_centavos.' | '.(int) $current_redondear_precios_en_centavos);
            Log::info((int) $model->aplicar_iva_al_costo.' | '.(int) $current_aplicar_iva_al_costo);
            Log::info($model->condicion_iva_precios.' | '.$current_condicion_iva_precios);
            Log::info((int) $model->usar_condicion_fiscal_en_costeo.' | '.(int) $current_usar_condicion_fiscal_en_costeo);
            Log::info('Hubo cambios en propiedades de user');

            /**
             * @var bool $from_dolar El recálculo se acota a los artículos que dependen del dólar
             *      (ProcessSetFinalPrices, alcance del dólar global).
             *
             * 🔴 SOLO si el dólar es lo ÚNICO que cambió (misión recalculo-precios-motor-rapido,
             * seguimiento del 29/9/2026). Antes bastaba con que cambiara el dólar: si en el mismo
             * guardado cambiaba también el redondeo, el margen general o el IVA, el recálculo se
             * acotaba igual a los artículos en dólares y todo el resto del catálogo se quedaba con
             * el redondeo, el margen o el IVA viejos, sin ningún aviso. Con otro parámetro en el
             * medio, el recálculo es el completo, con origen configuracion_usuario.
             */
            $from_dolar = $cambio_el_dolar && !$cambio_otro_parametro;

            // from_dolar ya distinguia este caso; ahora ademas lo cuenta el modal.
            ProcessSetFinalPrices::dispatch(UserHelper::userId(), null, null, $from_dolar, $from_dolar ? 'dolar' : 'configuracion_usuario');
            return true;
        }
        return false;
    }

    /**
     * Tarea 4 — traduce el valor del select "Opciones de redondeo" a las cinco columnas booleanas.
     *
     * Hay TRES resultados posibles, y la diferencia entre el segundo y el tercero es la que se paso
     * por alto la primera vez que se escribio este metodo:
     *
     * 1. Un modo de la tabla ('miles', 'centenas', 'decenas', 'cincuenta', 'centavos') deja
     *    EXACTAMENTE una columna en 1 y las otras cuatro en 0.
     * 2. 'sin_redondeo' apaga las cinco. Es una eleccion explicita del usuario, no un caso de borde.
     * 3. 'personalizado', ausente, vacio o desconocido: NO se toca ninguna de las cinco columnas.
     *
     * 🔴 El caso 2 faltaba, y era una regresion funcional dura: `sin_redondeo` no esta en
     * `COLUMNAS_MODO_REDONDEO` —no le corresponde ninguna columna— asi que caia en el early-return
     * del caso 3 junto con la basura. El select lo ofrece como PRIMERA opcion y habilitada, con lo
     * cual el cliente elegia "Sin redondeo", recibia 200 OK, la pantalla recargaba `auth/me` y el
     * select volvia solo a la opcion anterior. Sin ningun mensaje de error: el peor tipo de falla.
     * Y era regresion, no un limite viejo: antes de la fachada, destildar una tilde la apagaba.
     *
     * 🔴 El caso 3 NO es defensa de mas: es la garantia que hace seguro todo el cambio, y este es el
     * lugar exacto donde alguien lo iria a "simplificar".
     *
     * - 'personalizado': el usuario tiene dos o mas columnas prendidas. `ModelForm` postea el
     *   modelo ENTERO, asi que un cliente que entra a cambiarse el telefono manda
     *   `modo_redondeo: 'personalizado'` sin haber tocado el select — es el valor que el accessor
     *   `getModoRedondeoAttribute()` le mando en el GET. Si esta rama colapsara el estado a un
     *   modo unico, le habriamos cambiado los precios de todo el catalogo por editar un telefono.
     * - ausente, vacio o desconocido: mismo tratamiento por el mismo motivo. Nunca se adivina un
     *   modo a partir de un valor que no esta en la tabla.
     *
     * La linea que separa el caso 2 del 3 es "apagar es una eleccion, adivinar no": 'sin_redondeo'
     * es un valor que el propio accessor emite y que el select ofrece, o sea que llega porque
     * alguien lo eligio. 'personalizado' tambien lo emite el accessor, pero describe un estado que
     * el select no puede reconstruir — por eso uno se honra y el otro se ignora.
     *
     * ⚠️ Limitacion conocida y FUERA DEL ALCANCE de la tarea 4, anotada donde se ve: esto escribe
     * sobre `$model`, que es la fila del usuario AUTENTICADO, mientras que `ArticleHelper::redondear()`
     * lee el redondeo del OWNER. Un empleado que elija un modo se lo guarda a si mismo y no cambia
     * ningun precio, pero `check_actualizar_articulos()` detecta el cambio igual y despacha un
     * recalculo del catalogo entero del owner que no va a mover un solo precio. `listas_de_precio` y
     * `sale_factura_print_option` resuelven esto escribiendo en `$owner_user`; el redondeo no. Ver
     * el hallazgo `20260811-el-select-de-redondeo-le-escribe-al-empleado-y-el-precio-lo-calcula-el-owner`.
     *
     * @param User $model Usuario al que se le aplica la configuracion.
     * @param Request $request Request del PUT, que puede traer o no `modo_redondeo`.
     * @return void
     */
    private function aplicar_modo_redondeo($model, Request $request) {

        $modo = $request->modo_redondeo;

        if (is_null($modo) || $modo === '') {
            return;
        }

        // Caso 2. Va ANTES del in_array de abajo porque `sin_redondeo` no es el valor de ninguna
        // columna: si se dejara caer ahi, seria indistinguible de un valor desconocido — que es
        // exactamente el bug que este bloque arregla.
        if ($modo === User::MODO_SIN_REDONDEO) {
            foreach (array_keys(User::COLUMNAS_MODO_REDONDEO) as $columna) {
                $model->$columna = 0;
            }
            return;
        }

        // Caso 3. in_array estricto sobre los modos que SI tienen columna: 'personalizado' no esta
        // en la tabla, asi que cae aca junto con cualquier valor desconocido y sale sin tocar nada.
        if (!in_array($modo, array_values(User::COLUMNAS_MODO_REDONDEO), true)) {
            return;
        }

        // Caso 1.
        foreach (User::COLUMNAS_MODO_REDONDEO as $columna => $modo_de_esa_columna) {
            $model->$columna = ($modo_de_esa_columna === $modo) ? 1 : 0;
        }
    }

    function updatePassword(Request $request) {

        if (Hash::check($request->current_password, Auth()->user()->password)) {
            $user = User::find(Auth()->user()->id);
            $user->update([
                'password' => bcrypt($request->new_password),
            ]);
            return response()->json(['updated' => true], 200);
        } else {
            return response()->json(['updated' => false], 200);
        }
    }

    function docNumberRegistered($doc_number) {
        $repeated_user = User::where('doc_number', $doc_number)->first();
        return !is_null($repeated_user);
    }

    function set_eliminar_articulos_offline($id, $value) {
        $user = User::find($id);
        $user->eliminar_articulos_offline = (int)$value;
        $user->save();
        return response(null, 200);
    }
}
