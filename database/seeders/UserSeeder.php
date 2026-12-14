<?php

namespace Database\Seeders;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\BalanzaHelper;
use App\Models\Address;
use App\Models\AfipInformation;
use App\Models\Balanza;
use App\Models\ExtencionEmpresa;
use App\Models\OnlineConfiguration;
use App\Models\User;
use App\Models\UserConfiguration;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        if (env('FOR_SERVER') == 'la_barraca') {
            $this->la_barraca();
            return;
        } 

        $this->for_user = config('app.FOR_USER');

        // API key de fallback global de Google Custom Search para los usuarios de seed: viene de
        // config/services.php (.env del servidor), nunca hardcodeada (grupo 220, prompt 02,
        // repositorio publico). Si no esta configurada, se siembra null y solo se avisa.
        $google_search_api_key = config('services.google_search.api_key');
        if (empty($google_search_api_key) && $this->command) {
            $this->command->warn('UserSeeder: GOOGLE_SEARCH_API_KEY no esta configurado, se sembro google_custom_search_api_key=null.');
        }
        $google_search_api_key = empty($google_search_api_key) ? null : $google_search_api_key;

        $ct = new Controller();
        $models = [
            [
                'default_api_version'           => 'http://empresa.local:8080',
                'inputs_size_id'                => 1,
                'id'                            => config('app.USER_ID'),
                'name'                          => 'Lucas',
                'use_archivos_de_intercambio'   => 0,
                'company_name'                  => 'Autopartes Boxes',
                // 'image_url'                     => null,
                'image_url'                     => env('APP_ENV') == 'local' ? config('app.API_URL').'/storage/icon.png' : 'https://comerciocity.com/img/logo.95c86b81.jpg',
                'doc_number'                    => '1234',
                'impresora'                     => 'XP-80',
                'email'                         => 'lucasgonzalez5500@gmail.com',
                'phone'                         => '3444622139',
                'sale_ticket_description'       => 'Hasta 15 dias de cambio trayendo este ticket',
                'password'                      => bcrypt('1234'),
                'visible_password'              => null,
                'dollar'                        => 1000,
                'home_position'                 => 1,
                'download_articles'             => 0,
                'online'                        => 'http://tienda.local:8081',
                // 'payment_expired_at'            => Carbon::now()->subDays(12),
                'payment_expired_at'            => Carbon::now()->addDays(12),
                'last_user_activity'            => Carbon::now(),
                'total_a_pagar'                 => 15000,
                'plan_id'                       => 3,
                'plan_discount'                 => 27,
                'article_ticket_info_id'        => 1,
                'estable_version'               => null,
                'siempre_omitir_en_cuenta_corriente'    => 0,
                'online_configuration'          => [
                    'online_price_type_id'          => 3,
                    'register_to_buy'               => 1,
                    'scroll_infinito_en_home'       => 1,
                    'default_article_image_url'     => 'https://api.comerciocity.com/public/storage/comerciocity-logo-cuadrado.webp',
                    'logo_url'     => 'https://api.comerciocity.com/public/storage/logo-redondo.png',
                    'pausar_tienda_online'          => 0,
                    'primary_color'                 => '#005FCC',
                    'secondary_color'               => '#333333',
                    'text_color'                    => '#EDEDED',
                    'hover_text_color'              => '#FFFFFF',
                    'background_color'              => '#FFFFFF',
                ],
                'base_de_datos'                     => 'empresa_prueba_1',

                // San blas
                'google_custom_search_api_key'      => $google_search_api_key,
                
                // Comun para todos (grupo 220, prompt 02: se saco el literal muerto que quedaba
                // acá comentado, era una key real de Google hardcodeada sin uso).
                'info_afip_del_primer_punto_de_venta'   => 0,
                'comision_funcion' => 'distri_creo',
                'google_cuota' => 100,
                'show_stock_min_al_iniciar'         => 0,
                'duracion_reporte_inventario'        => 30,
                'tienda_nube_url'                   => 'https://demo317.mitiendanube.com',
            ],
        ];


        if ($this->for_user == 'renacer') {

            $models[0]['name'] = 'Anye';
            $models[0]['company_name'] = 'Renacer Joyas y Perfumes';
            $models[0]['iva_included'] = 1;
            $models[0]['iva_condition_id'] = 2;
            // $models[0]['doc_number'] = '34702455';

            $models[0]['extencions'] = [
                // 'support_chat',

                'comerciocity_interno',
                'budgets',
                'bar_code_scanner',
                'ask_save_current_acount',
                'imagenes',
                'codigos_de_barra_por_defecto',
                // 'forzar_total',
                // 'cambiar_price_type_en_vender',
            ];

        } else if ($this->for_user == '3dtisk') {

            $models[0]['name'] = 'Juance';
            $models[0]['company_name'] = '3d Tisk';
            $models[0]['iva_included'] = 0;
            $models[0]['iva_condition_id'] = 1;
            // $models[0]['doc_number'] = '42385504';
            $models[0]['info_afip_del_primer_punto_de_venta'] = 1;
            

            $models[0]['extencions'] = [
                // 'support_chat',

                'comerciocity_interno',
                'budgets',
                // 'bar_code_scanner',
                'ask_save_current_acount',
                'imagenes',
                // 'forzar_total',
                'cajas',
                // 'ventas_con_fecha_de_entrega',
                // 'road_map_detalle_por_articulos_y_no_por_venta',
                // 'online',
            ];

        } else if ($this->for_user == 'ht5') {

            $models[0]['name'] = 'Ruben';
            $models[0]['company_name'] = 'HT5 Store';
            $models[0]['iva_included'] = 0;
            $models[0]['iva_condition_id'] = 1;
            // $models[0]['doc_number'] = '42385504';
            $models[0]['info_afip_del_primer_punto_de_venta'] = 1;
            

            $models[0]['extencions'] = [
                // 'support_chat',

                'comerciocity_interno',
                'budgets',
                // 'bar_code_scanner',
                'ask_save_current_acount',
                'imagenes',
                // 'forzar_total',
                'cajas',
                'production',
                'productionV2',
                'ventas_con_estados',
                'adjuntar_archivos_en_vantas',
                // 'ventas_con_fecha_de_entrega',
                // 'road_map_detalle_por_articulos_y_no_por_venta',
                // 'online',
            ];

        } else if ($this->for_user == 'leudinox') {

            $models[0]['name'] = 'Ariel';
            $models[0]['company_name'] = 'Leudinox';
            $models[0]['iva_included'] = 0;
            $models[0]['iva_condition_id'] = 1;
            $models[0]['info_afip_del_primer_punto_de_venta'] = 1;
            

            $models[0]['extencions'] = [
                // 'support_chat',

                'comerciocity_interno',
                'budgets',
                'ask_save_current_acount',
                'imagenes',
                'cajas',
                'ventas_con_fecha_de_entrega',
                'road_map_detalle_por_articulos_y_no_por_venta',
                'online',
                'usa_mercado_libre',

                'articulo_margen_de_ganancia_segun_lista_de_precios',
                'cambiar_price_type_en_vender',
            ];

        } else if ($this->for_user == 'san_blas') {

            $models[0]['name'] = 'Fabian';
            $models[0]['company_name'] = 'San blas';
            $models[0]['iva_included'] = 0;
            $models[0]['iva_condition_id'] = 1;
            // $models[0]['doc_number'] = '1234';
            $models[0]['info_afip_del_primer_punto_de_venta'] = 1;

            

            $models[0]['extencions'] = [
                // 'support_chat',

                'comerciocity_interno',
                'budgets',
                // 'bar_code_scanner',
                'ask_save_current_acount',
                'imagenes',
                // 'forzar_total',
                'cajas',
                // 'ventas_con_fecha_de_entrega',
                // 'road_map_detalle_por_articulos_y_no_por_venta',
                'acopios',
                'articulos_unidades_individuales',
                'check_article_stock_en_vender',
                'article_price_range',
                // 'warn_article_stock_en_vender',
            ];

        } else if ($this->for_user == 'arfren') {

            $models[0]['name'] = 'Alejandro';
            $models[0]['company_name'] = 'San blas';
            $models[0]['iva_included'] = 0;
            $models[0]['iva_condition_id'] = 1;
            // $models[0]['doc_number'] = '1234';
            $models[0]['info_afip_del_primer_punto_de_venta'] = 1;
            $models[0]['comparar_precios_de_proveedores_en_excel'] = 1;

            

            $models[0]['extencions'] = [
                // 'support_chat',

                'comerciocity_interno',
                'budgets',
                // 'bar_code_scanner',
                'ask_save_current_acount',
                'imagenes',
                // 'forzar_total',
                'cajas',
                // 'ventas_con_fecha_de_entrega',
                // 'road_map_detalle_por_articulos_y_no_por_venta',
                'acopios',
                'articulos_unidades_individuales',
                'check_article_stock_en_vender',
                'article_price_range',
                // 'warn_article_stock_en_vender',
            ];

        }  else if ($this->for_user == 'racing_carts') {

            $models[0]['name'] = 'Rafa';
            $models[0]['company_name'] = 'Racing carts';
            // «Vendo en dólares» (misión venta-en-dolares): esta cuenta trae la extensión ventas_en_dolares, así que
            // queda prendida de forma explícita (la configuración manda sobre la extensión).
            $models[0]['vende_en_dolares'] = 1;

            // $models[0]['cotizar_precios_en_dolares'] = 0;
            $models[0]['iva_included'] = 0;
            $models[0]['iva_condition_id'] = 1;
            // $models[0]['doc_number'] = '1234';
            $models[0]['info_afip_del_primer_punto_de_venta'] = 1;
            

            $models[0]['extencions'] = [
                // 'support_chat',

                'comerciocity_interno',
                'budgets',
                'ask_save_current_acount',
                'imagenes',
                'cajas',
                'articulos_unidades_individuales',
                'autopartes',
                'pagos_provisorios',

                'articulo_margen_de_ganancia_segun_lista_de_precios',
                'cambiar_price_type_en_vender',

                'ventas_en_dolares',
            ];

        } else if ($this->for_user == 'demo') {

            $models[0]['name'] = 'Lucas';
            $models[0]['company_name'] = 'Autopartes Boxes';
            $models[0]['iva_included'] = 0;
            $models[0]['iva_condition_id'] = 1;

            /*
                🔴 ESTA LISTA ES UNA COPIA DE `DemoSetupHelper::base_extencions()` MÁS LAS DOS
                QUE `apply_flag_rules()` OTORGA SIEMPRE ('cajas' e 'imagenes'), Y TIENE QUE
                SEGUIR SIÉNDOLO (misión 63, siembra-local-igual-a-demo).

                El sentido de la corrida local es ser el control de calidad de la demo, y eso
                solo se cumple si Lucas ve encendidos los MISMOS módulos que ve un lead. Hasta
                esta misión no era así: local otorgaba 16 extensiones y una demo 18, y las listas
                no se pisaban. Local NO tenía 'acopios', 'enviar_mail_a_clientes' ni las extensiones de IA
                (hoy unificadas en 'agentes_ia') -- o sea que el chat de
                WhatsApp, el asistente de IA y el escaneo de facturas de compra, que todo lead ve,
                en local no aparecían en el menú. Y al revés, local encendía 'forzar_total',
                'ventas_con_fecha_de_entrega', 'road_map_detalle_por_articulos_y_no_por_venta' y
                'cambiar_price_type_en_vender', que ninguna demo enciende.

                'cambiar_price_type_en_vender' se saca además por un motivo propio: en la demo
                sale de `apply_flag_rules()` y solo si el lead marcó que usa listas de precios.
                Local no tiene formulario y tampoco siembra listas de precios, así que tenerla
                encendida mostraba un selector de listas sobre una base sin ninguna.

                'costo_en_dolares' NO va en esta lista y no falta: el foreach de más abajo se lo
                agrega a mano a cualquier usuario que declare extensiones.

                Tres extensiones ('agentes_ia', 'motor_de_ofertas', 'tracking_buyers') tampoco van acá: las engancha
                `ExtencionesIaUserSeeder`, que `DatabaseSeeder` llama justo después de este
                seeder y `DemoSetupHelper` al final de su lista. Repetirlas duplicaría la fila
                del pivot, porque acá se usa attach() y no syncWithoutDetaching().
            */
            $models[0]['extencions'] = [
                // 'support_chat',

                'comerciocity_interno',
                'ask_save_current_acount',
                'online',
                'budgets',
                'acopios',
                'bar_code_scanner',
                'enviar_mail_a_clientes',

                /* Las dos que `DemoSetupHelper::apply_flag_rules()` otorga sin condición. */
                'cajas',
                'imagenes',
            ];

        } else if ($this->for_user == 'electro_lacarra') {

            $models[0]['name'] = 'Maxi';
            $models[0]['company_name'] = 'Electro lacarra';
            // $models[0]['doc_number'] = '34505584';
            $models[0]['iva_included'] = 0;
            $models[0]['iva_condition_id'] = 2;

            $models[0]['extencions'] = [
                // 'support_chat',

                'comerciocity_interno',
                'budgets',
                'bar_code_scanner',
                'ask_save_current_acount',
                'imagenes',
                'forzar_total',
                'mostrar_diferenia_de_precios_en_excel_para_clientes',
                'elegir_si_incluir_lista_de_precios_de_excel',
                'articulo_margen_de_ganancia_segun_lista_de_precios',
                'cambiar_price_type_en_vender',
                'articulos_unidades_individuales',
            ];

        } else if ($this->for_user == 'secure_pack') {

            $models[0]['name'] = 'Federico';
            $models[0]['iva_included'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'comerciocity_interno',
                'budgets',
                'bar_code_scanner',
                'ask_save_current_acount',
                'imagenes',
                'forzar_total',
                'cajas',
            ];

        } else if ($this->for_user == 'colman') {

            $models[0]['name'] = 'Colman';

            $models[0]['extencions'] = [
                // 'support_chat',

                'budgets',
                'production',
                'acopios',
                'online',
                'article.costo_real',
                'bar_code_scanner',
                'comerciocity_interno',
                'article_num_in_online',
                'check_sales',
                'sale.observations',
                'production.production_movement',
                'check_article_stock_en_vender',
                'costo_en_dolares',
                'check_guardar_ventas_con_cliente',
            ];

        } else if ($this->for_user == 'feito') {

            $models[0]['name'] = 'Feito';

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 1;
            $models[0]['redondear_centenas_en_vender'] = 1;
            $models[0]['ask_amount_in_vender'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'bar_code_scanner',
                'comerciocity_interno',
                'ask_save_current_acount',
                'article_variants',
                'deposit_movements',
                'consultora_de_precios',
                'cajas',
                'budgets',
                'codigos_de_barra_basados_en_numero_interno',
                'imagenes',
            ];

        } else if ($this->for_user == 'hipermax') {

            $models[0]['name'] = 'Hipermax';

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 1;
            $models[0]['ask_amount_in_vender'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'bar_code_scanner',
                'forzar_total',
                'comerciocity_interno',
                'ask_save_current_acount',
                'articles_default_in_vender',
                'fecha_impresion_en_article_tickets',
                // 'balanza_bar_code' ya no se asigna (misión balanzas-configurables, 3/10/2026):
                // las balanzas son configuración del dueño, ver las dos claves de abajo.
            ];

            // Tickets de balanza "por balanza", como Panchito después de la migración: una balanza
            // '22' de importe apuntando al artículo que usaba el código hardcodeado de la extensión
            // vieja (60 en local). Sin foreign key: la fila se crea antes que los artículos (el
            // ArticleSeeder corre después) y no rompe el orden; si el seed de artículos no llega al
            // 60, VENDER avisa "balanza sin artículo válido" en vez de imputarle el ticket a otro.
            $models[0]['tickets_de_balanza'] = 'balanzas';
            $models[0]['balanzas'] = [
                [
                    'nombre'     => 'Balanza (tickets que empiezan con 22)',
                    'prefijo'    => '22',
                    'article_id' => BalanzaHelper::articulo_de_la_extension_vieja_id(),
                    'tipo_dato'  => 'importe',
                    'digitos'    => null,
                ],
            ];

        } else if ($this->for_user == 'fenix') {

            $models[0]['name'] = 'Fenix';

            $models[0]['comision_funcion'] = 'fenix';

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'budgets',
                'online',
                'bar_code_scanner',
                'comerciocity_interno',
                'article_num_in_online',
                'sales.hide',
                'costos_en_nota_credito_pdf',
            ];

        } else if ($this->for_user == 'pack_descartables') {

            $models[0]['name'] = 'Pack Descartables';

            $models[0]['iva_included'] = 0;

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'ask_save_current_acount',
                'budgets',
                'bar_code_scanner',
                'comerciocity_interno',
                'articulo_margen_de_ganancia_segun_lista_de_precios',
                'cambiar_price_type_en_vender',
                'no_usar_codigos_de_barra',
                'deposit_movements',
                'online',
                'forzar_total',
                'cajas',
                'filtrar_clientes_por_sucursal_en_vender',
                'cambiar_price_type_en_vender_item_por_item',
                'article.costo_real',
            ];

        } else if ($this->for_user == 'mza_group') {

            $models[0]['name'] = 'Gabi';

            $models[0]['iva_included'] = 0;

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'budgets',
                'bar_code_scanner',
                'comerciocity_interno',
                'articulo_margen_de_ganancia_segun_lista_de_precios',
                'cambiar_price_type_en_vender',
                'online',
                'article.costo_real',
                'setear_precio_final_en_listas_de_precio',
                'articulos_unidades_individuales',
                'usa_tienda_nube',
                'cajas',
                'article_variants',
            ];

        } else if ($this->for_user == 'bad_girls') {

            $models[0]['name'] = 'Angeles';

            $models[0]['iva_included'] = 0;

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'budgets',
                'bar_code_scanner',
                'comerciocity_interno',
                'articulo_margen_de_ganancia_segun_lista_de_precios',
                'cambiar_price_type_en_vender',
                'online',
                'article.costo_real',
                'setear_precio_final_en_listas_de_precio',
                'cajas',
                'article_variants',
                'articulos_en_exhibicion',
            ];

        } else if ($this->for_user == 'trama') {

            $models[0]['name'] = 'Luis';

            $models[0]['iva_included'] = 0;

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'budgets',
                'bar_code_scanner',
                'comerciocity_interno',
                'articulo_margen_de_ganancia_segun_lista_de_precios',
                'cambiar_price_type_en_vender',
                'online',
                'article.costo_real',
                'setear_precio_final_en_listas_de_precio',
                'cajas',
                'resumen_caja',
            ];

        } else if ($this->for_user == 'truvari') {

            $models[0]['name'] = 'Fernando';

            $models[0]['iva_included'] = 0;

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 0;
            // $models[0]['redondear_miles_en_vender'] = 1;
            $models[0]['article_pdf_personalizado'] = 'truvari';

            $models[0]['comision_funcion'] = 'truvari';
            $models[0]['venta_terminada_comision_funcion'] = 'truvari';
            $models[0]['google_custom_search_api_key'] = $google_search_api_key;
            
            $models[0]['default_article_iva_id'] = 6;


            $models[0]['online_configuration'] = [
                'online_price_type_id'          => 3,
                'register_to_buy'               => 1,
                'scroll_infinito_en_home'       => 1,
                'default_article_image_url'     => 'http://empresa.local:8000/storage/169705209718205.jpg',
                'pausar_tienda_online'          => 0,
                'online_template_id'            => 2,
                'cantidad_tarjetas_en_telefono' => 2,
                'cantidad_tarjetas_en_tablet'   => 3,
                'cantidad_tarjetas_en_notebook' => 4,
                'cantidad_tarjetas_en_escritorio' => 4,
                'enviar_whatsapp_al_terminar_pedido'    => 1,
                'titulo_quienes_somos'    => 'Forma de compra',
                'retiro_por_local'              => 0,
                'pedir_barrio_al_registrarse'   => 1,
                'logear_cliente_al_registrar'   => 0,
            ];

            $models[0]['extencions'] = [
                // 'support_chat',

                'ask_save_current_acount',
                'article.costo_real',
                'budgets',
                'bar_code_scanner',
                'comerciocity_interno',
                // 'cambiar_price_type_en_vender',
                'deposit_movements',
                'online',
                'forzar_total',
                'cajas',
                // 'filtrar_clientes_por_sucursal_en_vender',
                // 'lista_de_precios_por_categoria',
                // 'lista_de_precios_por_rango_de_cantidad_vendida',
                'check_article_stock_en_vender',
                'atajo_buscar_por_nombre',
                'bar_codes_in_vender_table',
                'vinoteca',
                'ventas_con_fecha_de_entrega',
                'road_map_detalle_por_articulos_y_no_por_venta',
            ];

        } else if ($this->for_user == 'golo_norte') {

            $models[0]['name'] = 'Golo Norte';

            $models[0]['iva_included'] = 0;
            $models[0]['article_ticket_print_function'] = 'golonorte';

            $models[0]['comision_funcion'] = 'golonorte';

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'ask_save_current_acount',
                'budgets',
                'bar_code_scanner',
                'comerciocity_interno',
                'deposit_movements',
                'online',
                'forzar_total',
                'cajas',
                // 'filtrar_clientes_por_sucursal_en_vender',
                'lista_de_precios_por_categoria',
                'lista_de_precios_por_rango_de_cantidad_vendida',
                'check_article_stock_en_vender',
                'combos',
                'atajo_buscar_por_nombre',
                'bar_codes_in_vender_table',
                'comisiones_por_categoria',
                'indicar_vendedor_en_vender',
                'cambiar_price_type_en_vender_item_por_item',
                'ventas_con_fecha_de_entrega',
                'road_map_detalle_por_articulos_y_no_por_venta',
            ];


            $models[0]['online_configuration'] = [
                'online_price_type_id'          => 3,
                'register_to_buy'               => 1,
                'scroll_infinito_en_home'       => 1,
                'default_article_image_url'     => 'http://empresa.local:8000/storage/169705209718205.jpg',
                'pausar_tienda_online'          => 0,
                'online_template_id'            => 1,
                'cantidad_tarjetas_en_telefono' => 2,
                'cantidad_tarjetas_en_tablet'   => 3,
                'cantidad_tarjetas_en_notebook' => 4,
                'cantidad_tarjetas_en_escritorio' => 4,
                'enviar_whatsapp_al_terminar_pedido'    => 0,
            ];

        } else if ($this->for_user == 'ros_mar') {

            $models[0]['name'] = 'Ros Mar';

            $models[0]['comision_funcion'] = 'ros_mar';

            $models[0]['iva_included'] = 1;

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'budgets',
                'bar_code_scanner',
                'comerciocity_interno',
                'cambiar_price_type_en_vender',
                'articulos_precios_en_blanco',
                'articulos_con_propiedades_de_distribuidora',
                'indicar_vendedor_en_vender',
                'comision_por_proveedores',
                'ask_save_current_acount',
                'cajas',
                'no_usar_codigos_de_barra',
            ];

        } else if ($this->for_user == 'ferretodo') {

            $models[0]['name'] = 'Ferretodo';

            $models[0]['comision_funcion'] = null;

            $models[0]['iva_included'] = 0;

            $models[0]['siempre_omitir_en_cuenta_corriente'] = 0;

            $models[0]['extencions'] = [
                // 'support_chat',

                'budgets',
                'bar_code_scanner',
                'comerciocity_interno',
                'ask_save_current_acount',
                'article.costo_real',
                'guardad_cuenta_corriente_despues_de_facturar',
                'codigo_proveedor_en_vender',
                'numero_orden_de_compra_para_las_ventas',
                'maximo_descuento_posible_por_articulo_en_vender',
            ];

        }


        foreach ($models as $model) {
            $user = User::create([
                'id'                            => isset($model['id']) ? $model['id'] : null, 
                'inputs_size_id'                => isset($model['inputs_size_id']) ? $model['inputs_size_id'] : 1, 
                'api_url'                       => 'http://empresa.local:8000',
                'name'                          => $model['name'], 
                'phone'                         => $model['phone'], 
                'dollar'                        => $model['dollar'], 
                'use_archivos_de_intercambio'                  => isset($model['use_archivos_de_intercambio']) ? $model['use_archivos_de_intercambio'] : null,  
                'company_name'                  => isset($model['company_name']) ? $model['company_name'] : null,  
                'iva_included'                  => isset($model['iva_included']) ? $model['iva_included'] : 0, 
                'cotizar_precios_en_dolares'    => isset($model['cotizar_precios_en_dolares']) ? $model['cotizar_precios_en_dolares'] : 1, 
                'comision_funcion'                  => isset($model['comision_funcion']) ? $model['comision_funcion'] : null, 
                'venta_terminada_comision_funcion'                  => isset($model['venta_terminada_comision_funcion']) ? $model['venta_terminada_comision_funcion'] : null, 
                'comparar_precios_de_proveedores_en_excel'                  => isset($model['comparar_precios_de_proveedores_en_excel']) ? $model['comparar_precios_de_proveedores_en_excel'] : null, 
                'impresora'                     => isset($model['impresora']) ? $model['impresora'] : null, 
                'doc_number'                    => $model['doc_number'], 
                'info_afip_del_primer_punto_de_venta'                    => $model['info_afip_del_primer_punto_de_venta'],                 
                'tamano_letra'                  => 2.5,
                'email'                         => $model['email'], 
                'password'                      => $model['password'],  
                'image_url'                     => $model['image_url'],  
                'visible_password'              => $model['visible_password'],  
                'download_articles'             => isset($model['download_articles']) ? $model['download_articles'] : null,  
                'address_id'                    => isset($model['address_id']) ? $model['address_id'] : null,  
                'owner_id'                      => isset($model['owner_id']) ? $model['owner_id'] : null,  
                'admin_access'                  => isset($model['admin_access']) ? $model['admin_access'] : null, 
                'redondear_centenas_en_vender'  => isset($model['redondear_centenas_en_vender']) ? $model['redondear_centenas_en_vender'] : 0, 
                'redondear_miles_en_vender'  => isset($model['redondear_miles_en_vender']) ? $model['redondear_miles_en_vender'] : 0, 
                'article_pdf_personalizado'  => isset($model['article_pdf_personalizado']) ? $model['article_pdf_personalizado'] : null, 
                'ask_amount_in_vender'  => isset($model['ask_amount_in_vender']) ? $model['ask_amount_in_vender'] : 1, 
                'payment_expired_at'            => isset($model['payment_expired_at']) ? $model['payment_expired_at'] : null,  
                'online'                        => isset($model['online']) ? $model['online'] : null,
                'home_position'                 => isset($model['home_position']) ? $model['home_position'] : null,
                'plan_id'                       => isset($model['plan_id']) ? $model['plan_id'] : null,
                'plan_discount'                 => isset($model['plan_discount']) ? $model['plan_discount'] : null,
                'article_ticket_info_id'                 => isset($model['article_ticket_info_id']) ? $model['article_ticket_info_id'] : null,
                'siempre_omitir_en_cuenta_corriente'                 => isset($model['siempre_omitir_en_cuenta_corriente']) ? $model['siempre_omitir_en_cuenta_corriente'] : null,
                'article_ticket_print_function'                 => isset($model['article_ticket_print_function']) ? $model['article_ticket_print_function'] : null,
                'total_a_pagar'                 => isset($model['total_a_pagar']) ? $model['total_a_pagar'] : null,
                'app_url'                       => isset($model['app_url']) ? $model['app_url'] : null,
                'base_de_datos'                 => isset($model['base_de_datos']) ? $model['base_de_datos'] : null,
                'google_custom_search_api_key'                 => isset($model['google_custom_search_api_key']) ? $model['google_custom_search_api_key'] : null,
                'default_article_iva_id'                 => isset($model['default_article_iva_id']) ? $model['default_article_iva_id'] : null,
                'dias_alertar_empleados_ventas_no_cobradas'        => 1,
                'dias_alertar_administradores_ventas_no_cobradas'  => 1,
                'default_version'               => 'http://empresa.local:8080',
                // 'default_version'               => env('APP_ENV') == 'local' ? 'http://empresa.local:8080' : $model['default_version'],
                'estable_version'               => null,
                'google_cuota'                 => isset($model['google_cuota']) ? $model['google_cuota'] : null,
                'show_stock_min_al_iniciar'                 => isset($model['show_stock_min_al_iniciar']) ? $model['show_stock_min_al_iniciar'] : 1,
                'tienda_nube_url'                 => isset($model['tienda_nube_url']) ? $model['tienda_nube_url'] : 1,
                // 'estable_version'               => env('APP_ENV') == 'local' ? 'http://empresa.local:8081' : $model['estable_version'],
            ]);

            
            if (is_null($user->owner_id)) {

                if (isset($model['extencions'])) {
                    $model['extencions'][] = 'costo_en_dolares';
                    foreach ($model['extencions'] as $extencion_slug) {
                        $extencion = ExtencionEmpresa::where('slug', $extencion_slug)
                                                    ->first();
                        $user->extencions()->attach($extencion->id);
                    }
                    if (in_array('articulo_margen_de_ganancia_segun_lista_de_precios', $model['extencions'], true)) {
                        $user->listas_de_precio = 1;
                        $user->save();
                    }
                }

                // Cómo lee VENDER los tickets de balanza (misión balanzas-configurables): solo para
                // los perfiles que lo declaran. Los demás quedan en NULL (no leen balanzas).
                if (isset($model['tickets_de_balanza'])) {
                    $user->tickets_de_balanza = $model['tickets_de_balanza'];
                    $user->save();
                }

                // Las balanzas del ABM del perfil, si las declara.
                if (isset($model['balanzas'])) {
                    foreach ($model['balanzas'] as $balanza) {
                        $balanza['user_id'] = $user->id;
                        Balanza::create($balanza);
                    }
                }
                
                Log::info('env user_Id: '.config('app.USER_ID'));
                Log::info('env FOR_USER: '.config('app.FOR_USER'));
                UserConfiguration::create([
                    'current_acount_pagado_details'         => 'Saldado',
                    'current_acount_pagandose_details'      => 'Recibo de pago',
                    'iva_included'                          => 1,
                    'limit_items_in_sale_per_page'          => null,
                    'can_make_afip_tickets'                 => 1,
                    'user_id'                               => config('app.USER_ID'),
                ]);

                // La condicion fiscal ya no vive en user_configurations: vive en users (grupo 231, prompt 01).
                // Toda cuenta sembrada nace como Responsable Inscripto y con la dinamica contable real activada,
                // igual que las cuentas que crea HelperController::store_user().
                $user->condicion_iva_precios = User::CONDICION_RRII;
                $user->usar_condicion_fiscal_en_costeo = 1;
                $user->save();


                if (
                    env('APP_ENV') == 'local'
                    || $this->for_user == 'demo'
                ) {
                    
                    AfipInformation::create([
                        'iva_condition_id'      => 1,
                        'razon_social'          => 'RRII Kiosco Verde',
                        'domicilio_comercial'   => 'Pellegrini 1876',
                        'cuit'                  => '20175018841',
                        // 20175018841 papa 
                        // 20167430490 felix
                        // 20381712010 Nico Ferretodo
                        'punto_venta'           => 4,
                        'ingresos_brutos'       => '20175018841',
                        'inicio_actividades'    => Carbon::now()->subYears(5),
                        'user_id'               => config('app.USER_ID'),
                    ]);
                    
                    AfipInformation::create([
                        'iva_condition_id'      => 2,
                        'razon_social'          => 'Lucas Mono',
                        'domicilio_comercial'   => 'Pellegrini 1876',
                        'cuit'                  => '20423548984',
                        'punto_venta'           => 2,
                        'ingresos_brutos'       => '20423548984',
                        'inicio_actividades'    => Carbon::now()->subYears(5),
                        'user_id'               => config('app.USER_ID'),
                    ]);
                    AfipInformation::create([
                        'iva_condition_id'      => 2,
                        'razon_social'          => 'Lucas Mono E',
                        'domicilio_comercial'   => 'Pellegrini 1876',
                        'cuit'                  => '20423548984',
                        'punto_venta'           => 3,
                        'ingresos_brutos'       => '20423548984',
                        'inicio_actividades'    => Carbon::now()->subYears(5),
                        'user_id'               => config('app.USER_ID'),
                    ]);
                }

                if (isset($model['online_configuration'])) {
                    $online_configuration               = $model['online_configuration'];
                    $online_configuration['user_id']    = config('app.USER_ID');
                    $online_configuration['titulo_quienes_somos']    = 'Quienes somos';
                    $online_configuration['quienes_somos']    = '<h2>Un equipo cerca tuyo</h2><p>Somos una <strong>pyme ferretera</strong> arraigada en la región: nos mueve el barrio, el obrador y el vecino que arma el trabajo en casa. Trabajamos con <strong>precios competitivos</strong>, stock pensado para lo cotidiano y un equipo que apuesta a la <strong>buena atención</strong>: asesoramiento honesto, respuesta rápida y resolver en el acto lo que hace falta en herramientas, pinturería, electricidad, plomería y más.</p><h2>Precios claros y confianza de verdad</h2><p>No vendemos solo productos: vendemos tranquilidad. Nos ocupamos de orientarte cuando no tenés certeza del repuesto, de recomendar alternativas cuando conviene y de sostener una relación basada en la confianza con mayoristas, cuentas corrientes y vecinos. Esa mezcla de <strong>precio justo</strong>, disponibilidad y trato cercano es lo que nos diferencia día a día.</p><h2>Tu catálogo online y pedidos sin vueltas</h2><p>Nuestra <strong>tienda online</strong> está pensada para ahorrarte tiempo: clientes y cuentas pueden <strong>recorrer el catálogo con rapidez</strong>, comparar referencias y <strong>enviar pedidos de forma práctica</strong>, reduciendo llamadas repetidas y malentendidos en el pedido. Si tu ferretería o casa de materiales vive de la confianza del barrio y querés digitalizar ventas sin complicarte la operación diaria, <strong>un ecommerce como el de ComercioCity</strong> es la herramienta que muchos negocios como el tuyo están buscando para estar a la altura de lo que hoy esperan quienes compran.</p>';
                    $online_configuration['facebook']    = 'htts://facebook.com';
                    $online_configuration['instagram']    = 'htts://instagram.com';
                    $online_configuration['mensaje_contacto']    = 'Comunicate con nosotros';
                    
                    OnlineConfiguration::create($online_configuration);
                }
            }
            if (!is_null($user->owner_id)) {
                foreach ($model['permissions_slug'] as $permission_slug) {
                    $user->permissions()->attach($ct->getModelBy('permission_empresas', 'slug', $permission_slug, false, 'id'));
                }
            }
        }
    }

    function la_barraca() {
        $commerce = User::create([
            'id'                            => 3,
            'name'                          => 'Oscar',
            'email'                         => null,
            // 'hosting_image_url'             => 'http://miregistrodeventas.local:8001/storage/brljlnhpojrrnk0hfapz.jpeg',
            // 'phone'                         => '3444622139',
            'company_name'                  => 'La barraca',
            'status'                        => 'commerce',
            'plan_id'                       => 6,
            'type'                          => 'provider',
            'password'                      => bcrypt('1234'),
            'percentage_card'               => 0,
            // 'has_delivery'                  => 1,
            'dollar'                        => 200,
            'doc_number'                    => '21491373',
            // 'delivery_price'                => 70,
            // 'online_prices'                 => 'all',
            // 'online'                        => 'http://kioscoverde.local:8080',
            // 'order_description'             => 'Observaciones',
            // 'show_articles_without_images'  => 1,
            // 'default_article_image_url'     => 'http://miregistrodeventas.local:8001/storage/ajx4wszusy7hp2vditgb.webp',
            'created_at'                    => Carbon::now()->subMonths(2),
        ]);

        Address::create([
            'street'        => 'Alfredo palacios 333',
            'street_number' => 3322,
            'city'          => 'Gualeguay',
            'lat'           => '1',
            'lng'           => '1',
            'province'      => 'Entre Rios',
            'user_id'       => $commerce->id,
        ]);

        $commerce->extencions()->attach([1, 2, 4, 5, 7, 8, 9]);
        UserConfiguration::create([
            'current_acount_pagado_details'         => 'Recibo de pago (saldado)',
            'current_acount_pagandose_details'      => 'Recibo de pago',
            'iva_included'                          => 1,
            'limit_items_in_sale_per_page'          => null,
            'can_make_afip_tickets'                 => 1,
            'user_id'                               => $commerce->id,
        ]);

        // La condicion fiscal ya no vive en user_configurations: vive en users (grupo 231, prompt 01).
        // Toda cuenta sembrada nace como Responsable Inscripto y con la dinamica contable real activada,
        // igual que las cuentas que crea HelperController::store_user().
        $commerce->condicion_iva_precios = User::CONDICION_RRII;
        $commerce->usar_condicion_fiscal_en_costeo = 1;
        $commerce->save();

        AfipInformation::create([
            'iva_condition_id'      => 1,
            'razon_social'          => 'La Barraca',
            'domicilio_comercial'   => 'Alfredo palacios 333',
            'cuit'                  => '20175018841',
            'punto_venta'           => 4,
            'ingresos_brutos'       => '20175018841',
            'inicio_actividades'    => Carbon::now()->subYears(5),
            'user_id'               => $commerce->id,
        ]);
    }
}
