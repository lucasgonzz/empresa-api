<?php

namespace App\Http\Controllers\Helpers;

use App\Exceptions\BaseConDatosException;
use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Http\Controllers\Helpers\PdfColumnProfileWhatsappDefaultHelper;
use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Models\Address;
use App\Models\ExtencionEmpresa;
use App\Models\OnlineConfiguration;
use App\Models\OnlineTemplate;
use App\Models\User;
use App\Services\ImageSearch\ImageSearchProviderFactory;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * Helper que concentra la lógica de "configurar un sistema para un cliente real":
 * migrar, crear el User con sus datos reales, asignar extensiones y correr
 * los seeders de datos de referencia (sin datos de demo).
 *
 * Se extrajo de UserSetupController::setup para poder reutilizarla desde el
 * endpoint admin-sync/user-setup que dispara admin-api al promover un Lead
 * a Cliente.
 *
 * Diferencias principales con DemoSetupHelper:
 * - Usa datos reales del array $data (user_id, doc_number, email, phone, total_a_pagar).
 * - No corre SaleDemoSeeder ni SaleReporteSeeder (base limpia de producción).
 * - No crea puntos de venta AFIP de ejemplo.
 * - No llama a set_company_performances.
 * - Respeta el user_id que llega en el payload (no usa config('app.USER_ID')).
 *
 * Nota: ejecuta `migrate:fresh`, por lo tanto vacía toda la base del sistema
 * destino. Solo debe correrse sobre instancias recién instaladas.
 *
 * 🔴 Y ESO YA NO ES UNA PROMESA, ES UNA GUARDA (misión blindar-user-setup, 5/10/2026):
 * `run()` empieza llamando a `BorradoTotalDeBaseHelper`, que se niega —con una
 * BaseConDatosException y sin tocar nada— si la base ya tiene datos de negocio, salvo que el
 * payload traiga `forzar_borrado_total` + `confirmar_base_de_datos` (el nombre exacto de la
 * base) Y quien llama haya verificado la clave de admin de la instancia y la pase como segundo
 * argumento (misión cerrar-forzado-user-setup, 10/10/2026: el nombre de la base se adivina, no es
 * una credencial). Antes no había nada: el 5/10/2026 un test de admin-api le pegó por error a la
 * producción de Panchito y este método le vació la base entera (102.754 ventas, 6.952
 * artículos) porque la ruta es pública y `migrate:fresh` no pregunta. La guarda está ACÁ y no
 * en los controladores a propósito; el porqué completo está en BorradoTotalDeBaseHelper.
 */
class UserSetupHelper
{
    /**
     * Key historica de Google Custom Search de clientes reales. Queda como respaldo
     * para cuando admin-api no manda 'google_custom_search_api_key' en el payload
     * (llamada directa al endpoint, instalación vieja, o setting todavía sin cargar
     * en admin-spa).
     *
     * TODO (grupo 220, prompt 02): este literal debería pasar a
     * config('services.google_search.api_key') como el resto de los fallbacks de Google
     * Custom Search, pero este archivo lo toca el grupo 218 — no se resuelve acá para no
     * pisarse con esa otra tarea.
     */
    private const GOOGLE_API_KEY_FALLBACK = 'AIzaSyB8e-DlJMtkGxCK29tAo17lxBKStXtzeD4';

    /**
     * Ejecuta el setup completo de un sistema de producción.
     *
     * @param array<string, mixed> $data Claves esperadas (las opcionales se asumen falsy):
     *                                   user_id (required), user_name, company_name,
     *                                   doc_number, email, phone, total_a_pagar,
     *                                   business_type (required),
     *                                   use_deposits, use_price_lists, iva_included,
     *                                   ask_amount_in_vender, redondear_centenas_en_vender,
     *                                   redondear_centenas_para_arriba (opcional),
     *                                   omitir_cuentas_corrientes, ventas_con_fecha_de_entrega,
     *                                   cajas, usar_codigos_de_barra, codigos_de_barra_por_defecto,
     *                                   consultora_de_precios, imagenes, produccion,
     *                                   address_1..3, price_type_1..3,
     *                                   serper_api_key (opcional, misión serper-en-user-setup),
     *                                   forzar_borrado_total + confirmar_base_de_datos (opcionales: solo
     *                                   para re-correr el setup sobre una base que YA tiene datos, y
     *                                   solo valen con $con_clave_de_admin === true; ver
     *                                   BorradoTotalDeBaseHelper)
     *
     * @param bool $con_clave_de_admin Si la puerta que llama YA verificó la clave de admin de la
     *                                 instancia (ClaveDeAdminEnSetup::trae_la_clave_de_admin()). Solo
     *                                 con `true` el borrado total que pide el payload se acepta. Por
     *                                 defecto false: una puerta nueva que llame run($request->all())
     *                                 no puede forzar; para eso tiene que verificar la clave y pasarla
     *                                 a propósito.
     *
     * @return User Usuario creado
     *
     * @throws BaseConDatosException Si la base ya tiene datos de negocio y no se autorizó el borrado
     *                               total (payload + clave de admin). No se tocó nada.
     */
    public static function run(array $data, $con_clave_de_admin = false)
    {
        /*
            🔴 PRIMERA SENTENCIA, ANTES DE CUALQUIER OTRA COSA y antes del `migrate:fresh` de abajo
            (hay un test que lee este código y falla si alguien las reordena).

            Va acá adentro y no en los controladores porque `run()` es el único punto por el que pasan
            TODAS las puertas de user-setup, las de hoy y las que se agreguen mañana. Una base con
            datos NO se vacía sin autorización explícita: el 5/10/2026 un POST perdido de un test de
            admin-api le dejó en cero la base de Panchito (102.754 ventas) justamente porque acá no
            se miraba nada. Si te tienta sacarla "porque el controlador ya valida", no: el
            controlador no ve lo que mañana llame a run().

            `$con_clave_de_admin` pasa tal cual: la guarda es la que decide, y solo un `true` estricto
            (la clave ya verificada por la puerta) habilita el borrado total que pida el payload.
        */
        BorradoTotalDeBaseHelper::exigir_base_sin_datos_o_autorizacion($data, $con_clave_de_admin);

        // `migrate:fresh` limpia la base antes de cualquier inserción
        Artisan::call('migrate:fresh', ['--force' => true]);

        // Crear el usuario dueño del sistema con sus datos reales
        $user = self::create_user($data);

        /**
         * PdfColumnProfileSeeder y otros seeders usan config('app.USER_ID'); alinear con el owner nuevo.
         */
        config(['app.USER_ID' => $user->id]);

        // Extensiones y seeders se arman dinámicamente según los flags del form
        $extencions = self::base_extencions();
        $seeders = self::base_seeders();

        self::apply_business_type_rules($data, $extencions, $seeders);
        self::apply_flag_rules($data, $extencions, $seeders);

        // El ExtencionSeeder debe existir antes del sync para tener los registros
        Artisan::call('db:seed', ['--class' => 'ExtencionSeeder', '--force' => true]);

        /*
            Misión agentes-ia-extension-unica (22/10/2026): 'agentes_ia' NO esta en ExtencionSeeder --
            vive solo en su seeder (idempotente), que ademas marca en desuso las seis extensiones de
            IA que reemplaza. Se corre para que la fila exista en el catalogo de todo sistema real,
            pero 🔴 NO se otorga: 'agentes_ia' no esta en base_extencions(), un sistema nuevo de
            produccion NO la trae y se activa por cliente (desde el admin o el configurador de
            extensiones). Reemplaza a las llamadas a ExtencionEmpresaWhatsappSeeder y
            ExtencionEscaneoFacturaCompraSeeder que habia aca.
        */
        Artisan::call('db:seed', ['--class' => 'ExtencionAgentesIaSeeder', '--force' => true]);

        // Vinculamos las extensiones elegidas al usuario
        $extModels = ExtencionEmpresa::whereIn('slug', $extencions)->get();
        $user->extencions()->sync($extModels->pluck('id'));

        /*
            Listas de precios (misión prueba-listas-siempre, 3/11/2026): todo negocio trabaja con
            listas, así que el flag se prende SIEMPRE (antes, solo con `use_price_lists`). Con una
            sola lista la interfaz se comporta como la de un negocio sin listas (la SPA muestra la
            interfaz de listas desde la segunda). Ver crear_price_types(): si el formulario no trae
            listas, nace la lista «Precio final».
        */
        $user->listas_de_precio = 1;
        $user->save();

        /*
            Sucursales (misión sucursal-siempre, 23/10/2026, D10): el sistema nace SIEMPRE con al menos
            una. Con `use_deposits`, las de address_1..3 como siempre (la primera, principal); sin
            `use_deposits`, una "Principal". Ver crear_sucursales(). La extensión de movimientos entre
            depósitos (`deposit_movements`) se sigue dando solo con `use_deposits` (D11, en
            apply_flag_rules): con una sola sucursal no hay entre qué mover.
        */
        self::crear_sucursales($data, $user);

        // Las listas del formulario, o «Precio final» si no viene ninguna. Siempre ANTES del foreach
        // de seeders: ArticleTicketDesignSeeder crea un diseño de etiquetas por lista.
        self::crear_price_types($data);

        foreach ($seeders as $seeder) {
            Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
        }

        // Si algún seeder tocó las sucursales, que quede igual UNA sola principal (D2).
        Address::asegurar_principal($user->id);

        // Descuentos/recargos por metodo de pago (dependen de que CurrentAcountPaymentMethodSeeder ya haya corrido).
        self::crear_current_acount_payment_method_discounts($data, $user->id);

        self::assign_pdf_whatsapp_defaults_for_owner($user->id);

        self::set_default_sale_factura_print_option($user);

        // Tienda online por defecto para que el sistema tenga URL pública
        self::tienda($data);

        return $user;
    }

    /**
     * Marca perfiles Remito y Factura comun como predeterminados para WhatsApp del owner.
     *
     * @param int $owner_id
     * @return void
     */
    private static function assign_pdf_whatsapp_defaults_for_owner($owner_id)
    {
        PdfColumnProfileWhatsappDefaultHelper::apply_whatsapp_defaults_for_owner($owner_id, false);
    }

    /**
     * Preferencia por defecto del dueño para el botón "Imprimir" de la factura ARCA (tarjetita en
     * Ventas): PDF A4 fiscal en vez del ticket común. Reutiliza el mismo perfil "Factura comun"
     * que ya se resuelve para el default de WhatsApp (PdfColumnProfileSeeder lo siembra antes de
     * llegar acá). Si no se encuentra un perfil válido, no se toca la preferencia (queda en el
     * default null = ticket común).
     *
     * @param User $user
     * @return void
     */
    private static function set_default_sale_factura_print_option($user)
    {
        $factura_profile = PdfColumnProfileWhatsappDefaultHelper::resolve_factura_whatsapp_profile($user->id);

        if ($factura_profile) {
            $user->sale_factura_print_option = 'factura_a4:'.$factura_profile->id;
            $user->save();
        }
    }

    /**
     * Crea el registro User con los datos reales del cliente.
     * A diferencia del DemoSetupHelper, usa user_id, doc_number, email y phone
     * del array de datos en lugar de valores hardcodeados de demo.
     *
     * @param array<string, mixed> $data
     *
     * @return User
     */
    private static function create_user(array $data)
    {
        /**
         * Nombre del User: payload suele mandar user_name; si viene vacío, name o contact_name (admin-api).
         */
        $display_name = self::resolve_user_display_name_from_setup_data($data);

        $owner = User::create([
            'id'                            => $data['user_id'] ?? null,
            // El /public lo decide ApiUrlHelper según VPS; hardcodearlo dejaba a los clientes en VPS con la columna api_url apuntando a una ruta inexistente.
            'api_url'                       => ApiUrlHelper::public_base(),
            'name'                          => $display_name,
            'use_archivos_de_intercambio'   => 0,
            'company_name'                  => $data['company_name'] ?? null,
            // Logo del negocio (se estampa en los comprobantes, ver PdfHelper): admin-api lo manda
            // opcionalmente como 'logo_url' desde el formulario de implementacion; el placeholder
            // de abajo es el fallback historico para cuando no llega (admin viejo, o cliente que
            // completo el form antes de este campo), no un valor fijo.
            'image_url'                     => (isset($data['logo_url']) && trim((string) $data['logo_url']) !== '')
                ? trim((string) $data['logo_url'])
                : 'https://api-demo.comerciocity.com/public/storage/174292591094040.png',
            'doc_number'                    => $data['doc_number'] ?? null,
            'impresora'                     => 'comerciocity',
            'email'                         => $data['email'] ?? null,
            'phone'                         => $data['phone'] ?? null,
            'sale_ticket_description'       => null,
            'password'                      => bcrypt('1234'),
            'visible_password'              => null,
            'dollar'                        => 1000,
            'home_position'                 => 1,
            'download_articles'             => 0,
            'online'                        => null,
            'payment_expired_at'            => Carbon::now()->addDays(20),
            'total_a_pagar'                 => $data['total_a_pagar'] ?? null,
            'plan_id'                       => null,
            'plan_discount'                 => null,
            'article_ticket_info_id'        => 1,
            'estable_version'               => null,
            'iva_included'                  => !empty($data['iva_included']) ? 1 : 0,
            'ask_amount_in_vender'          => !empty($data['ask_amount_in_vender']) ? 1 : 0,
            'redondear_centenas_en_vender'  => !empty($data['redondear_centenas_en_vender']) ? 1 : 0,
            // Sentido del redondeo por centenas (ceil). Opcional: el admin hoy no lo manda y queda en 0.
            'redondear_centenas_para_arriba' => !empty($data['redondear_centenas_para_arriba']) ? 1 : 0,
            // omitir_cuentas_corrientes llega como booleano directo (al revés del demo)
            'siempre_omitir_en_cuenta_corriente' => !empty($data['omitir_cuentas_corrientes']) ? 1 : 0,
            // Si trabaja con costos en dolares, define si el precio final de esos articulos queda cotizado a pesos (1) o en dolares (0).
            'cotizar_precios_en_dolares'    => !empty($data['cotizar_precios_en_dolares']) ? 1 : 0,
            // «Vendo en dólares» (misión venta-en-dolares): apagado salvo que el formulario de implementación del
            // admin tilde «ventas en dólares». 0 explícito (no NULL): NULL significa «todavía no migrado» y se leería
            // como la extensión.
            'vende_en_dolares'              => !empty($data['ventas_en_dolares']) ? 1 : 0,
            'base_de_datos'                 => 'empresa_prueba_1',
            // API key de Google Custom Search: la manda admin-api (RunUserSetupService, configurable
            // desde admin-spa via AdminSetting); si no llega, se usa la key historica de clientes reales.
            'google_custom_search_api_key'  => (isset($data['google_custom_search_api_key']) && trim((string) $data['google_custom_search_api_key']) !== '')
                ? trim((string) $data['google_custom_search_api_key'])
                : self::GOOGLE_API_KEY_FALLBACK,
            // Cuota de Google del usuario real: la manda admin-api (RunUserSetupService, configurable
            // desde admin-spa vía AdminSetting); si no llega (llamada directa, instalación vieja), 300.
            // Decisión de Lucas (tanda correctivos 24/8): cliente real 300, demo 100 (DemoSetupHelper).
            'google_cuota'                  => (isset($data['google_cuota']) && is_numeric($data['google_cuota']))
                ? (int) $data['google_cuota']
                : 300,
            // Clave de Serper del comercio (misión serper-en-user-setup, 28/9/2026): la manda admin-api
            // (RunUserSetupService, configurable desde admin-spa vía AdminSetting) SOLO si está cargada.
            // Sin fallback propio a propósito, a diferencia de la de Google: si no llega (o no tiene
            // forma de clave) queda null y el buscador de imágenes usa SERPER_API_KEY del .env
            // (ImageSearchProviderFactory::clave_serper_para()). 🔴 Es un secreto: User::$hidden la
            // saca de toda respuesta al navegador.
            'serper_api_key'                => ImageSearchProviderFactory::clave_serper_del_payload($data),

            /*
                Pedido de Lucas (27/8/2026): un cliente real tambien nace con la dinamica de costeo
                por condicion fiscal ENCENDIDA -- la tilde "Calcular costos segun la condicion de
                IVA" de las propiedades del usuario -- y como Responsable Inscripto.

                Mismo criterio que `HelperController::store_user()` y que `DemoSetupHelper`: el `0`
                que trae por default la migracion
                `2026_07_27_120000_add_costeo_condicion_fiscal_to_users_table` existe para no
                moverle el costeo a las cuentas viejas, no para las que se crean de aca en adelante.

                🔴 CAMBIA COMO SE INTERPRETA EL COSTO QUE CARGA EL COMERCIO, y hay que saberlo.
                `users.aplicar_iva_al_costo` trae default `1` desde su migracion
                (`2026_04_29_115713_add_aplicar_iva_al_costo_to_users`) y este helper nunca lo
                seteaba: una instalacion nueva nacia en LEGACY con esa tilde prendida, o sea con
                `iva_va_al_costo()` en true, y el pipeline hace
                `if (!iva_va_al_costo()) aplicar_iva()` -- el IVA se daba por incluido dentro del
                costo cargado y no se sumaba en ningun lado. Desde ahora el costo se lee como NETO
                y el IVA se suma al vender, que es lo correcto para un Responsable Inscripto.

                Medido el 27/8/2026 con `php artisan costeo:simular` sobre el fixture de testing:
                para el mismo costo y el mismo margen, el precio final sube exactamente la alicuota
                de IVA del articulo (21% / 10,5%) y el costo real no se mueve.

                Es un cambio para las instalaciones NUEVAS solamente: ningun cliente ya instalado
                se toca, porque el default `0` de
                `2026_07_27_120000_add_costeo_condicion_fiscal_to_users_table` los deja donde
                estaban. Si el comercio es Monotributista, lo cambia desde sus propiedades y el
                sistema recalcula los precios (`UserController`).
            */
            'condicion_iva_precios'         => User::CONDICION_RRII,
            'usar_condicion_fiscal_en_costeo' => 1,
        ]);

        // Solo esta alta de una instalación real inscribe al dueño. Nunca al entrar ni al actualizar.
        PrimerRecorridoHelper::enroll_owner($owner);

        return $owner;
    }

    /**
     * Obtiene el nombre a persistir en users.name desde el payload de user-setup.
     *
     * @param array<string, mixed> $data
     *
     * @return string
     */
    private static function resolve_user_display_name_from_setup_data(array $data)
    {
        $candidates = [
            isset($data['user_name']) ? trim((string) $data['user_name']) : '',
            isset($data['name']) ? trim((string) $data['name']) : '',
            isset($data['contact_name']) ? trim((string) $data['contact_name']) : '',
            isset($data['company_name']) ? trim((string) $data['company_name']) : '',
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return 'Cliente';
    }

    /**
     * Extensiones de base que todos los sistemas de producción reciben.
     * Son menos que en demo (sin datos de ejemplo). 'online' va igual que en demo.
     *
     * @return string[]
     */
    private static function base_extencions()
    {
        return [
            'comerciocity_interno',
            'ask_save_current_acount',
            'online',
            'enviar_mail_a_clientes',

            /*
                Sin estas 2 extensiones encendidas, los modulos de motor de ofertas y tracking de
                compradores quedan con las rutas en 403. Mismo fix que ya tiene DemoSetupHelper.
            */
            'motor_de_ofertas',
            'tracking_buyers',

            /*
                🔴 Misión agentes-ia-extension-unica (22/10/2026): ACÁ YA NO VA NINGUNA DE IA, y no es un
                olvido. Hasta hoy iban de base asistente_ia, escaneo_factura_compra, whatsapp,
                sugerencias_inteligentes y sugerencias_compras. Ahora toda la IA es UNA extension,
                'agentes_ia', y un sistema real nuevo NO la trae: se activa por cliente (decision de
                Lucas del 22/10/2026: "nadie hereda", las altas nuevas de produccion no la traen por
                defecto). DemoSetupHelper::base_extencions() si la otorga, porque una demo existe para
                mostrarla.
            */
        ];
    }

    /**
     * Seeders de datos de referencia que siempre corren en un sistema nuevo.
     * No incluye seeders de datos de demo (Clients, Providers, Sales, etc.).
     *
     * @return string[]
     */
    private static function base_seeders()
    {
        return [
            'SaleChannelSeeder',
            'CheckStatusSeeder',
            'OnlineTemplateSeeder',
            'ConceptoStockMovementSeeder',
            'UnidadMedidaSeeder',
            'PermissionSeeder',
            'OrderStatusSeeder',
            'ProviderOrderStatusSeeder',
            'OnlinePriceTypeSeeder',
            'DepositMovementStatusSeeder',
            'CAPaymentMethodTypeSeeder',
            // Tipos de metodo de pago de la TIENDA ONLINE. Es otro seeder que el `CA...` de
            // arriba (ese es el de cuenta corriente) y hasta el 3/9/2026 no lo llamaba nadie:
            // toda instalacion nueva quedaba con el desplegable "Tipo" vacio en
            // ABM -> Tienda online -> Metodos de pago, o sea sin forma de dar de alta el cobro
            // online. Los nombres parecidos taparon el hueco durante mucho tiempo.
            'PaymentMethodTypeSeeder',

            'IvaSeeder',
            'MonedaSeeder',

            'IvaConditionSeeder',

            'OrderProductionStatusSeeder',
            'CurrentAcountPaymentMethodSeeder',
            'BudgetStatusSeeder',

            'ArticleTicketInfoSeeder',

            'UnidadFrecuenciaSeeder',

            'ConceptoMovimientoCajaSeeder',

            'AfipTipoComprobanteSeeder',

            'ColorSeeder',
            'ArticlePropertyTypeSeeder',
            'ArticlePropertyValueSeeder',
            'ArticlePropertySeeder',

            'ProductionBatchStatusSeeder',
            'ProductionBatchMovementTypeSeeder',
            'RecipeRouteTypeSeeder',

            /*
                Orden obligatorio: PdfColumnOptionSeeder sincroniza el catalogo global de
                columnas (tabla pdf_column_options, sin user_id) y los tres seeders
                de perfiles que siguen lo necesitan poblado. PdfColumnProfileSeeder crea los perfiles de
                venta (Remito, Factura comun), PdfColumnProfileArticleSeeder el de listado de
                articulos y PdfColumnProfileDocumentosSeeder los de presupuesto y pedido online
                (itera los duenios, asi que como el de articulos necesita al usuario ya creado: el
                foreach que corre esta lista es posterior a create_user()). No reordenar.
            */
            'SheetTypeSeeder',
            'PdfColumnOptionSeeder',
            'PdfColumnProfileSeeder',
            'PdfColumnSinPreciosSeeder',
            'PdfColumnProfileArticleSeeder',
            'PdfColumnProfileDocumentosSeeder',
            /*
                "Ticket remito" y "Ticket factura" de comandera (mision diseno-ticket-comandera,
                9/10/2026). Itera los duenios como el de documentos de arriba y va despues de
                PdfColumnProfileSeeder (asegura solo los rollos y el catalogo de columnas). Nacen sin
                diseño: imprimen el Ticket 2.0 de siempre.
            */
            'PdfTicketComanderaSeeder',
            'PdfColumnProfileComisionesSeeder',
            'InputsSizeSeeder',

            /*
                Defaults del buscador general. El foreach que corre estos seeders es posterior a
                create_user(), así que el dueño ya existe cuando este llega.
            */
            'GlobalSearchDefaultsSeeder',

            /*
                "Diseño predeterminado" de Vender (misión diseno-vender-configurable, 28/9/2026).
                Itera los dueños (owner_id null), así que tiene que correr después de
                create_user(): este foreach ya lo es.
            */
            'VenderLayoutSeeder',

            /*
                "Diseño ágil" de Vender (misión vender-secciones-personalizables, 22/11/2026): se
                siembra sin uso, después del predeterminado. Mismo motivo: itera los dueños.
            */
            'VenderLayoutAgilSeeder',

            /*
                Diseños de etiquetas de góndola (misión disenos-etiquetas-gondola, 29/9/2026): uno
                por lista de precios, o uno genérico. Tiene que correr después de create_user() y
                de crear_price_types(), y este foreach ya va después de los dos.
            */
            'ArticleTicketDesignSeeder',

            /*
                Respaldo idempotente: para cuando las 4 extensiones de IA (agregadas en
                base_extencions()) ya esten enganchadas al usuario por el sync de mas arriba.
                Si ya estan, las salta (ver su propio PHPDoc). Mismo fix que ya tiene
                DemoSetupHelper.
            */
            'ExtencionesIaUserSeeder',
        ];
    }

    /**
     * Aplica seeders y extensiones según el tipo de negocio.
     *
     * @param array<string, mixed> $data
     * @param string[]             $extencions Referencia: se mutan extensiones a aplicar
     * @param string[]             $seeders    Referencia: se mutan seeders a correr
     */
    private static function apply_business_type_rules(array $data, array &$extencions, array &$seeders)
    {
        $type = $data['business_type'] ?? null;

        if ($type === 'ropa') {
            $seeders[] = 'ArticleVariantSeeder';
            $extencions[] = 'article_variants';
        }

        if ($type === 'ferreteria') {
            $extencions[] = 'unidades_individuales_en_articulos';
        }
    }

    /**
     * Aplica extensiones y seeders adicionales según los flags del formulario.
     *
     * @param array<string, mixed> $data
     * @param string[]             $extencions Referencia
     * @param string[]             $seeders    Referencia
     */
    private static function apply_flag_rules(array $data, array &$extencions, array &$seeders)
    {
        if (!empty($data['produccion'])) {
            $extencions[] = 'production';
            $extencions[] = 'production.production_movement';
        }
        if (!empty($data['codigos_de_barra_por_defecto'])) {
            $extencions[] = 'codigos_de_barra_por_defecto';
        }
        if (!empty($data['ventas_con_fecha_de_entrega'])) {
            $extencions[] = 'ventas_con_fecha_de_entrega';
        }
        if (!empty($data['use_deposits'])) {
            $extencions[] = 'deposit_movements';
        }

        /*
            Listas de precios (misión prueba-listas-siempre, 3/11/2026): todo negocio trabaja con
            listas, así que las tres extensiones que acompañaban a `use_price_lists` van SIEMPRE.
            `articulo_margen_de_ganancia_segun_lista_de_precios` es la marca vieja de "usa listas"
            (la SPA ya no la lee: mira el flag y la cantidad de listas), y las dos de Vender son las
            que dejan cambiar la lista del comprobante y la de cada renglón.
        */
        $extencions[] = 'articulo_margen_de_ganancia_segun_lista_de_precios';
        $extencions[] = 'cambiar_price_type_en_vender';
        $extencions[] = 'cambiar_price_type_en_vender_item_por_item';

        // Costos en dolares: habilita marcar el costo de un articulo en dolares y cotizarlo al precio de venta.
        if (!empty($data['costos_en_dolares'])) {
            $extencions[] = 'costo_en_dolares';
        }
        // Ventas en dolares (misión venta-en-dolares, 14/12/2026): YA NO asigna la extensión. «Vendo en dólares» es
        // la columna users.vende_en_dolares, que create_user() escribe según la casilla del formulario; la extensión
        // sólo marca el motor legado de precios por moneda y un negocio nuevo no lo necesita.

        // budgets y cajas siempre activados en producción (comportamiento del controller original)
        $extencions[] = 'budgets';
        $extencions[] = 'cajas';
        $extencions[] = 'imagenes';

        if (!empty($data['consultora_de_precios'])) {
            $extencions[] = 'consultora_de_precios';
        }
    }

    /**
     * Crea la OnlineConfiguration por defecto para la tienda online del sistema.
     * Usa las redes sociales reales cargadas en el formulario (facebook/instagram, grupo 109);
     * si el cliente no las cargó, quedan como string vacío (defensivo, no rompe).
     *
     * @param array<string, mixed> $data
     */
    private static function tienda(array $data)
    {
        // Redes reales del formulario (grupo 109); si no se cargaron, quedan vacias.
        $facebook  = trim((string) (isset($data['facebook']) ? $data['facebook'] : ''));
        $instagram = trim((string) (isset($data['instagram']) ? $data['instagram'] : ''));

        $online_configuration = [
            'online_price_type_id'      => 3,
            // Pedido de Lucas (27/8/2026): la tienda nace con la plantilla ComercioCity, no con
            // Moderno. Ver `online_template_id_comerciocity()`.
            'online_template_id'        => self::online_template_id_comerciocity(),
            'register_to_buy'           => 1,
            'scroll_infinito_en_home'   => 1,
            // 🔴 NO VOLVER A PONER UNA URL FIJA ACA. Hasta el 16/10/2026 esta linea escribia
            // `http://empresa.local:8000/storage/169705209718205.jpg`, la imagen de la maquina de
            // desarrollo de Lucas, en CADA comercio nuevo. `tienda-spa` usa este valor como foto de
            // todo articulo sin imagen, asi que la tienda de Masquito (cliente 19) mostraba iconos
            // rotos en el buscador, "Imagen no encontrada" en las tarjetas y contenido mixto (http
            // dentro de https: el navegador le sacaba el candado). Nace en NULL a proposito: es un
            // estado que la tienda ya soporta (`articleImage()` devuelve null, `Tarjeta.vue` la
            // documenta como opcional, `SeoContexto` y `Mail/Advise` lo tratan) y el dueño carga la
            // suya despues desde la configuracion de la tienda. Los comercios que ya nacieron con la
            // URL de desarrollo se limpian con `tienda:limpiar-imagen-por-defecto-de-desarrollo`.
            // El test `Tienda/ImagenPorDefectoDeDesarrolloTest` falla si cualquier literal de este
            // archivo vuelve a nombrar un host de desarrollo.
            'default_article_image_url' => null,
            'pausar_tienda_online'      => 0,
            // El gris que apoya las tarjetas blancas de la ficha, como hace Mercado Libre
            // (pedido de Lucas, 17/9/2026). Va aca ademas de en la migracion que pinto a los
            // que ya existian: el default de la columna sigue siendo blanco, asi que sin esta
            // linea cada comercio nuevo volveria a nacer en blanco.
            'background_color'          => '#EDEDED',
            'article_description_font_size' => 16,
            'user_id'                   => config('app.USER_ID'),
            'facebook'                  => $facebook,
            'instagram'                 => $instagram,
            'mensaje_contacto'          => 'Comunicate con nosotros',
        ];

        OnlineConfiguration::create($online_configuration);
    }

    /**
     * Id de la plantilla de diseño "ComercioCity" con la que arranca la tienda online.
     *
     * 🔴 SE RESUELVE POR SLUG Y NO CON UN NUMERO PELADO: `online_templates` se puebla con
     * `OnlineTemplateSeeder`, que esta en `base_seeders()` y corre ANTES que `tienda()` dentro de
     * `run()`, asi que la fila ya existe cuando esto se ejecuta. Atarse a la posicion que ocupa
     * dentro de ese seeder es el acoplamiento que ya hubo que corregir en `DemoSetupHelper` con el
     * criterio de precios de la tienda.
     *
     * Hasta el 27/8/2026 esta clave no se pasaba y la columna caia en su default de migracion, que
     * es `1` = "Moderno". El fallback de abajo es `3`, la posicion que hoy ocupa 'comerciocity' en
     * `OnlineTemplateSeeder`, y cubre una instancia armada por un camino que no lo haya corrido.
     *
     * El slug tiene que ser 'comerciocity' tal cual: `tienda-spa` arma la clase CSS concatenando
     * 'plantilla-' + slug, y contra esa clase estan escritos todos los selectores de la plantilla.
     *
     * @return int
     */
    private static function online_template_id_comerciocity()
    {
        $id = OnlineTemplate::where('slug', 'comerciocity')->value('id');

        return is_null($id) ? 3 : (int) $id;
    }

    /**
     * Nombre de la sucursal que se crea sola cuando el formulario no trae sucursales (D9 de la misión
     * sucursal-siempre, elegido por Lucas el 23/10/2026: es lo que va a leer el dueño el día que cree
     * la segunda, "Principal" y "Centro").
     */
    const NOMBRE_SUCURSAL_PRINCIPAL = 'Principal';

    /**
     * Las sucursales del sistema nuevo (misión sucursal-siempre, 23/10/2026, D10 y D8).
     *
     *  - Con `use_deposits`: las de `address_1..3`, como siempre (crear_depositos()).
     *  - Sin `use_deposits`, o con `use_deposits` y ningún nombre cargado: una sola, "Principal".
     *  - La primera queda marcada como PRINCIPAL (`default_address = 1`, D2).
     *  - A la principal se le precarga el domicilio (`street_number`, "Domicilio" en el ABM) con
     *    `address_company` del payload, si viene no vacío (D8: se copia UNA vez; después la dirección
     *    de la empresa y la de la sucursal viven cada una su vida).
     *  - `users.address_company` del dueño se guarda desde el payload (hasta acá se descartaba aunque
     *    el admin lo manda). El camino de leads del admin no lo manda: se tolera que falte.
     *  - `users.address_id` del dueño apunta a la principal (Vender la toma sin preguntar).
     *
     * El contrato admin → empresa no cambia: son claves que el admin ya manda.
     *
     * @param array<string, mixed> $data
     * @param User $user Dueño recién creado.
     * @return void
     */
    private static function crear_sucursales(array $data, $user)
    {
        $address_company = isset($data['address_company']) && is_scalar($data['address_company'])
            ? trim((string) $data['address_company'])
            : '';

        $creadas = [];

        if (!empty($data['use_deposits'])) {
            $creadas = self::crear_depositos($data);
        }

        if (count($creadas) === 0) {
            Log::info('UserSetupHelper: el sistema nace con una sola sucursal, '.self::NOMBRE_SUCURSAL_PRINCIPAL);

            $creadas[] = Address::create([
                'street'  => self::NOMBRE_SUCURSAL_PRINCIPAL,
                'user_id' => $user->id,
            ]);
        }

        $principal = $creadas[0];

        $principal->default_address = 1;

        if ($address_company !== '') {
            $principal->street_number = $address_company;
        }

        $principal->save();

        if ($address_company !== '') {
            $user->address_company = $address_company;
        }

        $user->address_id = $principal->id;
        $user->save();
    }

    /**
     * Persiste hasta 3 direcciones de sucursal a partir de los campos address_1..3.
     *
     * @param array<string, mixed> $data
     * @return Address[] Las creadas, en orden.
     */
    private static function crear_depositos(array $data)
    {
        $creadas = [];

        for ($i = 1; $i <= 3; $i++) {
            $address = $data['address_'.$i] ?? null;
            if (!empty($address)) {
                Log::info('UserSetupHelper: creando address '.$address);
                $creadas[] = Address::create([
                    'street'  => $address,
                    'user_id' => config('app.USER_ID'),
                ]);
            }
        }

        return $creadas;
    }

    /**
     * Persiste hasta 3 listas de precios usando el margen de ganancia real cargado por el cliente.
     * Preferir price_lists_detail (nombre + margen, formulario nuevo); si no viene, caer a
     * price_type_1..3 (solo nombres, formulario/cliente viejo) con margen null.
     *
     * Misión prueba-listas-siempre (3/11/2026): si el formulario NO trae ninguna lista, nace la lista
     * «Precio final» (`PriceTypeHelper::crear_lista_precio_final()`): es el precio del artículo de
     * siempre, espejado en una lista, para que todo negocio trabaje con listas sin que cambie nada
     * de lo que ve. Con listas en el formulario se crean esas, como siempre, y no la «Precio final».
     *
     * @param array<string, mixed> $data
     */
    private static function crear_price_types(array $data)
    {
        // Las listas del formulario valen solo con `use_price_lists` (como siempre): sin la tilde, o
        // con la tilde pero sin nombres cargados, nace la «Precio final».
        if (empty($data['use_price_lists']) || !self::el_formulario_trae_listas($data)) {
            Log::info('UserSetupHelper: el formulario no trae listas; se crea la lista «'.PriceTypeHelper::NOMBRE_PRECIO_FINAL.'»');
            PriceTypeHelper::crear_lista_precio_final((int) config('app.USER_ID'));
            return;
        }

        // Importamos PriceType aquí para no cargarlo si no se usa
        $priceTypeClass = '\App\Models\PriceType';

        // Filas a crear: cada una con 'name' y 'margin' (margin puede ser null).
        $rows = array();
        if (isset($data['price_lists_detail']) && is_array($data['price_lists_detail'])) {
            foreach ($data['price_lists_detail'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $name = trim((string) (isset($row['name']) ? $row['name'] : ''));
                if ($name === '') {
                    continue;
                }
                // Margen por defecto de la lista: si el cliente lo dejo vacio, queda null (lo carga por articulo).
                $margin = (isset($row['margin']) && $row['margin'] !== '' && $row['margin'] !== null) ? (float) $row['margin'] : null;
                $rows[] = array('name' => $name, 'margin' => $margin);
            }
        } else {
            // Compatibilidad hacia atras: cliente viejo solo manda los nombres, sin margen.
            for ($i = 1; $i <= 3; $i++) {
                $name = isset($data['price_type_' . $i]) ? trim((string) $data['price_type_' . $i]) : '';
                if ($name !== '') {
                    $rows[] = array('name' => $name, 'margin' => null);
                }
            }
        }

        // Crear hasta 3 listas con el nombre y el margen por defecto cargados.
        $index = 1;
        foreach ($rows as $row) {
            if ($index > 3) {
                break;
            }
            Log::info('UserSetupHelper: creando lista de precios ' . $row['name']);
            $priceTypeClass::create([
                'num'                => $index,
                'name'               => $row['name'],
                'percentage'         => $row['margin'],
                'position'           => $index,
                'ocultar_al_publico' => 0,
                'user_id'            => config('app.USER_ID'),
            ]);
            $index++;
        }
    }

    /**
     * ¿El formulario trae al menos una lista con nombre? (`price_lists_detail` del formulario nuevo
     * o `price_type_1..3` del viejo). Misma lectura que crear_price_types(), para decidir si en vez
     * de esas nace la «Precio final».
     *
     * @param array<string, mixed> $data
     * @return bool
     */
    private static function el_formulario_trae_listas(array $data)
    {
        if (isset($data['price_lists_detail']) && is_array($data['price_lists_detail'])) {
            foreach ($data['price_lists_detail'] as $row) {
                if (is_array($row) && trim((string) (isset($row['name']) ? $row['name'] : '')) !== '') {
                    return true;
                }
            }
        }

        for ($i = 1; $i <= 3; $i++) {
            if (isset($data['price_type_'.$i]) && trim((string) $data['price_type_'.$i]) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Crea un current_acount_payment_method_discount por cada fila de payment_discounts del formulario.
     * Engancha cada descuento al CurrentAcountPaymentMethod del owner cuyo nombre coincide con el metodo
     * (case e insensible a tildes). Signo: descuento => porcentaje positivo, recargo => negativo.
     * Defensivo: filas vacias o sin metodo resoluble se saltean sin romper.
     *
     * @param array<string, mixed> $data
     * @param int                  $owner_id
     */
    private static function crear_current_acount_payment_method_discounts(array $data, $owner_id)
    {
        // Filas del formulario; si no hay nada, no hacemos nada.
        $rows = isset($data['payment_discounts']) && is_array($data['payment_discounts']) ? $data['payment_discounts'] : array();
        if (empty($rows)) {
            return;
        }

        // Mapa key del select -> nombre sembrado en empresa (CurrentAcountPaymentMethodSeeder).
        $key_to_name = array(
            'efectivo'      => 'Efectivo',
            'debito'        => 'Debito',
            'credito'       => 'Credito',
            'transferencia' => 'Transferencia',
            'cheque'        => 'Cheque',
            'mercado_pago'  => 'Mercado Pago',
        );

        // Metodos de pago de la instancia (tabla no multi-tenant: sin columna user_id), indexados por nombre normalizado (para match tolerante).
        $methods_by_norm = array();
        $methodClass = '\App\Models\CurrentAcountPaymentMethod';
        foreach ($methodClass::get() as $method) {
            $methods_by_norm[self::normalize_payment_text((string) $method->name)] = $method;
        }

        // Modelo del descuento/recargo por metodo de pago.
        $discountClass = '\App\Models\CurrentAcountPaymentMethodDiscount';

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            // Metodo: puede venir como key del select o como texto libre (cliente viejo).
            $raw_method = trim((string) (isset($row['method']) ? $row['method'] : ''));
            if ($raw_method === '') {
                continue;
            }

            // Resolver el nombre candidato: si es una key conocida, usar su nombre; si no, el texto tal cual.
            $norm_method = self::normalize_payment_text($raw_method);
            $candidate_name = isset($key_to_name[$norm_method]) ? $key_to_name[$norm_method] : $raw_method;
            $candidate_norm = self::normalize_payment_text($candidate_name);

            // Buscar el metodo del owner por nombre normalizado; si no existe, saltear (se completa desde empresa).
            if (!isset($methods_by_norm[$candidate_norm])) {
                Log::info('UserSetupHelper: metodo de pago no encontrado para descuento, se saltea: ' . $raw_method);
                continue;
            }
            $method = $methods_by_norm[$candidate_norm];

            // Porcentaje: numerico; sin valor util, saltear.
            $percentage = isset($row['percentage']) ? (float) $row['percentage'] : 0.0;
            if ($percentage == 0.0) {
                continue;
            }

            // Signo: recargo negativo, descuento (o cualquier otro) positivo.
            $type = trim((string) (isset($row['type']) ? $row['type'] : ''));
            $signed = ($type === 'recargo') ? -abs($percentage) : abs($percentage);

            $discountClass::create(array(
                'current_acount_payment_method_id' => $method->id,
                'discount_percentage'              => $signed,
                'user_id'                          => $owner_id,
            ));
        }
    }

    /**
     * Normaliza un texto de metodo de pago para comparar sin tildes ni mayusculas.
     *
     * @param string $text
     * @return string
     */
    private static function normalize_payment_text($text)
    {
        // Pasar a minusculas (multibyte) y reemplazar vocales acentuadas por su version simple.
        $lower = mb_strtolower(trim($text), 'UTF-8');
        $from  = array('á', 'é', 'í', 'ó', 'ú', 'ü', 'ñ');
        $to    = array('a', 'e', 'i', 'o', 'u', 'u', 'n');
        return str_replace($from, $to, $lower);
    }
}
