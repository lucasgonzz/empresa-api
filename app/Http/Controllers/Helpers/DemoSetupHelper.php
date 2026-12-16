<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\DemoIngresoTokenHelper;
use App\Http\Controllers\Helpers\DemoTrackingConfigHelper;
use App\Http\Controllers\Helpers\EsquemaDemoSnapshotHelper;
use App\Http\Controllers\Helpers\PdfColumnProfileWhatsappDefaultHelper;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\SemillaRegistroHelper;
use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Http\Controllers\Helpers\ZipnovaCredentialsHelper;
use App\Http\Controllers\ZipnovaIntegracionController;
use App\Models\Address;
use App\Models\AfipInformation;
use App\Models\Article;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\OnlineConfiguration;
use App\Models\OnlinePriceType;
use App\Models\OnlineTemplate;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodType;
use App\Models\Platform;
use App\Models\PlatformConnector;
use App\Models\PriceType;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Services\DemoEventoEmitter;
use App\Services\DemoIndustriaService;
use App\Services\DemoIndustriaAssets;
use App\Services\ImageSearch\ImageSearchProviderFactory;
use App\Services\MercadoPago\MercadoPagoOAuthService;
use App\Services\Zipnova\ZipnovaClient;
use App\Services\Zipnova\ZipnovaConexionException;
use App\Services\Zipnova\ZipnovaConexionService;
use App\Services\Zipnova\ZipnovaException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Helper que concentra la lógica de "configurar un sistema para una demo":
 * crear el User, asignar extensiones según los flags del formulario y correr
 * todos los seeders iniciales.
 *
 * Se extrajo desde DemoSetupController::setup para poder reutilizarla desde
 * el nuevo endpoint admin-sync/demo-setup (llamado por admin-api al dar de
 * alta un Lead) sin duplicar lógica.
 *
 * Nota: este helper ejecuta `migrate:fresh`, por lo tanto vacía toda la base
 * del sistema destino. Solo debe correrse en sistemas recién instalados o
 * dedicados a demos — y desde el 10/10/2026 eso deja de ser una recomendación: fuera de una
 * instancia de demo se niega a vaciar una base con datos (ver `es_instancia_de_demo()`).
 */
class DemoSetupHelper
{
    /**
     * Key historica de Google Custom Search de demos. Queda como respaldo para
     * cuando admin-api no manda 'google_custom_search_api_key' en el payload
     * (llamada directa al endpoint, instalación vieja, o setting todavía sin cargar
     * en admin-spa).
     *
     * TODO (grupo 220, prompt 02): este literal debería pasar a
     * config('services.google_search.api_key') como el resto de los fallbacks de Google
     * Custom Search, pero este archivo lo toca el grupo 218 — no se resuelve acá para no
     * pisarse con esa otra tarea.
     */
    private const GOOGLE_API_KEY_FALLBACK = 'AIzaSyCgzE6haVi8uZnenfAvYJO5hn7m7Cl09Gw';

    /**
     * Si esta instalación es una instancia de demo (o un entorno de desarrollo), o sea una base que
     * se puede vaciar y volver a sembrar sin preguntar.
     *
     * El marcador es `FOR_USER=demo` en el `.env`, el mismo que ya exigen `semilla:datos`
     * (`SembrarDatosDePrueba::handle()`) y `DatabaseSeeder::local_y_demo()` para sembrar datos de
     * ejemplo: una demo de producción tiene `APP_ENV=production` (lo escribe `EnvTemplateSeeder`
     * de admin-api), así que sin ese marcador ya no recibiría su año de operaciones.
     *
     * `local` y `testing` cuentan como demo por la misma razón que en la semilla: son bases de
     * desarrollo. Se lee `config()` y NUNCA `env()`: con `config:cache` activo, `env()` fuera de
     * `config/` devuelve null.
     *
     * @return bool
     */
    public static function es_instancia_de_demo()
    {
        // La instancia de demo de producción se marca en su .env.
        if (config('app.FOR_USER') === 'demo') {
            return true;
        }

        /*
         * La instancia de la prueba gratuita (misión prueba-experiencia-empresa, 3/11/2026) nace con los
         * mismos datos de ejemplo que una demo: la semilla, la tienda con criterio de demo y el tope de
         * Serper la tratan igual. Lo que NO comparte con una demo se decide aparte con
         * `es_instancia_de_prueba()`: la guarda del `migrate:fresh` (ver run()), el WhatsApp simulado y el
         * volcado del esquema.
         */
        if (self::es_instancia_de_prueba()) {
            return true;
        }

        // Bases de desarrollo: la máquina de Lucas y la suite.
        return in_array(config('app.env'), ['local', 'testing'], true);
    }

    /**
     * Si esta instalación es una instancia de la PRUEBA GRATUITA: `FOR_USER=prueba` en el `.env`, estricto
     * (lo escribe el script de alta del admin). A diferencia de `es_instancia_de_demo()`, `local` y
     * `testing` NO cuentan: lo que esto decide son excepciones a la demo que la suite no tiene que heredar.
     *
     * @return bool
     */
    public static function es_instancia_de_prueba()
    {
        return config('app.FOR_USER') === PruebaHelper::FOR_USER_PRUEBA;
    }

    /**
     * Si la etapa `migrate_fresh` puede usar el volcado del esquema (`EsquemaDemoSnapshotHelper`):
     * en una instancia de demo y en local, y NUNCA en la suite.
     *
     * 🔴 Por qué no alcanza con `es_instancia_de_demo()`, que acepta `testing` (15/10/2026): los
     * tests del setup protegen la base del slot MOCKEANDO `Artisan::call('migrate:fresh')`, y la
     * restauración no pasa por Artisan. Con un volcado válido en `storage/demo` -- que aparece solo
     * en cuanto alguien corre un demo setup en local en ese worktree -- la suite le vaciaba el
     * fixture a la base de testing. Medido: 82 rojos en `tests/Feature/Semilla` con el mensaje
     * «El marcador desapareció».
     *
     * @return bool
     */
    private static function usar_volcado_del_esquema()
    {
        if (config('app.env') === 'testing') {
            return false;
        }

        return config('app.FOR_USER') === 'demo' || config('app.env') === 'local';
    }

    /**
     * Ejecuta el setup completo de una demo para los datos recibidos.
     *
     * @param array<string, mixed> $data Claves esperadas (las opcionales se asumen falsy):
     *                                   user_name, company_name, business_type (required),
     *                                   use_deposits, use_price_lists, iva_included, cajas,
     *                                   usar_codigos_de_barra, codigos_de_barra_por_defecto,
     *                                   consultora_de_precios, imagenes, produccion,
     *                                   ask_amount_in_vender, redondear_centenas_en_vender,
     *                                   usan_cuentas_corrientes, ventas_con_fecha_de_entrega,
     *                                   address_1..3, price_type_1..3,
     *                                   demo_eventos_token, demo_eventos_url, demo_plan,
     *                                   demo_media_urls (mision 50, las cuatro opcionales),
     *                                   password (string de 8 o más: la contraseña del dueño) y
     *                                   prueba {dias, vence_at, video_url, whatsapp_soporte} (prende
     *                                   el modo prueba y fija users.expired_at; misión
     *                                   prueba-experiencia-empresa, 3/11/2026, las dos opcionales),
     *                                   con_clave_de_admin (bool: lo escribe DemoSetupController
     *                                   leyendo X-Admin-Api-Key; ver la segunda guarda de run()),
     *                                   serper_api_key (opcional, misión serper-en-user-setup),
     *                                   zipnova_api_token + zipnova_api_secret (+ zipnova_account_id
     *                                   opcional) y mercadopago_access_token + mercadopago_public_key
     *                                   (opcionales, misión credenciales-demo-zipnova-mp, 14/10/2026:
     *                                   las credenciales de prueba de las demos, cargadas en el admin;
     *                                   cada par se usa solo si viaja COMPLETO y gana a la conexión
     *                                   restaurada y al .env — ver `conectar_zipnova_desde_payload()`
     *                                   y `conectar_mercado_pago_desde_payload()`)
     *
     * @return User Usuario creado
     *
     * @throws \App\Exceptions\BaseConDatosException Fuera de una instancia de demo, si la base ya
     *                                                tiene datos de negocio. Sale ANTES del
     *                                                `migrate:fresh`.
     */
    public static function run(array $data)
    {
        /**
         * 🔴 GUARDA DE INSTANCIA — PRIMERA SENTENCIA, ANTES DE CUALQUIER `Artisan::call`
         * (misión guarda-demo-setup, 10/10/2026).
         *
         * Las dos puertas a este método (`POST /api/admin-sync/demo-setup` y `POST /demo-setup`)
         * no piden clave ni sesión, y lo primero que hace el método es `migrate:fresh`. Hasta esta
         * fecha, un POST con `{"business_type":"x"}` a la API de CUALQUIER cliente le vaciaba la
         * base de producción — en `u767360347_empresa`, a 51 comercios de una vez. Es el mismo
         * incidente de Panchito (5/10/2026) por la puerta de al lado: el blindaje de ese día cubrió
         * `user-setup` y dejó esta anotada como pendiente.
         *
         * En una instancia de demo nada cambia: rearmarla sobre los datos de la demo anterior es
         * justamente su trabajo. Fuera de una demo se aplica la guarda de `user-setup`: con la base
         * vacía (una instalación de cero) sigue como siempre; con datos de negocio se niega con
         * `BaseConDatosException` sin haber tocado nada.
         *
         * 🔴 Se le pasa un payload VACÍO a propósito, no `$data`: `user-setup` acepta un borrado
         * autorizado (`forzar_borrado_total` + `confirmar_base_de_datos` con el nombre de la base),
         * pero acá las dos puertas son públicas y sin clave, y el nombre de la base se deduce del
         * subdominio: aceptarlo sería dejar el agujero abierto con un paso más. Nadie fuerza un
         * demo-setup sobre un cliente a propósito; una base que hay que rearmar como demo se marca
         * con `FOR_USER=demo`. (Hallazgo del chequeo independiente de la misión.)
         *
         * Va acá y no en los controladores por el mismo motivo que en `UserSetupHelper::run()`:
         * este método es el único punto por el que pasan las dos puertas, y una puerta nueva no
         * puede quedar afuera sin que se note. Hay un test que exige que esta línea esté antes del
         * primer `Artisan::call`.
         */
        if (! self::es_instancia_de_demo()) {
            BorradoTotalDeBaseHelper::exigir_base_sin_datos_o_autorizacion([]);
        }

        /**
         * 🔴 SEGUNDA GUARDA, SOLO PARA LA PRUEBA GRATUITA (misión prueba-experiencia-empresa, 3/11/2026).
         *
         * Una instancia de prueba (`FOR_USER=prueba`) cuenta como demo para la siembra, pero NO se rearma
         * por lead: es la instalación definitiva del negocio, y si contrata se queda con esa base. Dejar
         * la puerta pública de arriba como en una demo sería que cualquier POST a su API le vacíe la base
         * de un cliente. Entonces: con la base VACÍA (el alta) se arma como siempre; con datos, solo si el
         * POST trajo la `X-Admin-Api-Key` de la instancia (`con_clave_de_admin`, que escribe el
         * controlador leyendo el header: NUNCA viene del payload). Sin clave y con datos: 409 sin tocar
         * nada, igual que un cliente real.
         */
        if (self::es_instancia_de_prueba() && empty($data['con_clave_de_admin'])) {
            BorradoTotalDeBaseHelper::exigir_base_sin_datos_o_autorizacion([]);
        }

        // La prueba gratuita (C1): `password` y `prueba` se validan ANTES de vaciar nada, como `demo_industria`.
        // Solo las dos claves, no el payload entero: el resto del payload trae credenciales que no viajan.
        PruebaHelper::validar_payload([
            'password' => $data['password'] ?? null,
            'prueba'   => $data['prueba'] ?? null,
        ]);

        // Se valida ANTES de vaciar nada. Un admin anterior omite el campo y conserva su catálogo.
        $industria = trim((string) ($data['demo_industria'] ?? ''));
        if ($industria !== '' && !DemoIndustriaService::resolver($industria)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'demo_industria' => ['Elegí uno de los rubros disponibles para la demo.'],
            ]);
        }
        // El ZIP histórico excluía public/. Frenar acá preserva la demo anterior si faltan
        // fotos, logo o portadas; después de migrate:fresh ya sería demasiado tarde.
        if ($industria !== '') {
            DemoIndustriaAssets::exigir($industria);
        }
        config(['demo_industria_actual' => $industria !== '' ? $industria : null]);

        /**
         * POR QUE ESTAS DOS LINEAS, ANTES DE QUE ALGUIEN LAS "LIMPIE":
         *
         * Este metodo ARRANCA vaciando la base entera con `migrate:fresh` y despues dispara 52
         * `db:seed` mas `set_company_performances --historico`. Medido el 14/8/2026 contra una
         * base virgen, por CLI: 109 segundos, de los cuales 66 son el migrate:fresh, 31,5 los
         * seeders y 4,5 el set_company_performances. O sea que este metodo se pasa del
         * max_execution_time con el que corre PHP en casi cualquier servidor web -- el default
         * que trae PHP de fabrica son 30 segundos.
         *
         * ⚠️ ESOS 109 SEGUNDOS QUEDARON VIEJOS. Son de ANTES de que la demo pasara a sembrar con
         * `semilla:datos` (mision del 17/8/2026), que ejecuta un ano entero de operaciones
         * -- ~523 ventas -- por el camino real del sistema. Medido el 25/8/2026 contra
         * `empresa_testing_s1`, este metodo de punta a punta con `use_price_lists = false`:
         * **565,7 segundos (9 minutos 26 segundos)**. La medicion anterior de este bloque
         * -- 4 m 15 s en `empresa_testing_s2` -- quedo corta: el numero real es mas del doble.
         *
         * 🔴 Ese numero hay que mirarlo contra el techo del que lo llama: `admin-api` postea acá
         * con un timeout propio de **900 segundos** (`services.client_api.demo_setup_timeout`,
         * que usa `RunDemoSetupService` desde la mision del 25/8/2026).
         *
         * Antes ese techo eran los `CLIENT_API_TIMEOUT` x 20 = 300 segundos genericos, y con
         * 565,7 s de siembra la corrida NO entraba. Lo que pasaba entonces es exactamente la
         * cadena que motivo el candado de `DemoSetupLockHelper`: el admin daba la corrida por
         * muerta a los 300 s y marcaba `demo_setup_status = fallido` aunque la instancia
         * terminara bien de este lado (por el set_time_limit(0) e ignore_user_abort(true) de
         * abajo), la UI volvia a mostrar el boton, y el segundo disparo le vaciaba la base a la
         * primera corrida, que todavia estaba sembrando.
         *
         * Con 900 s de techo y 565,7 s medidos el margen es de ~334 segundos, pero es margen
         * prestado: cualquier cosa que agregue trabajo a la siembra se lo come, y pasa a ser un
         * problema de timeout del lado del admin, no una molestia de tiempo local. Volver a
         * medir cada vez que se toque `semilla:datos`.
         *
         * - set_time_limit(0): levanta el techo de PHP, y SOLO el de PHP: no toca el
         *   request_terminate_timeout de FPM ni el read timeout del proxy que haya adelante.
         *   Mismo patron que ya usa este repo en Exports, Imports y PDFs. Va en el helper y no en
         *   el controller para que cubra los DOS puntos de entrada, el de AdminSync y el legacy
         *   de /demo/setup. Comprobado el mismo dia con un control A/B contra `php -S` forzando
         *   max_execution_time=60: sin esta linea el POST muere con "Maximum execution time of 60
         *   seconds exceeded" a los 61,66 s; con ella devuelve 200 a los 64,23 s. Ese 60 es un
         *   valor impuesto para que el control sea reproducible -- la maquina donde se midio
         *   declara 120 en su php.ini --, asi que el numero no es el techo de ningun servidor en
         *   particular: lo que prueba el control es que sin la linea el techo mata al request y
         *   con la linea deja de existir.
         *
         * - ignore_user_abort(true): si el cliente HTTP corta antes (timeout de admin-api, red),
         *   el setup tiene que terminar IGUAL. Cortarlo a mitad no deja la instancia "como
         *   estaba": la deja con la base vaciada o a medio sembrar, porque lo primero que se
         *   ejecuta es el migrate:fresh. Una instancia armada de la que el admin no se entero se
         *   arregla re-consultando; una instancia con la base vacia no se arregla sola.
         */
        set_time_limit(0);
        ignore_user_abort(true);

        /**
         * Cronómetro por etapa (misión demo-seguimiento-y-setup-rapido, 9/9/2026). Hasta esa
         * fecha la única forma de saber dónde se iba el tiempo de un setup en producción era
         * arqueología de timestamps (users.created_at, articles.created_at, el POST en el access
         * log de nginx). Lo que se mide acá se loguea al final y viaja en `datos` del evento
         * `demo.setup.completado`, así el admin sabe cuánto tardó cada instancia sin SSH.
         */
        $t_inicio = microtime(true);
        $t_etapa = $t_inicio;
        $etapas = [];

        // La conexión de Mercado Pago del dueño se fotografía ANTES del migrate:fresh, que la
        // borra junto con todo lo demás. Se restaura al final (ver `restaurar_mercado_pago()`).
        $foto_mercado_pago = self::foto_de_mercado_pago(config('app.USER_ID'));

        // Mismo mecanismo para Zipnova (misión demo-integraciones-zipnova-mp, 16/9/2026): sin
        // esto, la conexión de envíos desaparece en el primer rearmado después de conectarla,
        // igual que le pasaba a Mercado Pago hasta el 5/9.
        $foto_zipnova = self::foto_de_zipnova(config('app.USER_ID'));

        /**
         * La base se resetea acá, y es obligatorio dejarla limpia antes de los seeders.
         *
         * Hay dos caminos para el MISMO resultado, y el rápido se intenta primero (misión M9 del
         * programa «embudo comercial», 13/10/2026):
         *
         * 1. **Restaurar el volcado del esquema** de esta versión (`EsquemaDemoSnapshotHelper`):
         *    las tablas migradas, la tabla `migrations` con las mismas filas que dejaría
         *    `migrate:fresh` y las pocas filas de catálogo que insertan las propias migraciones
         *    (plataformas, estados de Mercado Libre, plantilla online). Es un puñado de
         *    `CREATE TABLE` en vez de ~880 transformaciones encadenadas.
         * 2. **`migrate:fresh`**, el camino de siempre, cuando no hay volcado para esta versión o
         *    cuando la restauración no pasa su propia verificación.
         *
         * El respaldo NO es decorativo y no se puede sacar: `restaurar()` devuelve `false` ante
         * cualquier duda (no hay archivo, cabecera inválida, cuenta de migraciones distinta, SQL que
         * falla, `migrations` que no quedó idéntica) y puede dejar la base a medio restaurar. Lo
         * único que repara eso es el `migrate:fresh` de abajo, que arranca tirando todas las tablas.
         * O sea: el camino lento es también la reparación del rápido.
         *
         * Y después del `migrate:fresh` se deja el volcado escrito para la próxima corrida: así el
         * mecanismo se ceba solo y no depende de que el pipeline de release empaquete un archivo.
         * Esa escritura va en try/catch porque es una OPTIMIZACIÓN de la próxima corrida, no un paso
         * de ésta -- un `storage/` sin permiso de escritura no puede hacer fallar el setup del lead
         * que está esperando.
         *
         * La etapa se sigue llamando `migrate_fresh` en el cronómetro, con ese nombre: es lo que
         * viaja al admin en el evento `demo.setup.completado` desde el 9/9/2026, y renombrarla
         * dejaría una etapa vacía del otro lado. Qué camino se usó se informa aparte, en
         * `esquema_restaurado` al lado de `etapas` y NO adentro: `etapas` es un mapa de
         * `nombre => segundos` y meterle un booleano rompe a cualquiera que lo sume o lo grafique.
         * `DemoEventosController` del admin guarda `datos` entero sin leer clave por clave y lo
         * valida con `nullable|array|max:50` elementos (hoy serían cuatro), así que una clave más es
         * compatible en las dos direcciones.
         *
         * 🔴 Y TODO ESTO SOLO EN UNA INSTANCIA DE DEMO (o en local; nunca en la suite, ver
         * `usar_volcado_del_esquema()`). Este método corre
         * TAMBIÉN cuando se instala el sistema de un cliente real, sobre su base recién creada: ahí
         * el camino sigue siendo `migrate:fresh` pelado, como siempre. No es que el volcado no
         * funcionaría -- es que no hay ninguna razón para dejarle a un negocio un archivo de 380 KB
         * con su esquema en `storage/`, ni para meter una pieza nueva en el camino que instala los
         * 40 clientes a cambio de ahorrar medio minuto UNA vez en la vida de esa instalación. Las
         * demos se rearman por cada lead; un cliente se instala una sola vez.
         */
        $restauracion = ['ok' => false, 'motivo' => 'no es una instancia de demo'];

        if (self::usar_volcado_del_esquema()) {
            $restauracion = EsquemaDemoSnapshotHelper::restaurar();
        }

        if (! $restauracion['ok']) {
            Artisan::call('migrate:fresh', ['--force' => true]);

            if (self::usar_volcado_del_esquema()) {
                try {
                    EsquemaDemoSnapshotHelper::generar();
                } catch (\Throwable $e) {
                    Log::warning(
                        'DemoSetupHelper: no se pudo dejar el volcado del esquema para la próxima '
                            . 'corrida: ' . $e->getMessage()
                    );
                }
            }
        }

        $etapas['migrate_fresh'] = self::cronometrar($t_etapa);
        $esquema_restaurado = $restauracion['ok'];

        // Crear el usuario "dueño" del sistema con datos mayormente de demo
        $user = self::create_demo_user($data);

        /**
         * Seeders y modelos auxiliares usan config('app.USER_ID'); debe coincidir con el owner creado.
         */
        config(['app.USER_ID' => $user->id]);

        /**
         * Y ADEMAS semilla.user_id, que NO es lo mismo aunque lo parezca.
         *
         * `config/semilla.php:38` lo resuelve como `env('SEMILLA_USER_ID', env('USER_ID'))`, o sea
         * que sale del `.env` de la instancia y se congela cuando se carga la configuracion --
         * mucho antes de que este metodo exista un User. `create_demo_user()` no lo toca.
         *
         * El seeder que esta demo usaba antes (ReportesMesSeeder) leia config('app.USER_ID'), asi
         * que con la linea de arriba alcanzaba. El que lo reemplazo, no: `semilla:datos` hace
         * `$this->user_id = config('semilla.user_id')` en la PRIMERA parte de su handle()
         * (SembrarDatosDePrueba.php:235, en runtime y no en el constructor -- por eso pisar la
         * config aca sirve), y de ahi salen todas sus consultas.
         *
         * Sin esta linea, en una instancia cuyo `.env` no tenga `USER_ID`, o lo tenga con un id
         * distinto al que devolvio `create_demo_user()`, `semilla:datos` busca el catalogo del
         * usuario equivocado y muere: `cargar_catalogo()` tira "no hay ningun Client para el
         * usuario X", o `SemillaHelper::asegurar_semilla_user_id_coincide_con_app_user_id()` tira
         * en la primera venta porque los dos ids no coinciden.
         *
         * Y esa excepcion NO se la traga nadie: `Illuminate\Console\Application` corre con
         * `setCatchExceptions(false)`, asi que `Artisan::call('semilla:datos')` la propaga y
         * revienta este metodo DESPUES del `migrate:fresh` de arriba y ANTES de
         * `set_company_performances`, `tienda()` y `DemoIngresoTokenHelper::guardar()`. La
         * instancia queda con la base vaciada y a medio sembrar, que es el peor final posible
         * para este helper.
         */
        config(['semilla.user_id' => $user->id]);

        // Puntos de venta de AFIP (RRII + Monotributo) asociados al user
        self::puntos_de_venta_afip($user);

        /*
         * Prueba gratuita (C1, misión prueba-experiencia-empresa, 3/11/2026): con el objeto `prueba` se
         * guarda su configuración (video, WhatsApp de soporte, días) y se fija `users.expired_at`. Va acá,
         * con el dueño recién creado y las tablas recién migradas. Sin `prueba`, es la demo de siempre.
         */
        if (isset($data['prueba']) && is_array($data['prueba'])) {
            // Solo en esta alta con dueño recién creado se completa el recorrido que Admin puede omitir.
            PruebaHelper::activar_desde_payload($user, $data['prueba'], true);
        }

        // Extensiones y seeders se arman dinámicamente según los flags del form
        $extencions = self::base_extencions();
        $seeders = self::base_seeders();

        self::apply_business_type_rules($data, $extencions, $seeders);
        self::apply_flag_rules($data, $extencions, $seeders);

        if (self::es_setup_de_prueba($data)) {
            $extencions[] = self::EXTENCION_SOPORTE_DE_LA_PRUEBA;
        }

        // El ExtencionSeeder debe correr antes del sync para que existan los registros
        Artisan::call('db:seed', ['--class' => 'ExtencionSeeder', '--force' => true]);

        /*
            Misión agentes-ia-extension-unica (22/10/2026): 'agentes_ia' NO esta en ExtencionSeeder --
            vive solo en su seeder (idempotente), que ademas marca en desuso las seis extensiones de
            IA que reemplaza (asistente_ia, escaneo_factura_compra, whatsapp_ia, sugerencias_* y
            whatsapp). Sin esta linea, el whereIn('slug', $extencions) de mas abajo no encuentra la
            fila y el sync() la omite en silencio, aunque 'agentes_ia' este en base_extencions().
            Reemplaza a las llamadas a ExtencionEmpresaWhatsappSeeder, ExtencionEmpresaWhatsappIaSeeder
            y ExtencionEscaneoFacturaCompraSeeder que habia aca.
        */
        Artisan::call('db:seed', ['--class' => 'ExtencionAgentesIaSeeder', '--force' => true]);

        // Vinculamos las extensiones elegidas al usuario
        $extModels = ExtencionEmpresa::whereIn('slug', $extencions)->get();
        $user->extencions()->sync($extModels->pluck('id'));

        // M1 (misión prueba-listas-siempre, 3/11/2026): todo negocio trabaja con listas; el flag va
        // siempre (create_demo_user() ya lo deja en 1; acá queda explícito por si el seeder lo pisa).
        $user->listas_de_precio = 1;
        $user->save();

        // Sucursales y listas de precios dependen de inputs del formulario
        if (!empty($data['use_deposits'])) {
            self::crear_depositos($data);
        }

        // M1: las listas del formulario, o «Precio final» si no viene ninguna (ver crear_price_types()).
        self::crear_price_types($data);

        // Seeders específicos de producción van DESPUÉS de las extensiones
        if (!empty($data['produccion'])) {
            $seeders[] = 'RecipeArticleSeeder';
            $seeders[] = 'RecipeSeeder';
        }

        $etapas['usuario_y_extensiones'] = self::cronometrar($t_etapa);

        /*
         * Marca de lo sembrado (misión prueba-experiencia-empresa, 3/11/2026): desde acá hasta después de
         * la trazabilidad del clip, todo id nuevo de las tablas de negocio queda registrado en
         * `semilla_registros` (ver SemillaRegistroHelper). Es lo que permite borrar los datos de ejemplo al
         * primer import de la prueba sin tocar lo que el negocio cargó después. `semilla:datos`, que corre
         * adentro de este tramo, ve el lote abierto y no abre otro.
         */
        SemillaRegistroHelper::abrir_lote($user->id, 'demo-setup');

        // Los seeders no reciben el payload: así sabe SaleTaxSeeder que está armando una prueba.
        self::$armando_prueba = self::es_setup_de_prueba($data);

        foreach ($seeders as $seeder) {
            Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
        }

        /*
         * Misión sucursal-siempre (23/10/2026, D2): la demo siempre tiene sucursales (las del
         * formulario con use_deposits, o las cuatro de AddressSeeder), y tiene que quedar con UNA sola
         * principal, como cualquier comercio.
         */
        \App\Models\Address::asegurar_principal($user->id);

        self::assign_pdf_whatsapp_defaults_for_owner($user->id);

        self::set_default_sale_factura_print_option($user);

        $etapas['seeders_base'] = self::cronometrar($t_etapa);

        // Reportes pre-calculados que usa el dashboard de ventas
        // Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\sales\\SaleReporteSeeder', '--force' => true]);
        // Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\sales\\SaleReporteArticuloSeeder', '--force' => true]);
        /**
         * D1 (mision seeders-demo-datos-completos, 17/8/2026): la demo deja de sembrar con
         * ReportesMesSeeder y pasa a llamar al MISMO comando que usa local, semilla:datos.
         * Antes la demo de producción y una corrida local quedaban con datos distintos; ahora
         * las dos dejan exactamente la misma aritmética (la cadencia por mes, aperturas
         * diarias, planilla de control), y lo que Lucas ve en una demo es lo mismo que se
         * verifica en local. Sin '--reset': la base recién vino del migrate:fresh de arriba,
         * así que no hay nada previo que limpiar.
         *
         * Cuántos meses siembra lo decide `config('semilla.meses_atras')`: 3 desde el 9/9/2026
         * (eran 12, ~523 ventas). El porqué, con la medición, está en config/semilla.php. No se
         * pasa `--meses` acá a propósito: la demo y una corrida local tienen que seguir sembrando
         * lo mismo, y eso se sostiene teniendo UN solo lugar que lo decida.
         *
         * No se envuelve en try/catch ni se propaga ninguna falla, A PROPÓSITO: en una
         * instancia de CLIENTE REAL -- que corre este mismo helper al instalarse -- ni
         * config('app.env') es 'local' ni config('app.FOR_USER') es 'demo', así que la guarda
         * de entorno de semilla:datos sale con código 1 sin sembrar nada. Eso es lo CORRECTO
         * (el cliente no tiene por qué recibir datos de ejemplo), no una falla que haya que
         * propagar.
         *
         * El código de salida SÍ se guarda desde la misión 63, y no como manejo de error: es el
         * único dato que distingue "acá se sembró" (0) de "acá no, porque es un cliente real" (1),
         * y de eso depende quién calcula la performance histórica más abajo.
         */
        /**
         * Con un buffer PROPIO, y no `Artisan::output()` despues: la semilla llama por adentro a
         * `Artisan::call('tracking:agregar-buyers')` once veces (ActividadTiendaHelper), y cada
         * llamada por la fachada reemplaza el "ultimo output" del kernel de consola, asi que
         * `Artisan::output()` devolvia la salida del ultimo rollup y no la de la semilla. Medido
         * el 9/9/2026: el evento salio sin `semilla_detalle` aunque la linea se imprimia.
         */
        $salida_semilla = new BufferedOutput();
        $semilla_sembro = Artisan::call('semilla:datos', [], $salida_semilla) === 0;

        $etapas['semilla_datos'] = self::cronometrar($t_etapa);

        /**
         * El desglose por fase de `semilla:datos` sale de su propia consola, no del log: en las
         * instancias el canal `stack` escribe desde WARNING (config/logging.php), asi que un
         * `Log::info` del comando no queda en ningun lado. La ultima linea de su salida es
         * `Listo. Tiempos por fase (segundos): {json}` y se copia tal cual al evento.
         */
        if ($semilla_sembro && preg_match('/Tiempos por fase \(segundos\): (\{.*\})/', (string) $salida_semilla->fetch(), $coincidencia)) {
            $detalle = json_decode($coincidencia[1], true);

            if (is_array($detalle)) {
                $etapas['semilla_detalle'] = $detalle;
            }
        }

        /**
         * 🔴 VA ACÁ, DESPUÉS DE `semilla:datos`, Y NO ANTES (misión 63, siembra-local-igual-a-demo).
         *
         * Este Client es el del propio lead (su nombre y su mail salen del formulario), así que es
         * una diferencia legítima entre una demo y una corrida local: local no tiene formulario y
         * nunca lo va a tener. Lo que NO era legítimo es que se creara ANTES de la siembra.
         *
         * `SembrarDatosDePrueba::cargar_catalogo()` levanta
         * `Client::where('user_id', ...)->orderBy('num')->get()` y sobre ESA lista rotan
         * `PERFIL_DE_PAGO` (qué fracción de su deuda paga cada cliente) y `cliente_rotativo()`.
         * Este Client se crea sin `num`, o sea `num = NULL`, y en MySQL los NULL ordenan PRIMERO
         * en un ORDER BY ascendente: entraba en la posición 0 y corría un lugar a los 25 clientes
         * de `ClientSeeder`. Resultado medido el 25/8/2026 sobre `empresa_testing_s2`, comparando
         * los dos `storage/app/semilla/control.json`: 411 de 773 renglones distintos entre local y
         * demo -- toda la deuda por cliente, toda la deuda por proveedor, la cobranza de cada mes,
         * los saldos de las seis cajas y el barrido de efectivo. Los totales del mes (ventas
         * brutas, costo de mercadería, gastos, IIBB) daban igual, porque salen de la cadencia y no
         * del catálogo: por eso el desalineo no se veía en el resumen de consola.
         *
         * Corriéndolo después, `semilla:datos` ve exactamente los mismos 25 clientes que en local
         * y el lead sigue encontrando su propio Client en el sistema. Lo único que cambia es que
         * ese Client queda sin operaciones sembradas, que es lo correcto: es él, no un cliente de
         * ejemplo.
         */
        $client_del_lead = self::crear_client_con_mail_del_user_demo($data);

        /**
         * Performance histórica del usuario (costos, márgenes, etc.), SOLO si `semilla:datos` no
         * la calculó ya.
         *
         * 🔴 POR QUÉ LA CONDICIÓN, QUE PARECE DE MÁS Y NO LO ES (misión 63). Desde esta misión el
         * propio `semilla:datos` termina llamando a `set_company_performances --historico`, para
         * que una corrida LOCAL -- que es `migrate:fresh --seed` más ese comando y nada más --
         * llene el dashboard de ventas igual que una demo. Correrlo de nuevo acá NO es inofensivo:
         * `CompanyPerformanceController::borrar_los_realizados_durante_el_mes()` borra la fila de
         * `company_performances` del mes pero no todas sus tablas hijas, así que la segunda
         * corrida DUPLICA las filas de `company_performance_gasto`,
         * `company_performance_user_payment_method` y compañía. Medido el 25/8/2026 con las dos
         * llamadas activas: local terminaba con 288 filas en
         * `company_performance_address_payment_method` y la demo con 576, y las de la demo eran
         * las mismas doce, dos veces.
         *
         * La llamada NO se borra porque sigue siendo la única que cubre la instalación de un
         * CLIENTE REAL: ahí `semilla:datos` sale por la guarda de entorno sin sembrar ni calcular
         * nada, y sin esta línea el cliente quedaría sin ninguna performance histórica.
         *
         * El `user_id` va explícito desde la misma misión: el comando lo declara como argumento
         * con default 500 (`SetCompanyPerformances::$signature`), así que sin pasarlo una
         * instancia cuyo `USER_ID` no sea 500 calculaba la performance de un usuario que no
         * existe.
         */
        if (!$semilla_sembro) {
            Artisan::call('set_company_performances', ['user_id' => $user->id, '--historico' => true]);
        }

        /**
         * Historial de movimientos de stock variado para el clip 4.4 (Trazabilidad de cada
         * articulo) de la demo comercial.
         *
         * 🔴 POR QUE VA EN EL SETUP Y NO SE CORRE A MANO. Medido el 28/8/2026 barriendo los
         * primeros 120 articulos de `demo`: solo 5 tenian mas de un concepto de movimiento, y
         * NINGUNO tenia "Compra a proveedor", "Importacion de excel", "Mov entre depositos" ni
         * "Ingreso manual". El guion del clip promete textualmente *"cada compra, cada venta,
         * cada correccion a mano, cada movimiento entre depositos, cada importacion de Excel"*, y
         * su mejor bloque filtra por "Importacion de excel" — que devolvia VACIO en camara
         * mientras la voz contaba el caso. Ademas el 100% de los movimientos tenian el mismo
         * empleado, asi que la columna "Empleado" no podia mostrar los nombres distintos que el
         * guion pide.
         *
         * Correrlo a mano sobre cada demo no alcanza: hace falta SSH a la instancia, el pipeline
         * de actualizacion no ejecuta comandos sueltos, y una demo recien armada volveria a nacer
         * sin el historial. Acá queda cubierto de una vez.
         *
         * ⚠️ SOLO CUANDO SE SEMBRARON DATOS DE DEMOSTRACION. En la instalacion de un cliente REAL
         * `semilla:datos` sale por la guarda de entorno sin sembrar nada, y meterle movimientos de
         * stock inventados a un comercio de verdad seria corromperle el historial.
         *
         * El comando es idempotente (marca lo suyo en `observations`) y exige `--article_id` a
         * proposito: no elige el articulo solo. Se le pasa uno del propio owner en vez de
         * hardcodear un id, porque el numero depende de como haya quedado la siembra.
         */
        if ($semilla_sembro) {
            self::sembrar_trazabilidad_para_el_clip($user);
        }

        $etapas['cliente_performance_y_trazabilidad'] = self::cronometrar($t_etapa);

        /*
         * Cierra la marca de lo sembrado. El Client del propio lead nació adentro del tramo pero no es un
         * dato de ejemplo (es él): se saca de la marca con sus cuentas corrientes, así sobrevive al primer
         * import.
         */
        SemillaRegistroHelper::cerrar_lote();
        if (!is_null($client_del_lead)) {
            SemillaRegistroHelper::excluir_cliente($client_del_lead->id);
        }

        // Tienda online por defecto para que la demo tenga URL pública.
        //
        // Se le pasa `$semilla_sembro` porque es el MISMO dato que distingue "esta instancia
        // recibió datos de demostración" (0) de "esta es la instalación de un cliente real" (1),
        // y de eso depende con qué criterio de precios arranca la tienda. Ver `tienda()`.
        self::tienda($semilla_sembro);

        if ($industria !== '') {
            DemoIndustriaService::preparar($user, $industria, self::nombre_del_negocio_de_la_prueba($data));
        }

        // La cuenta de Mercado Pago con la que cobra la tienda de la demo sobrevive al rearmado.
        self::restaurar_mercado_pago($user, $foto_mercado_pago);

        // Sin nada que restaurar (primer armado, o nadie conectó nunca a mano), la instancia se
        // conecta sola con lo que haya en el .env. Si ALGUIEN ya conectó una cuenta —por OAuth o a
        // mano—, esto no la pisa: restaurar_mercado_pago() ya se encargó.
        if (empty($foto_mercado_pago)) {
            self::conectar_mercado_pago_desde_env($user);
        }

        // Misma sobrevida para la cuenta de Zipnova con la que la tienda cotiza y despacha envíos.
        self::restaurar_zipnova($user, $foto_zipnova);

        // Mismo default que Mercado Pago arriba: sin nada que restaurar, se conecta sola con lo
        // que haya en el .env (misión mp-zipnova-seed-local, 17/9/2026).
        if (empty($foto_zipnova)) {
            self::conectar_zipnova_desde_env($user);
        }

        /**
         * Credenciales de prueba que manda el admin en el payload (misión
         * credenciales-demo-zipnova-mp, 14/10/2026). PRECEDENCIA: payload completo > conexión
         * restaurada (la foto) > .env. Por eso van DESPUÉS de las dos ramas de arriba y pisan lo
         * que hayan dejado: la foto puede ser una conexión vieja o rota, y el .env es solo el
         * respaldo de cuando el admin no las tiene cargadas.
         *
         * Sin los campos en el payload (un admin sin desplegar, o credenciales sin cargar) las dos
         * llamadas devuelven false sin tocar nada, y la demo queda EXACTAMENTE como antes de esta
         * misión. Un fallo (Zipnova rechaza las credenciales, no responde, error de base) nunca
         * frena el setup: se loguea sin valores y queda lo que dejó la cadena de siempre.
         */
        self::conectar_mercado_pago_desde_payload($user, $data);
        self::conectar_zipnova_desde_payload($user, $data);

        $etapas['tienda'] = self::cronometrar($t_etapa);

        /**
         * La prueba gratuita arranca con un chat para escribir como cliente y conserva la conexión
         * de WhatsApp del negocio para mensajes reales.
         *
         * Las demos comunes usan el modo de envío simulado para mostrar comprobantes y recordatorios
         * de cobro. Quedan con seis plantillas estándar aprobadas y cinco chats de ejemplo.
         *
         * 🔴 VA DESPUÉS DE `semilla:datos` (necesita los clientes y las ventas sin cobrar para
         * armar los chats) y NO LEE NADA DEL PAYLOAD: a diferencia de Zipnova y Mercado Pago, no
         * hay una credencial que viaje desde el admin. Una demo armada con un admin sin
         * desplegar queda igual de simulada.
         */
        self::preparar_whatsapp_de_la_demo($user);

        $etapas['whatsapp'] = self::cronometrar($t_etapa);

        /*
         * Prueba gratuita (misión prueba-primera-venta, 12/11/2026): el negocio nace listo para su primera
         * venta, con la sucursal del dueño fijada y su caja de efectivo abierta. Va después de `semilla:datos`,
         * que cierra cajas al sembrar los días. Solo en la prueba: la demo de un lead queda idéntica.
         */
        if (self::es_setup_de_prueba($data)) {
            PrimeraVentaDeLaPruebaHelper::dejar_lista_para_vender($user->id);

            /*
             * Y la tienda nace con el nombre del negocio (no el de la marca de ejemplo del rubro) y deja hacer
             * un pedido de prueba sin registrarse ni stock (misión prueba-e2e-campana-imperio, ronda 3, E2).
             * Va después de `DemoIndustriaService::preparar`, que es el que pone la identidad de ejemplo.
             */
            TiendaDeLaPruebaHelper::dejar_tienda_del_negocio($user->id);
        }

        // El token de ingreso lo emite admin-api y viaja en el payload. Se guarda aca, al final,
        // porque el migrate:fresh del arranque de este metodo vacia la tabla.
        if (!empty($data['demo_ingreso_token'])) {
            DemoIngresoTokenHelper::guardar(
                $data['demo_ingreso_token'],
                $user->id,
                isset($data['demo_ingreso_token_expira_at']) ? $data['demo_ingreso_token_expira_at'] : null
            );
        }

        /**
         * Canal de eventos de la demo (mision 50). Mismo motivo que el token de ingreso para
         * guardarlo al final: el migrate:fresh del arranque de este metodo vacia la tabla.
         *
         * Las cuatro claves son OPCIONALES. Un payload sin ellas —un lead de la dinamica
         * anterior, o un admin todavia sin desplegar— deja el setup funcionando exactamente
         * igual que antes de esta mision: sin fila, no hay canal, y nada de la mision 50 hace
         * nada en esta instancia.
         */
        $canal = null;

        if (!empty($data['demo_eventos_token']) && !empty($data['demo_eventos_url'])) {
            $canal = DemoTrackingConfigHelper::guardar(
                $data['demo_eventos_token'],
                $data['demo_eventos_url'],
                isset($data['demo_plan']) && is_array($data['demo_plan']) ? $data['demo_plan'] : null,
                isset($data['demo_media_urls']) && is_array($data['demo_media_urls']) ? $data['demo_media_urls'] : null
            );
        }

        /**
         * Aviso de vuelta al admin: "la instancia quedo armada".
         *
         * Mision cruzada `demo-v2-conexion-admin-empresa` (14/8/2026), que corre desde la raiz del
         * pool y toca los dos proyectos a la vez -- no es una tarea numerada de `tareas/`. El
         * informe esta en `claude-comerciocity/informes/20260814-demo-v2-conexion-admin-empresa.md`.
         *
         * POR QUE ESTO NO SE PUEDE SUBIR DE LUGAR NI SIMPLIFICAR:
         *
         * 1. Va AL FINAL, y no arriba junto al resto del setup, por el mismo motivo por el que
         *    estan al final las dos escrituras de aca arriba: este metodo ARRANCA con
         *    `migrate:fresh`, que vacia la base entera. Un evento emitido antes queda borrado
         *    y el admin no se entera de nada.
         *
         * 2. Se usa el RESULTADO de guardar() y no `!empty($data['demo_eventos_token'])`.
         *    Parecen lo mismo y no lo son: guardar() devuelve null cuando el token no entra en
         *    la columna o cuando el insert falla, y en esos casos el canal no existe. Emitir
         *    ahi seria escribir una fila en demo_eventos que nadie va a poder empujar nunca,
         *    porque el push necesita el token y la url que no se guardaron.
         *
         * 3. La condicion tambien es la que sostiene el costo cero en las instancias de los
         *    ~40 clientes REALES. Un cliente real corre este mismo helper al instalarse y su
         *    payload no trae `demo_eventos_token`: entonces $canal queda null, no se llama al
         *    emisor, y no se agrega ni una query. La guarda de adentro del emisor existe igual,
         *    pero no se paga ni siquiera esa.
         *
         * 4. La clave de idempotencia sale del token del canal, que es el identificador del lead
         *    del lado del admin (no viaja lead_id): dos corridas del setup contra el MISMO canal
         *    dejarian una sola fila, porque el uuid pasa a ser un uuid v5 determinista sobre esa
         *    clave y choca contra el indice unico.
         *
         *    🔴 SINCERIDAD SOBRE ESTA CLAVE, para que nadie la defienda con un motivo falso ni la
         *    saque por el motivo equivocado: hoy NO tiene ningun escenario activo que la dispare.
         *    Se necesitan dos corridas del setup compartiendo canal, y eso no puede pasar --
         *    `RunDemoSetupJob` de admin-api declara `$tries = 1`, la llamada HTTP de la dinamica
         *    nueva va con `retry(1)`, y sobre todo `emitir_token_de_ingreso()` REGENERA
         *    `demo_eventos_token` en cada corrida, asi que dos corridas nunca comparten canal.
         *    Encima el `migrate:fresh` del arranque de este metodo vacia `demo_eventos`.
         *    Queda igual, y a proposito, porque es defensa en profundidad de costo cero contra un
         *    cambio futuro del otro lado (que vuelvan los reintentos, o que el token deje de
         *    rotar), y porque la alternativa -- un uuid aleatorio -- no es mas simple. Lo que NO
         *    hay que hacer es escribir que "admin-api reintenta y por eso hace falta": es
         *    mentira, y era lo que decia este comentario hasta que la verificacion cruzada del
         *    14/8/2026 fue a leer la otra punta.
         *
         *    El token no queda expuesto: la clave se digiere en el uuid v5 y no se persiste ni se
         *    loguea en ningun lado.
         *
         * 5. `datos` lleva el user_id del user demo y, desde el 9/9/2026, cuanto tardo el armado
         *    (`duracion_seg` y `etapas`, en segundos). Son claves OPCIONALES para el admin: el
         *    controlador del canal persiste el json sin leerlo, asi que un admin viejo las guarda
         *    y las ignora. Nada mas viaja: el admin no necesita el resto y lo que no viaja no se
         *    filtra.
         *
         * Sobre el tiempo: el emisor agenda el push en app()->terminating(), o sea despues de que
         * este request ya respondio. Bajo mod_php, `Response::send()` no suelta la conexion antes
         * de los `terminating` (no existe `fastcgi_finish_request`), asi que en el peor caso esto
         * le suma el timeout del push -- 5 segundos -- al POST que el admin esta esperando. Contra
         * el techo de 300 segundos de ese POST es irrelevante, pero no es literalmente cero y
         * conviene no escribir que lo es.
         *
         * Y una limitacion que vale conocer: por el punto de entrada LEGACY (`/demo/setup`, del
         * grupo `web`) este aviso no sale nunca, porque ahi hay sesion arrancada sin marcador de
         * demo y la guarda 1 del emisor descarta. No importa en la practica -- ese formulario
         * manual no manda `demo_eventos_token`, asi que `$canal` queda null y ni se llega al
         * emisor --, pero no confundirlo con el cherry-pick de mas arriba, que si cubre los dos
         * puntos de entrada.
         */
        $etapas['cierre'] = self::cronometrar($t_etapa);
        $duracion_seg = round(microtime(true) - $t_inicio, 1);

        /**
         * Una sola linea por setup, con el desglose. Es lo que hay que mirar ANTES de tocar la
         * siembra "porque tarda": el 9/9/2026 la sospecha era la actividad de tienda y median
         * 2 segundos; el tiempo estaba en migrate:fresh (40-50 s con 745 migraciones) y en
         * semilla:datos (~110 s), y lo que el lead percibia como 8-15 minutos era la cola del
         * admin mas un worker cortado a los 5 minutos.
         */
        Log::info('DemoSetupHelper: setup terminado en ' . $duracion_seg . ' s', [
            'etapas'             => $etapas,
            'esquema_restaurado' => $esquema_restaurado,
        ]);

        if (!is_null($canal)) {
            DemoEventoEmitter::emitir(
                'demo.setup.completado',
                null,
                [
                    'user_id'            => $user->id,
                    'duracion_seg'       => $duracion_seg,
                    'etapas'             => $etapas,
                    'esquema_restaurado' => $esquema_restaurado,
                ],
                (string) $canal->eventos_token
            );
        }

        return $user;
    }

    /**
     * En la prueba gratuita crea un chat de prueba para que el dueño pueda escribir como cliente.
     * En una demo común deja el módulo en modo de envío simulado, con plantillas aprobadas y
     * chats de ejemplo (ver `WhatsappDemoHelper`).
     *
     * 🔴 En una demo común no frena el setup: a esta altura la instancia ya está armada, y un error de base
     * en los chats de ejemplo no justifica dar la demo por fallida. Se loguea y sigue. Y solo corre
     * en una instancia de demo: en la instalación de un cliente real este mismo helper no tiene que
     * dejar una configuración de WhatsApp con clave ficticia ni plantillas «aprobadas» que Meta
     * nunca aprobó.
     *
     * @param User $user Dueño de la instancia.
     * @return void
     */
    private static function preparar_whatsapp_de_la_demo(User $user)
    {
        if (self::es_instancia_de_prueba()) {
            WhatsappChat::crear_de_prueba($user->id, true);

            return;
        }

        if (! self::es_instancia_de_demo()) {
            return;
        }

        try {
            WhatsappDemoHelper::preparar($user);
        } catch (\Throwable $e) {
            Log::error('DemoSetupHelper: no se pudo dejar WhatsApp en modo envío simulado; la demo queda sin WhatsApp configurado: ' . $e->getMessage());
        }
    }

    /**
     * Segundos transcurridos desde `$desde`, redondeados a un decimal, y deja `$desde` en ahora
     * para la etapa siguiente. Es lo unico que necesita el cronometro por etapa de run().
     *
     * @param float $desde microtime(true) del arranque de la etapa. Se pisa con el momento actual.
     * @return float
     */
    private static function cronometrar(&$desde)
    {
        $ahora = microtime(true);
        $segundos = round($ahora - $desde, 1);
        $desde = $ahora;

        return $segundos;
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
     * `name` va con el mismo default que `create_demo_user()` ('Demo') y no sin él.
     *
     * Esto se llama en la línea 262, o sea DESPUÉS del `migrate:fresh` y de casi toda la
     * siembra: un `Undefined index: name` acá tiraba la corrida entera con la base ya
     * vaciada y media hora de trabajo perdida. Y es un camino real, no teórico: el form web
     * legacy manda `user_name`, nunca `name`, así que ese lado moría acá siempre.
     */
    static function crear_client_con_mail_del_user_demo($data) {
        $client = Client::create([
            'name'      => $data['name'] ?? 'Demo',
            'user_id'   => config('app.USER_ID'),
            'email'     => $data['email'] ?? null,
        ]);

        CreditAccountHelper::crear_credit_accounts('client', $client->id);

        return $client;
    }

    /**
     * Crea el registro User principal de la demo con defaults tomados del
     * formulario original. Aísla la carga de campos del setup principal.
     *
     * `doc_number`, `email` y `online` se leen sin suponer que vienen: hasta el 25/8/2026 se
     * leían derecho y un payload sin esas claves tiraba `Undefined index` (500) recién acá, con
     * el `migrate:fresh` ya corrido — o sea, dejaba la base vacía y sin usuario. El endpoint de
     * admin-sync pasa `$request->all()` tal cual, así que las claves las decide quien llame.
     *
     * `online` no cae a null sino a `online_por_defecto()` (14/10/2026): una demo sin URL de
     * tienda no muestra «Página web → Selección especial» en el Listado. Fuera de las tres demos
     * sigue dando null, como antes.
     *
     * 🔴 `doc_number` NO lleva un valor por default, y es a propósito. Es el nombre de usuario
     * del login (`AuthController::login` → `Auth::attempt(['doc_number' => ...])`) y también la
     * contraseña, así que cualquier default fijo dejaría la demo con usuario y contraseña
     * adivinables en un dominio público. Con `null` la cuenta queda inservible, que es feo pero
     * no es un agujero. Y tampoco se valida como requerido en los controllers: admin-api manda
     * `doc_number = ''` a propósito cuando el formulario de implementación no cargó documento
     * (`ImplementationUserSetupService`), y las dos puntas no llegan a producción juntas —
     * rechazar ese payload dejaría sin armar instancias que hoy se arman. La contraseña de ese
     * caso la resuelve `password_inicial()`, acá abajo.
     *
     * @param array<string, mixed> $data
     *
     * @return User
     */
    private static function create_demo_user(array $data)
    {
        // Redondeo a la centena y cuenta corriente del dueño: de las respuestas del alta en la prueba, en 0 en la demo.
        $configuracion_del_dueno = self::configuracion_del_dueno($data);

        return User::create([
            'id'                            => config('app.USER_ID'),
            'img_auto_timeout'              => 2,
            // El /public lo decide ApiUrlHelper según VPS; hardcodearlo dejaba a los clientes en VPS con la columna api_url apuntando a una ruta inexistente.
            'api_url'                       => ApiUrlHelper::public_base(),
            'name'                          => $data['name'] ?? 'Demo',
            'use_archivos_de_intercambio'   => 0,
            'company_name'                  => $data['company_name'] ?? null,
            'image_url'                     => 'https://comerciocity.com/img/logo.95c86b81.jpg',
            'doc_number'                    => $data['doc_number'] ?? null,
            'impresora'                     => 'XP-80',
            'email'                         => $data['email'] ?? null,
            'phone'                         => '3444622139',
            'sale_ticket_description'       => '--- Aca iria alguna aclaracion que quieras hacer ---',
            'password'                      => self::password_inicial($data),
            'visible_password'              => null,
            'dollar'                        => 1000,
            'home_position'                 => 1,
            'download_articles'             => 0,
            // Nunca vacío en una demo: sin él no hay «Página web → Selección especial» (ver online_por_defecto()).
            'online'                        => (isset($data['online']) && trim((string) $data['online']) !== '')
                ? $data['online']
                : self::online_por_defecto(),
            'payment_expired_at'            => Carbon::now()->addMonths(12),
            'total_a_pagar'                 => 15000,
            'plan_id'                       => null,
            'plan_discount'                 => null,
            'article_ticket_info_id'        => 1,
            'estable_version'               => null,
            'iva_included'                  => !empty($data['iva_included']) ? 1 : 0,
            'ask_amount_in_vender'          => 1,
            // Respuestas del alta de la landing (sólo en el setup de prueba; en la demo siguen en 0).
            'redondear_centenas_en_vender'  => $configuracion_del_dueno['redondear_centenas_en_vender'],
            'redondear_centenas_para_arriba' => 0,
            'siempre_omitir_en_cuenta_corriente' => $configuracion_del_dueno['siempre_omitir_en_cuenta_corriente'],
            /*
             * «Vendo en dólares» (misión venta-en-dolares + alta-cliente-sin-prueba, develop 9396150c0).
             * La columna manda sobre la extensión, y NULL se leería como la extensión: por eso se escribe
             * siempre 0 o 1 explícito. La demo de un lead vende sólo en pesos (0). En el setup de PRUEBA se
             * sigue la respuesta del alta (`ventas_en_dolares`): si la respondió que sí, apply_flag_rules()
             * también agrega la extensión (decisión de develop) y la cuenta queda «legada», igual que los
             * clientes actuales que venden en dólares; con 0 fijo, esa prueba quedaba con la extensión pero
             * en pesos.
             */
            'vende_en_dolares'              => (self::es_setup_de_prueba($data) && !empty($data['ventas_en_dolares'])) ? 1 : 0,
            'base_de_datos'                 => 'empresa_prueba_1',
            // API key de Google Custom Search: la manda admin-api (RunDemoSetupService, configurable
            // desde admin-spa via AdminSetting); si no llega, se usa la key historica de demo.
            'google_custom_search_api_key'  => (isset($data['google_custom_search_api_key']) && trim((string) $data['google_custom_search_api_key']) !== '')
                ? trim((string) $data['google_custom_search_api_key'])
                : self::GOOGLE_API_KEY_FALLBACK,
            // Cuota de Google de la demo: la manda admin-api (RunDemoSetupService, configurable
            // desde admin-spa via AdminSetting); si no llega (llamada directa, instalación vieja), 100.
            'google_cuota'                  => (isset($data['google_cuota']) && is_numeric($data['google_cuota']))
                ? (int) $data['google_cuota']
                : 100,
            // Clave de Serper de la demo (misión serper-en-user-setup, 28/9/2026): la manda admin-api
            // (RunDemoSetupService: la de demos, o la de clientes si la de demos está vacía) SOLO si
            // está cargada. Sin fallback propio: si no llega queda null y el buscador de imágenes usa
            // SERPER_API_KEY del .env (ImageSearchProviderFactory::clave_serper_para()). 🔴 Es un
            // secreto: User::$hidden la saca de toda respuesta al navegador.
            'serper_api_key'                => ImageSearchProviderFactory::clave_serper_del_payload($data),
            // M1 (misión prueba-listas-siempre, 3/11/2026): siempre con listas (antes, solo con use_price_lists).
            'listas_de_precio'              => 1,
            // Pedido de Lucas (25/8/2026): en la demo estos avisos al iniciar sesion quedan apagados por defecto.
            'show_stock_min_al_iniciar'     => 0,
            'show_afip_errors_al_iniciar'   => 0,

            /*
                Pedido de Lucas (27/8/2026): la demo nace con la dinamica de costeo por condicion
                fiscal ENCENDIDA -- la tilde "Calcular costos segun la condicion de IVA" de las
                propiedades del usuario -- y como Responsable Inscripto.

                Es el mismo criterio que ya aplica `HelperController::store_user()` a toda cuenta
                nueva: el `0` que trae por default la migracion
                `2026_07_27_120000_add_costeo_condicion_fiscal_to_users_table` existe para no
                moverle el costeo a las cuentas viejas, no para las que se crean de aca en adelante.

                VA EN EL `User::create()` Y NO MAS ABAJO EN `run()`, y eso importa: `semilla:datos`
                siembra el catalogo y calcula los precios de los articulos despues de este punto, y
                `ArticlePricesHelper::iva_va_al_costo()` lee estas dos columnas del dueño para
                decidir si el IVA forma parte del costo. Seteadas despues, la demo quedaria con la
                tilde prendida pero con los precios calculados por el camino historico.

                🔴 ESTO MUEVE LOS PRECIOS DE LA DEMO, Y ES EL PUNTO. Medido el 27/8/2026 con
                `php artisan costeo:simular` sobre los 10 articulos del fixture: el precio final
                sube exactamente la alicuota de IVA de cada articulo (21% en ocho de ellos, 10,5%
                en los de alicuota reducida) y el costo real no se mueve (0,00% en los diez).

                El motivo es que `users.aplicar_iva_al_costo` trae default `1` desde su migracion
                (`2026_04_29_115713_add_aplicar_iva_al_costo_to_users`), y este helper nunca lo
                seteaba: la demo nacia en LEGACY con esa tilde prendida, o sea con
                `iva_va_al_costo()` en true. Y el pipeline hace `if (!iva_va_al_costo()) aplicar_iva()`,
                asi que el IVA se daba por incluido dentro del costo cargado y no se sumaba en
                ningun lado. Con la dinamica nueva y RRII el costo se lee como NETO y el IVA se
                suma al vender, que es lo correcto para un Responsable Inscripto.

                🔴 Y ALINEA LA DEMO CON UNA CORRIDA LOCAL, que es lo que estaba roto. `UserSeeder`
                y `UsersTableSeeder` ya dejan toda cuenta sembrada con
                `usar_condicion_fiscal_en_costeo = 1`, asi que local venia calculando por la
                dinamica nueva mientras la demo seguia en legacy: mismo costo sembrado, 21% de
                diferencia en el precio final. Es el mismo modo de falla que cerro la mision 63
                (`siembra-local-igual-a-demo`) y que este camino todavia tenia abierto.
            */
            'condicion_iva_precios'         => User::CONDICION_RRII,
            'usar_condicion_fiscal_en_costeo' => 1,
        ]);
    }

    /**
     * La URL de la tienda online que va a `users.online` cuando el payload del demo setup no la
     * trae (o la trae vacía).
     *
     * 🔴 POR QUÉ UNA DEMO NO PUEDE QUEDAR CON `users.online` VACÍO (pedido de Lucas, 14/10/2026,
     * misión tiendas-demo-y-limpieza-tienda): sin esa URL el Listado no muestra «Página web →
     * Selección especial», y la selección especial no tiene a qué tienda apuntar. admin-api manda
     * `online` desde `ecommerce_spa_url` de la demo (RunDemoSetupService), pero ese dato puede
     * faltar, y la demo arrancaba sin la acción que justamente se muestra en los videos.
     *
     * De dónde sale, en orden:
     *
     *   1. `config('app.DEMO_TIENDA_URL')` (env `DEMO_TIENDA_URL`), para una instancia que no siga la
     *      convención de nombres o para cambiar de tienda sin tocar código.
     *   2. El host de `config('app.url')`: las tres demos de producción tienen cada una su tienda
     *      fija en comerciocity.store (`demo` o `api-demo` → `tienda`, `demo2` → `tienda2`,
     *      `demo3` → `tienda3`).
     *   3. Cualquier otro host (un cliente real, local, la suite): null, como antes de este cambio.
     *
     * Se lee `config()` y NUNCA `env()`: con `config:cache` activo, `env()` fuera de `config/`
     * devuelve null. Es pública para poder probarla sola (tests/Feature/Semilla/DemoSetupUrlDeLaTiendaTest.php).
     *
     * @return string|null
     */
    public static function online_por_defecto()
    {
        $configurada = trim((string) config('app.DEMO_TIENDA_URL'));

        if ($configurada !== '') {
            return $configurada;
        }

        $url = trim((string) config('app.url'));
        $host = parse_url($url, PHP_URL_HOST);

        // Un APP_URL sin esquema ("api-demo.comerciocity.com") parse_url lo toma como path.
        if (empty($host) && $url !== '') {
            $host = parse_url('https://' . $url, PHP_URL_HOST);
        }

        $tiendas_por_host = [
            'demo.comerciocity.com'      => 'https://tienda.comerciocity.store',
            'api-demo.comerciocity.com'  => 'https://tienda.comerciocity.store',
            'demo2.comerciocity.com'     => 'https://tienda2.comerciocity.store',
            'api-demo2.comerciocity.com' => 'https://tienda2.comerciocity.store',
            'demo3.comerciocity.com'     => 'https://tienda3.comerciocity.store',
            'api-demo3.comerciocity.com' => 'https://tienda3.comerciocity.store',
        ];

        $host = strtolower((string) $host);

        return isset($tiendas_por_host[$host]) ? $tiendas_por_host[$host] : null;
    }

    /**
     * Contraseña inicial del User de la demo.
     *
     * 🔴 POR QUÉ NO ES UN `bcrypt($data['doc_number'])` PELADO, ANTES DE QUE ALGUIEN LO
     * "SIMPLIFIQUE" DE VUELTA:
     *
     * El login es `doc_number` + password (`AuthController::login` →
     * `Auth::attempt(['doc_number' => ..., 'password' => ...])`) y la contraseña inicial de la
     * demo es el propio documento. Cuando `doc_number` viene con valor, esto hace exactamente
     * lo de siempre y no hay nada que discutir.
     *
     * El problema es el otro caso. admin-api manda `doc_number = ''` A PROPÓSITO cuando el
     * formulario de implementación no cargó documento (`ImplementationUserSetupService`: "si no
     * vino del formulario, dejarlo como string vacío explícito"), y un lead de demo puede
     * llegar con `doc_number` en null (`leads.doc_number` es nullable). Con el bcrypt pelado
     * esos casos quedaban con `bcrypt('')`, o sea una cuenta que abre con la CONTRASEÑA VACÍA,
     * en un dominio público y sobre un endpoint sin auth. Hashear un `Str::random(40)` deja esa
     * misma cuenta igual de inservible que antes (nadie sabe el documento para el usuario) pero
     * ya no adivinable.
     *
     * No se arregla rechazando el payload con un 422: las dos puntas no llegan a producción
     * juntas —empresa sale por release a los ~40 clientes y el admin lo sube Lucas a mano—, así
     * que rechazarlo dejaría sin armar instancias que hoy se arman. Compatibilidad hacia atrás:
     * ningún payload que hoy funciona cambia de comportamiento.
     *
     * @param array<string, mixed> $data
     *
     * @return string Hash bcrypt listo para guardar.
     */
    private static function password_inicial(array $data)
    {
        /*
         * Prueba gratuita (C1, misión prueba-experiencia-empresa, 3/11/2026): el alta de la landing pide
         * una contraseña (mínimo 8, la única regla, decisión de Lucas) y el admin la manda en `password`.
         * Con ella, el dueño entra con esa contraseña. Sin ella, todo sigue como siempre (el documento).
         * `validar_payload()` ya rechazó con 422, antes del migrate:fresh, una contraseña corta.
         */
        if (isset($data['password']) && is_string($data['password']) && mb_strlen($data['password']) >= PruebaHelper::PASSWORD_MINIMO) {
            return bcrypt($data['password']);
        }

        $doc_number = isset($data['doc_number']) ? trim((string) $data['doc_number']) : '';

        if ($doc_number === '') {
            return bcrypt(Str::random(40));
        }

        return bcrypt($data['doc_number']);
    }

    /**
     * La extensión de Soporte que recibe la PRUEBA GRATUITA y no la demo (misión
     * prueba-ayuda-unificada-en-soporte, E2, 10/11/2026). Decisión de Lucas: en la prueba toda la guía la
     * da Soporte (Martín), que ve el sistema y arma tours, así que el lead tiene que tener la pestaña
     * Soporte en Agentes. La demo NO la recibe: tiene que quedar idéntica (su guía es «Tu guía»).
     *
     * La fila de `extencion_empresas` ya la crea ExtencionSeeder (corre antes del sync). Para las
     * instancias de prueba que ya existen está ExtencionSupportChatEnPruebaSeeder.
     */
    const EXTENCION_SOPORTE_DE_LA_PRUEBA = 'support_chat';

    /**
     * El setup en curso arma una prueba gratuita (lo fija run() antes de correr los seeders).
     *
     * @var bool
     */
    private static $armando_prueba = false;

    /**
     * Si los impuestos sobre ventas de los datos de ejemplo nacen activos.
     *
     * En una DEMO sí: sin un `sale_tax` activo el renglón de IIBB de los reportes da cero. En una PRUEBA
     * gratuita no (12/11/2026): el negocio carga sus precios reales desde el primer día, e Ingresos Brutos
     * al 3 % activo se los encarecía un 3,1 % (el cálculo divide por 0,97) sin que nadie lo hubiera
     * configurado. La fila se crea igual, apagada, para que el dueño la encuentre en ABM → Precios →
     * Impuestos sobre ventas si la quiere usar.
     *
     * @return bool
     */
    public static function impuestos_sobre_ventas_nacen_activos()
    {
        return !self::$armando_prueba && !self::es_instancia_de_prueba();
    }

    /**
     * Si este setup arma una prueba gratuita: trae el objeto `prueba` (el alta de la landing) o corre en
     * una instancia de prueba (`FOR_USER=prueba`, el pool que se arma antes de tener lead).
     *
     * @param array<string, mixed> $data
     * @return bool
     */
    private static function es_setup_de_prueba(array $data)
    {
        return (isset($data['prueba']) && is_array($data['prueba'])) || self::es_instancia_de_prueba();
    }

    /**
     * El nombre del negocio que hay que conservar después de aplicar el rubro (misión
     * prueba-e2e-campana-imperio, 11/11/2026).
     *
     * `DemoIndustriaService::preparar()` le pone al dueño el nombre de la marca de ejemplo del rubro
     * («Punto Fierro · Demo»). En la demo está bien: es un negocio inventado. En la PRUEBA el alta de la
     * landing manda en `company_name` el nombre que cargó el negocio, y es el que tiene que leer en su
     * sistema. Devuelve ese nombre solo en un setup de prueba que lo trae; null en la demo (queda idéntica)
     * y en el pool de pruebas que se arma antes de tener lead (no hay nombre: queda el del rubro).
     *
     * @param array<string, mixed> $data
     * @return string|null
     */
    private static function nombre_del_negocio_de_la_prueba(array $data)
    {
        if (!self::es_setup_de_prueba($data) || !isset($data['company_name']) || !is_string($data['company_name'])) {
            return null;
        }

        $nombre = trim($data['company_name']);

        return $nombre === '' ? null : $nombre;
    }

    /**
     * Extensiones de base que todas las demos reciben, independientes de los flags.
     *
     * @return string[]
     */
    private static function base_extencions()
    {
        return [
            'comerciocity_interno',
            'ask_save_current_acount',
            'online',
            'costo_en_dolares',
            'budgets',
            'acopios',
            'bar_code_scanner',
            'enviar_mail_a_clientes',

            /*
                D1: la demo ahora siembra con semilla:datos, que deja actividad de tienda,
                stock por sucursal y ventas facturadas. Sin estas 2 extensiones encendidas,
                los módulos que muestran esos datos (motor de ofertas, tracking de compradores)
                quedan con las rutas en 403 y esa data sembrada no se puede ni mirar.
            */
            'motor_de_ofertas',
            'tracking_buyers',

            /*
                Misión agentes-ia-extension-unica (22/10/2026): TODA demo recibe 'agentes_ia', la
                extensión única que absorbe la IA del sistema (agente personal, escaneo de facturas,
                módulo de WhatsApp y bot, imágenes y descripciones automáticas, sugerencias,
                categorías con IA). Una demo existe para mostrar esto. Reemplaza a asistente_ia,
                escaneo_factura_compra, whatsapp, whatsapp_ia, sugerencias_inteligentes y
                sugerencias_compras, que ya no se otorgan ni se leen.

                Ojo: 'whatsapp_ia' (ahora parte de 'agentes_ia') es la que gatilla el embedding
                vectorial del catálogo (ArticleObserver, DescriptionObserver,
                articles:generate-embeddings). Las instancias de demo que no quieran generar
                embeddings tienen EMBEDDINGS_OMITIR_IMPORTACION.
            */
            'agentes_ia',
        ];
    }

    /**
     * Listado base de seeders que siempre corren en una demo nueva.
     *
     * @return string[]
     */
    private static function base_seeders()
    {
        return [
            'MonedaSeeder',
            'SaleChannelSeeder',
            'CheckStatusSeeder',
            'OnlineTemplateSeeder',
            'ConceptoStockMovementSeeder',
            'UnidadMedidaSeeder',
            'PermissionSeeder',

            /*
                D3 (misión 63): los dos permisos de los chats de WhatsApp no están en
                `PermissionSeeder` -- viven solo en este seeder suelto. Toda demo recibe de base
                la extensión 'agentes_ia' (ver base_extencions()), que incluye el módulo de
                WhatsApp, así que sin esta línea el módulo
                aparece en el menú y la pantalla de empleados no tiene con qué darle permiso a
                nadie. Es `firstOrCreate`, no duplica.
            */
            'PermissionEmpresaWhatsappSeeder',

            'OrderStatusSeeder',

            /* D3 (misión 63): estados de los pedidos que llegan desde Tienda Nube. */
            'TiendaNubeOrderStatusSeeder',

            'ProviderOrderStatusSeeder',
            'OnlinePriceTypeSeeder',
            'DepositMovementStatusSeeder',
            'CAPaymentMethodTypeSeeder',

            /*
                Tipos de metodo de pago de la TIENDA ONLINE. Es otro seeder que el `CA...` de
                arriba (ese es el de cuenta corriente), y hasta el 3/9/2026 no lo llamaba nadie:
                la demo quedaba con el desplegable "Tipo" vacio en ABM -> Tienda online ->
                Metodos de pago, o sea sin forma de dar de alta el cobro online. Es la razon por
                la que la demo 1 no tenia NINGUN metodo de pago cargado.
            */
            'PaymentMethodTypeSeeder',

            /*
                D3 (misión 63): catálogos estructurales que `DatabaseSeeder::common_seeders()`
                siembra para todos y que la lista de la demo nunca tuvo.

                - `ProvinciaSeeder`: sin provincias, los selects de domicilio de clientes y
                  sucursales quedan vacíos.
                - `PaisExportacionSeeder`: los ~309 países con código AFIP que necesita cualquier
                  comprobante de exportación.
                - `PlatformSeeder`: las filas de Mercado Libre y Tienda Nube de `platforms`, que
                  son la clave foránea de `platform_connectors`.
                - Los tres catálogos de Mercado Libre (tipo de publicación, modo de compra,
                  condición del ítem).
            */
            'ProvinciaSeeder',
            'PaisExportacionSeeder',
            'PlatformSeeder',
            'MeliListingTypeSeeder',
            'MeliBuyingModeSeeder',
            'MeliItemConditionSeeder',

            'IvaSeeder',

            'IvaConditionSeeder',

            'OrderProductionStatusSeeder',
            'CurrentAcountPaymentMethodSeeder',
            'BudgetStatusSeeder',

            'ArticleTicketInfoSeeder',

            'UnidadFrecuenciaSeeder',

            'ConceptoMovimientoCajaSeeder',

            /*
                D3 (misión 63): conceptos 7 a 10 (`Eliminación de Venta`, `de Gasto`, `de Pago de
                Cliente`, `de Pago a Proveedor`). Tiene que ir DESPUÉS de
                `ConceptoMovimientoCajaSeeder`, que ocupa los ids 1 a 6. Sin estas cuatro filas,
                un lead que borra una venta desde la demo deja la caja sin el movimiento de
                compensación. Es `updateOrInsert` por id, no duplica.
            */
            'ConceptoMovimientoCajaCompensacionSeeder',

            'AfipTipoComprobanteSeeder',

            /* D3 (misión 63): plantilla de PDF de ofertas de artículos ("Oferta"). */
            'ArticlePdfSeeder',

            /* D3 (misión 63): las cinco cuotas con recargo que se ofrecen al cobrar una venta. */
            'CuotaSeeder',

            'ProviderSeeder',

            /*
                D3 (misión 63): DESPUÉS de `ProviderSeeder` -- hardcodea `provider_id => 1`, que
                es el primer proveedor que crea aquél.
            */
            'ProviderDiscountSeeder',

            'ProviderPriceListSeeder',
            'ColorSeeder',
            'DepositSeeder',

            /*
                D1: tiene que ir ANTES de ClientSeeder -- ClientSeeder escribe address_id 1..4
                contra sucursales que, hasta ahora, la demo nunca sembraba.
            */
            'AddressSeeder',
            'ClientSeeder',
            'BuyerSeeder',
            'DiscountSeeder',
            'SurchageSeeder',
            'TitleSeeder',
            'DeliveryZoneSeeder',
            'UpdateFeatureSeeder',
            'InventoryLinkageScopeSeeder',

            // 'MessageSeeder',

            /*
                D1: ExpenseCategorySeeder ANTES de ExpenseConceptSeeder -- este último
                hardcodea expense_category_id 1 y 2 (Impuestos / Gastos bancarios) contra las
                filas que crea el primero. Y SaleTaxSeeder porque sin un SaleTax activo,
                ContabilidadRepository::iibb_determinado() da 0 y el renglón de IIBB de la
                planilla de control no se puede verificar contra el reporte.
            */
            'ExpenseCategorySeeder',
            'ExpenseConceptSeeder',
            'SaleTaxSeeder',
            'PendingSeeder',

            'EmployeeSeeder',
            'SellerSeeder',
            'ChequeSeeder',

            /*
                D3 (misión 63): turnos de caja (Mañana / Tarde) y días de entrega, que
                `DatabaseSeeder` siembra siempre y la demo no tenía. Sin turnos, la pantalla de
                cierre de caja no ofrece ninguno; sin días de entrega, la tienda no puede
                proponer fecha.
            */
            'TurnoCajaSeeder',
            'DeliveryDaySeeder',

            /*
                D3 (misión 63): conector de ejemplo de Mercado Libre. Va DESPUÉS de
                `PlatformSeeder` (usa `platform_id => 1`). Queda inerte en la demo -- el
                schedule de sincronización con Meli está gateado por la extensión
                'usa_mercado_libre', que `base_extencions()` no otorga -- pero es una fila más
                que local tenía y la demo no.
            */
            'MeliPlatformConnectorSeeder',

            'ProductionBatchStatusSeeder',
            'ProductionBatchMovementTypeSeeder',
            'RecipeRouteTypeSeeder',

            /*
                Orden obligatorio: PdfColumnOptionSeeder sincroniza el catalogo global de columnas
                y los TRES seeders de perfiles que siguen lo necesitan poblado. No reordenar.

                🔴 Son TRES, y el del medio es el que se cae al copiar este bloque. Hasta el
                28/8/2026 PdfColumnProfileArticleSeeder faltaba aca y en DatabaseSeeder: como la
                demo se arma por este metodo, nacia sin plantillas de articulo y el item "PDF tabla
                (plantillas)" del listado mostraba "Sin plantillas". Lo descubrio una sesion que
                intentaba filmar el clip del catalogo PDF y dio la funcion por inexistente.
            */
            'SheetTypeSeeder',
            'PdfColumnOptionSeeder',
            'PdfColumnProfileSeeder',
            'PdfColumnSinPreciosSeeder',
            'PdfColumnProfileArticleSeeder',
            /*
                Disenos de PDF de presupuesto y pedido online (28/9/2026 en adelante). Itera los
                duenios, igual que el de articulos de arriba: por eso va en esta lista y no en
                common_seeders() de DatabaseSeeder.
            */
            'PdfColumnProfileDocumentosSeeder',
            /*
                "Ticket remito" y "Ticket factura" de comandera (mision diseno-ticket-comandera,
                9/10/2026): itera los duenios, igual que el de documentos de arriba.
            */
            'PdfTicketComanderaSeeder',
            'PdfColumnProfileComisionesSeeder',
            'InputsSizeSeeder',

            /*
                Defaults del buscador general. Tiene que quedar DESPUÉS de EmployeeSeeder: el
                seeder borra las filas `global_search` de los empleados para que hereden las del
                dueño, y si corriera antes no agarraría a los que la demo acaba de crear.
            */
            'GlobalSearchDefaultsSeeder',

            /*
                "Diseño predeterminado" de Vender (misión diseno-vender-configurable, 28/9/2026).
                Itera los dueños (owner_id null), así que tiene que correr después de
                create_demo_user(): este foreach ya lo es. Los empleados que crea EmployeeSeeder no
                reciben diseño propio: el diseño es del dueño y lo usa todo el negocio.
            */
            'VenderLayoutSeeder',

            /*
                "Diseño ágil" de Vender (misión vender-secciones-personalizables, 22/11/2026): se
                siembra sin uso, después del predeterminado. Mismo motivo: itera los dueños.
            */
            'VenderLayoutAgilSeeder',

            /*
                Diseños de etiquetas de góndola (misión disenos-etiquetas-gondola, 29/9/2026): uno
                por lista de precios, o uno genérico. Tiene que correr DESPUÉS de que se siembran
                las listas: run() llama a crear_price_types() antes de este foreach, así que la
                demo con listas nace con un diseño por lista.
            */
            'ArticleTicketDesignSeeder',

            /*
                D3 (misión 63): las dos únicas extensiones del padrón que `ExtencionSeeder` NO
                trae y que hasta ahora la demo tampoco sembraba por separado. Medido: local
                termina con 97 filas en `extencion_empresas` y la demo con 95, y las dos que
                faltaban eran justamente 'duplicar_presupuestos' y 'ai_excel_import'. Sin la
                fila, la extensión ni siquiera aparece en /user/extencions/edit para poder
                otorgarla a mano. Las dos son `firstOrCreate`.

                Los otros seeders sueltos de extensión que corre `common_seeders()`
                (EnviarMailClientes, CrearArticulosDesdeVender, PersonalizarNombreEnVender,
                SugerenciasInteligentes, SugerenciasCompras, MotorDeOfertas, TrackingBuyers,
                AsistenteIa) NO hacen falta acá: sus slugs ya están dentro de `ExtencionSeeder`,
                que la demo corre antes del sync. Se comprobó slug por slug.
            */
            'ExtencionDuplicarPresupuestosSeeder',
            'ExtencionEmpresaAiExcelImportSeeder',

            /*
                D3 (misión 63): ÚLTIMO de los seeders de extensión, por el mismo motivo por el
                que va último en `common_seeders()`: no inserta filas, le escribe la descripción,
                el módulo y el marcado de desuso a las que ya insertaron los otros. Sin esto, la
                pantalla de extensiones de una demo muestra slugs pelados.
            */
            'ExtencionEmpresaDescriptionSeeder',

            /*
                D1: al final, para que las 4 extensiones de IA (agregadas en base_extencions())
                ya estén enganchadas al usuario cuando esto corre. Queda idempotente igual --
                si ya están enganchadas (por el sync de más arriba) las salta, ver su propio
                PHPDoc -- así que no importa si algún día alguien reordena esta lista.
            */
            'ExtencionesIaUserSeeder',
        ];
    }

    /**
     * Ajustes específicos por `business_type` (ropa, forrajería, resto).
     *
     * @param array<string, mixed> $data
     * @param string[]             $extencions Referencia: se mutan extensiones a aplicar
     * @param string[]             $seeders    Referencia: se mutan seeders a correr
     */
    private static function apply_business_type_rules(array $data, array &$extencions, array &$seeders)
    {
        $type = $data['business_type'] ?? null;

        // if ($type === 'ropa') {
        //     $seeders[] = 'ArticlePropertyTypeSeeder';
        //     $seeders[] = 'ArticlePropertyValueSeeder';
        //     $seeders[] = 'ArticlePropertySeeder';
        //     $seeders[] = 'ArticleVariantSeeder';
        //     $seeders[] = 'CategoryIndumentariaSeeder';
        //     $seeders[] = 'ArticleIndumentariaSeeder';
        //     $extencions[] = 'article_variants';
        // } elseif ($type === 'forrajeria') {
        //     $seeders[] = 'CategoryForrajeriaSeeder';
        //     $seeders[] = 'ArticleForrajeriaSeeder';
        // } else {
        //     $seeders[] = 'CategorySeeder';
        //     $seeders[] = 'ArticleSeeder';
        // }

        // Seeder transversal de presupuestos, se encadena al final del bloque de tipo
        $seeders[] = config('demo_industria_actual') ? 'DemoIndustriaArticlesSeeder' : 'FerreteriaArticlesSeeder';
        $seeders[] = 'BudgetSeeder';

        /*
            D3 (misión 63, siembra-local-igual-a-demo): los pedidos de la tienda y los carritos.
            Van ACÁ y no en `base_seeders()`, y no es una cuestión de prolijidad: los dos leen el
            catálogo (`OrderSeeder` hace `Article::take(10)` y `CartSeeder` `Article::take(20)`)
            y `FerreteriaArticlesSeeder` es la línea de arriba, o sea que desde base_seeders()
            correrían sin un solo Article en la base y dejarían pedidos y carritos con cero
            renglones. Es exactamente lo que venía pasando del lado de LOCAL, donde `OrderSeeder`
            vivía en `DatabaseSeeder::local_y_demo()`, antes del catálogo: medido, 2 filas en
            `orders` y 0 en `article_order`.

            `BuyerSeeder`, que los dos necesitan, ya está en base_seeders() y corre antes.
        */
        $seeders[] = 'OrderSeeder';
        $seeders[] = 'CartSeeder';

        if ($type === 'ferreteria') {
            $extencions[] = 'unidades_individuales_en_articulos';
        }
    }

    /**
     * Ajusta extensiones y seeders de acuerdo a las checkboxes del formulario.
     *
     * @param array<string, mixed> $data
     * @param string[]             $extencions Referencia
     * @param string[]             $seeders    Referencia
     */
    private static function apply_flag_rules(array $data, array &$extencions, array &$seeders)
    {

        // if (!empty($data['codigos_de_barra_por_defecto'])) {
        //     $extencions[] = 'codigos_de_barra_por_defecto';
        // }

        // if (!empty($data['produccion'])) {
        //     $extencions[] = 'production';
        //     $extencions[] = 'production.production_movement';
        // }

        // if (!empty($data['ventas_con_fecha_de_entrega'])) {
        //     $extencions[] = 'ventas_con_fecha_de_entrega';
        // }

        if (!empty($data['use_deposits'])) {
            $extencions[] = 'deposit_movements';
        }

        // M1 (misión prueba-listas-siempre, 3/11/2026): las tres extensiones de listas van siempre,
        // igual que en UserSetupHelper::apply_flag_rules() (todo negocio trabaja con listas).
        $extencions[] = 'articulo_margen_de_ganancia_segun_lista_de_precios';
        $extencions[] = 'cambiar_price_type_en_vender';
        $extencions[] = 'cambiar_price_type_en_vender_item_por_item';

        // if (empty($data['usar_codigos_de_barra'])) {
        //     $extencions[] = 'no_usar_codigos_de_barra';
        // }

        // if (!empty($data['cajas'])) {
            $extencions[] = 'cajas';
            $seeders[] = 'CajaSeeder';
            // Log::info('DemoSetupHelper: se agrego caja seeder');
        // }

        // if (!empty($data['consultora_de_precios'])) {
        //     $extencions[] = 'consultora_de_precios';
        // }

        // if (!empty($data['imagenes'])) {
            $extencions[] = 'imagenes';
        // }

        /*
            Misión alta-cliente-sin-prueba (14/12/2026): las respuestas del alta de la landing prenden
            sus extensiones SOLO en el setup de prueba. La demo de un lead no las lee: queda idéntica.
        */
        if (self::es_setup_de_prueba($data)) {
            // Producción: la extensión y el movimiento de producción van juntos.
            if (!empty($data['produccion'])) {
                $extencions[] = 'production';
                $extencions[] = 'production.production_movement';
            }

            // Ventas con fecha de entrega (repartos).
            if (!empty($data['ventas_con_fecha_de_entrega'])) {
                $extencions[] = 'ventas_con_fecha_de_entrega';
            }

            // Ventas en dólares.
            if (!empty($data['ventas_en_dolares'])) {
                $extencions[] = 'ventas_en_dolares';
            }

            // Costos en dólares: ya viene en base_extencions(); se pide explícito por contrato y el
            // sync no duplica filas.
            if (!empty($data['costos_en_dolares'])) {
                $extencions[] = 'costo_en_dolares';
            }
        }
    }

    /**
     * Valores de la configuración del dueño que dependen de las respuestas del alta de la landing.
     *
     * Sólo en el setup de prueba se leen `redondear_centenas_en_vender` y `omitir_cuentas_corrientes`
     * del payload; en la demo de un lead (y en cualquier otro caso) quedan en 0, como siempre.
     *
     * @param array<string, mixed> $data Payload del demo setup.
     * @return array{redondear_centenas_en_vender: int, siempre_omitir_en_cuenta_corriente: int}
     */
    private static function configuracion_del_dueno(array $data)
    {
        // Fuera de la prueba no se lee nada del payload.
        $es_prueba = self::es_setup_de_prueba($data);

        return [
            'redondear_centenas_en_vender'       => ($es_prueba && !empty($data['redondear_centenas_en_vender'])) ? 1 : 0,
            'siempre_omitir_en_cuenta_corriente' => ($es_prueba && !empty($data['omitir_cuentas_corrientes'])) ? 1 : 0,
        ];
    }

    /**
     * Le siembra al catálogo el historial de movimientos variado que necesita el clip 4.4.
     *
     * Elige el artículo en vez de hardcodear un id: `demo:sembrar-trazabilidad` exige
     * `--article_id` a propósito (no lo adivina), pero acá el número depende de cómo haya quedado
     * la siembra, así que se toma uno del propio owner.
     *
     * 🔴 NO ROMPE EL SETUP SI FALLA. Es material para un video de demostración: que no se pueda
     * sembrar es un problema de una filmación, no de la instancia. Un `throw` acá dejaría la demo
     * del lead a medio armar por algo que no la afecta, así que se registra y se sigue.
     *
     * @param User $user Owner de la instancia recién armada.
     *
     * @return void
     */
    private static function sembrar_trazabilidad_para_el_clip($user)
    {
        try {
            /*
             * Se prefiere un artículo que YA tenga movimientos: el clip muestra un historial
             * mezclado, y sembrar sobre uno sin nada previo lo deja pareciendo inventado.
             * Si ninguno tiene, se cae a cualquiera del owner.
             */
            $article_id = StockMovement::query()
                ->join('articles', 'articles.id', '=', 'stock_movements.article_id')
                ->where('articles.user_id', $user->id)
                ->groupBy('stock_movements.article_id')
                ->orderByRaw('COUNT(*) DESC')
                ->value('stock_movements.article_id');

            if (!$article_id) {
                $article_id = Article::where('user_id', $user->id)->value('id');
            }

            if (!$article_id) {
                Log::info('DemoSetup: no hay artículos para sembrar la trazabilidad del clip 4.4.');

                return;
            }

            Artisan::call('demo:sembrar-trazabilidad', [
                '--article_id' => $article_id,
                '--user_id'    => $user->id,
            ]);

            Log::info('DemoSetup: trazabilidad del clip 4.4 sembrada sobre el artículo ' . $article_id . '.');
        } catch (\Throwable $e) {
            Log::warning('DemoSetup: no se pudo sembrar la trazabilidad del clip 4.4: ' . $e->getMessage());
        }
    }

    /**
     * Crea la OnlineConfiguration por defecto para que la tienda online
     * asociada al usuario quede operativa.
     *
     * @param bool $es_instancia_de_demostracion `true` cuando `semilla:datos` sembró en esta
     *                                           instancia, o sea cuando es una demo (o una corrida
     *                                           local). `false` en la instalación de un cliente
     *                                           real.
     */
    private static function tienda($es_instancia_de_demostracion = false)
    {
        $online_configuration = [
            'online_price_type_id'      => self::online_price_type_id_inicial($es_instancia_de_demostracion),
            // Pedido de Lucas (27/8/2026): la tienda nace con la plantilla ComercioCity, no con
            // Moderno. Ver `online_template_id_comerciocity()`.
            'online_template_id'        => self::online_template_id_comerciocity(),
            'register_to_buy'           => 1,
            'scroll_infinito_en_home'   => 1,
            'pausar_tienda_online'      => 0,
            // Pedido de Lucas (26/8/2026): en la demo este checkbox queda apagado por defecto.
            'show_articles_without_images' => 0,
            'user_id'                   => config('app.USER_ID'),
            'facebook'                  => $es_instancia_de_demostracion
                ? 'https://www.facebook.com/p/ComercioCity-61550702650795/' : 'htts://facebook.com',
            'instagram'                 => $es_instancia_de_demostracion
                ? 'https://www.instagram.com/comerciocity_com/' : 'htts://instagram.com',
            'mensaje_contacto'          => 'Comunicate con nosotros',


            'default_article_image_url'     => 'https://api.comerciocity.com/public/storage/comerciocity-logo-cuadrado.webp',
            'logo_url'                      => 'https://api.comerciocity.com/public/storage/logo-redondo.png',
            'primary_color'                 => '#005FCC',
            'secondary_color'               => '#333333',
            'text_color'                    => '#EDEDED',
            'hover_text_color'              => '#FFFFFF',
            // El gris de la plantilla ComercioCity (pedido de Lucas, 17/9/2026): apoya las
            // tarjetas blancas de la ficha, como hace Mercado Libre. Va igual que en
            // UserSetupHelper para que una demo nueva no nazca distinta de las que pinto la
            // migracion 2026_09_17_120100.
            'background_color'              => '#EDEDED',
            'titulo_quienes_somos'              => 'Quienes somos',
            'article_description_font_size' => 16,

            'quienes_somos'                 => '<h2>Un equipo cerca tuyo</h2><p>Somos una <strong>pyme ferretera</strong> arraigada en la región: nos mueve el barrio, el obrador y el vecino que arma el trabajo en casa. Trabajamos con <strong>precios competitivos</strong>, stock pensado para lo cotidiano y un equipo que apuesta a la <strong>buena atención</strong>: asesoramiento honesto, respuesta rápida y resolver en el acto lo que hace falta en herramientas, pinturería, electricidad, plomería y más.</p><h2>Precios claros y confianza de verdad</h2><p>No vendemos solo productos: vendemos tranquilidad. Nos ocupamos de orientarte cuando no tenés certeza del repuesto, de recomendar alternativas cuando conviene y de sostener una relación basada en la confianza con mayoristas, cuentas corrientes y vecinos. Esa mezcla de <strong>precio justo</strong>, disponibilidad y trato cercano es lo que nos diferencia día a día.</p><h2>Tu catálogo online y pedidos sin vueltas</h2><p>Nuestra <strong>tienda online</strong> está pensada para ahorrarte tiempo: clientes y cuentas pueden <strong>recorrer el catálogo con rapidez</strong>, comparar referencias y <strong>enviar pedidos de forma práctica</strong>, reduciendo llamadas repetidas y malentendidos en el pedido. Si tu ferretería o casa de materiales vive de la confianza del barrio y querés digitalizar ventas sin complicarte la operación diaria, <strong>un ecommerce como el de ComercioCity</strong> es la herramienta que muchos negocios como el tuyo están buscando para estar a la altura de lo que hoy esperan quienes compran.</p>',

        ];

        OnlineConfiguration::create($online_configuration);
    }

    /**
     * Foto de la conexión de Mercado Pago del dueño de la demo, tomada ANTES del `migrate:fresh`.
     *
     * 🔴 POR QUÉ EXISTE. `run()` vacía la base entera y la vuelve a sembrar cada vez que se arma
     * una demo para un lead. Hasta la misión `mercado-pago-cobro-demo` (5/9/2026) eso borraba
     * también el conector de Mercado Pago que se conectó por OAuth desde ABM -> Integraciones: la
     * tienda de la demo cobraba hasta la próxima demo agendada, y ahí quedaba sin ninguna
     * credencial, en silencio (el checkout sigue mostrando el medio de pago y la preferencia
     * responde 422). Volver a conectar a mano después de cada demo no es una opción: nadie se
     * entera de que hace falta.
     *
     * Se guarda en memoria lo justo para volver a dejar el conector como estaba: los tokens (ya
     * descifrados, para poder cifrarlos de vuelta con el mismo cast), el vencimiento, la cuenta y
     * la public key, más la configuración comercial del espejo en `payment_methods` (nombre,
     * descripción, descuento, recargo), que es lo que el comercio ve en el ABM.
     *
     * Devuelve null —y no rompe el setup— si el dueño no tiene conector con token, si la tabla
     * todavía no existe (primer armado de una instancia) o si el token no se puede descifrar
     * (APP_KEY rotada): en cualquiera de esos casos no hay nada que restaurar y la demo se arma
     * exactamente como antes de esta misión.
     *
     * Un conector con el token VENCIDO pero con refresh_token también se fotografía, con su
     * vencimiento tal cual: el cron `mercadopago:refresh-tokens` lo habría renovado (mira
     * `expires_at <= hoy + 15 días`, que incluye lo ya vencido) y después del rearmado lo sigue
     * pudiendo hacer. Descartarlo por vencido obligaría a rehacer el OAuth a mano, en silencio.
     *
     * @param int $user_id Dueño de la demo (`config('app.USER_ID')`): es el mismo id antes y después del fresh.
     * @return array<string, mixed>|null
     */
    private static function foto_de_mercado_pago($user_id)
    {
        if ((int) $user_id <= 0) {
            // Sin USER_ID en el .env de la instancia no hay dueño que fotografiar. Se dice, porque
            // el resultado es que la demo pierde la conexión en cada rearmado sin ninguna otra señal.
            Log::warning('DemoSetupHelper: config(app.USER_ID) vacío, no se puede fotografiar la conexión de Mercado Pago.');

            return null;
        }

        try {
            $connector = PlatformConnector::find_for_user_and_slug((int) $user_id, Platform::SLUG_MERCADO_PAGO);

            if (!$connector) {
                return null;
            }

            $access_token = $connector->access_token;

            if (empty($access_token)) {
                return null;
            }

            $foto = [
                'access_token'     => $access_token,
                'refresh_token'    => $connector->refresh_token,
                'expires_at'       => $connector->expires_at ? $connector->expires_at->toDateTimeString() : null,
                'platform_user_id' => $connector->platform_user_id,
                'public_key'       => $connector->public_key,
                'status'           => $connector->status,
                'payment_method'   => null,
            ];

            $type = PaymentMethodType::where('name', 'MercadoPago')->first();

            if ($type) {
                $payment_method = PaymentMethod::where('user_id', $user_id)
                    ->where('payment_method_type_id', $type->id)
                    ->orderBy('id', 'ASC')
                    ->first();

                if ($payment_method) {
                    $foto['payment_method'] = [
                        'name'        => $payment_method->name,
                        'description' => $payment_method->description,
                        'discount'    => $payment_method->discount,
                        'surchage'    => $payment_method->surchage,
                        'public_key'  => $payment_method->public_key,
                    ];
                }
            }

            Log::info('DemoSetupHelper: foto de la conexión de Mercado Pago tomada antes del rearmado.', [
                'user_id'          => $user_id,
                'platform_user_id' => $foto['platform_user_id'],
            ]);

            return $foto;
        } catch (\Throwable $e) {
            // Nunca se loguea el token. Un fallo acá no frena el setup: la demo se arma sin la
            // conexión, que es lo que pasaba siempre hasta esta misión.
            Log::warning('DemoSetupHelper: no se pudo tomar la foto de la conexión de Mercado Pago: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Vuelve a dejar la conexión de Mercado Pago tal como estaba antes del `migrate:fresh`.
     *
     * Escribe lo mismo, en los mismos dos lugares, que el callback del OAuth
     * (`MercadoPagoOAuthService::handle_callback()`): el conector de `platform_connectors` y el
     * espejo transitorio de `payment_methods` — por eso el espejo se hace llamando al mismo método
     * del servicio y no con una copia. Así la tienda cobra con la misma cuenta, lea del conector
     * (tienda nueva) o del espejo (tienda vieja).
     *
     * Necesita que `PlatformSeeder` (fila `mercado_pago` de `platforms`) y `PaymentMethodTypeSeeder`
     * (tipo "MercadoPago") ya hayan corrido: los dos están en `base_seeders()`, así que esto se
     * llama al final de `run()`, después de `tienda()`.
     *
     * @param User $user Dueño recién creado de la demo.
     * @param array<string, mixed>|null $foto Lo que devolvió `foto_de_mercado_pago()`.
     * @return void
     */
    private static function restaurar_mercado_pago(User $user, $foto)
    {
        if (empty($foto) || empty($foto['access_token'])) {
            return;
        }

        try {
            $connector = PlatformConnector::find_or_create_for_user_and_slug((int) $user->id, Platform::SLUG_MERCADO_PAGO);

            if (!$connector) {
                Log::warning('DemoSetupHelper: falta la plataforma "mercado_pago" en el catálogo, no se restauró la conexión de Mercado Pago.');

                return;
            }

            $connector->access_token     = $foto['access_token'];
            $connector->refresh_token    = $foto['refresh_token'];
            $connector->expires_at       = $foto['expires_at'] ? Carbon::parse($foto['expires_at']) : null;
            $connector->platform_user_id = $foto['platform_user_id'];
            $connector->public_key       = $foto['public_key'];
            // El estado vuelve como estaba: un conector vencido a la espera del cron sigue siéndolo.
            $connector->status           = !empty($foto['status']) ? $foto['status'] : PlatformConnector::STATUS_CONECTADO;
            $connector->error_message    = null;
            $connector->save();

            $service = new MercadoPagoOAuthService();
            $payment_method = $service->espejar_en_payment_methods(
                (int) $user->id,
                $foto['access_token'],
                $foto['public_key']
            );

            // La configuración comercial del medio de pago (lo que el comercio ve en el ABM) también
            // vuelve como estaba; el espejo solo repone las credenciales.
            if (!empty($foto['payment_method'])) {
                $payment_method->name        = $foto['payment_method']['name'];
                $payment_method->description = $foto['payment_method']['description'];
                $payment_method->discount    = $foto['payment_method']['discount'];
                $payment_method->surchage    = $foto['payment_method']['surchage'];

                if (empty($foto['public_key']) && !empty($foto['payment_method']['public_key'])) {
                    $payment_method->public_key = $foto['payment_method']['public_key'];
                }

                $payment_method->save();
            }

            Log::info('DemoSetupHelper: conexión de Mercado Pago restaurada después del rearmado.', [
                'user_id'          => $user->id,
                'platform_user_id' => $foto['platform_user_id'],
            ]);
        } catch (\Throwable $e) {
            // Una QueryException trae el SQL con los bindings, y el token del espejo de
            // `payment_methods` va en claro: de esas se loguea solo la clase y el SQLSTATE.
            $detalle = ($e instanceof \Illuminate\Database\QueryException)
                ? 'QueryException (SQLSTATE '.$e->getCode().')'
                : $e->getMessage();

            Log::error('DemoSetupHelper: no se pudo restaurar la conexión de Mercado Pago: '.$detalle);
        }
    }

    /**
     * Conecta Mercado Pago con las credenciales de demo de `config('services.mercadopago')`,
     * cuando no hay ninguna conexión previa que restaurar — misión
     * `mp-precio-servidor-y-credenciales-env`, 16/9/2026.
     *
     * Solo se llama cuando `foto_de_mercado_pago()` devolvió null: primer armado de la instancia,
     * o una que nunca tuvo una cuenta conectada. Si YA hay una conexión (restaurada, o conectada
     * por OAuth desde ABM -> Integraciones, que es la única vía real hoy: la carga manual de
     * Access Token/Public Key se sacó del SPA), esto no se ejecuta y no la pisa — la config es el
     * default para cuando no hay nada, no una fuente que gane siempre.
     *
     * Escribe el conector y lo espeja en `payment_methods` con el mismo método que usa el
     * callback del OAuth (`MercadoPagoOAuthService::espejar_en_payment_methods()`), para que la
     * tienda cobre igual lea del conector o del espejo — misma forma que deja cualquier conexión
     * real, aunque el origen del dato acá sea la config y no un intercambio OAuth.
     *
     * 🔴 Las credenciales se leen de `config()`, NUNCA de `env()` directo: con `config:cache`
     * activo (lo normal en producción) `env()` fuera de `config/*.php` devuelve el default, y esta
     * misma clase de bug ya rompió `DURACION_REPORTES` en producción (ver el comentario de
     * `config/services.php` junto a `demo_access_token`). Sin esto, la conexión automática
     * quedaría muerta en cualquier instancia con la config cacheada, sin ningún aviso.
     *
     * Sin las dos claves cargadas no hace nada — es el estado de hoy, con ninguna instancia
     * configurada. Un error nunca frena el setup: la demo se arma sin la conexión.
     *
     * `public` (y no `private` como el resto de los métodos de este helper) porque
     * `DatabaseSeeder::run()` la llama también para que una corrida local de
     * `migrate:fresh --seed` quede igual que una demo — misión mp-zipnova-seed-local, 17/9/2026.
     * Ver `conectar_zipnova_desde_env()` más abajo, mismo motivo.
     *
     * @param User $user Dueño recién creado de la demo (o del sistema local).
     * @return void
     */
    public static function conectar_mercado_pago_desde_env(User $user)
    {
        $access_token = config('services.mercadopago.demo_access_token');
        $public_key   = config('services.mercadopago.demo_public_key');

        if (empty($access_token) || empty($public_key)) {
            return;
        }

        self::conectar_mercado_pago_con($user, $access_token, $public_key, self::ORIGEN_CONFIG);
    }

    /**
     * Origen de las credenciales de demo: el `.env` (vía `config()`), el respaldo de siempre.
     * Solo cambia el texto del log de `conectar_mercado_pago_con()`.
     */
    const ORIGEN_CONFIG = 'config';

    /** Origen de las credenciales de demo: el payload que manda el admin (misión credenciales-demo-zipnova-mp). */
    const ORIGEN_PAYLOAD = 'payload';

    /**
     * Conecta Mercado Pago con las credenciales de demo del payload del admin, si vinieron
     * COMPLETAS — misión credenciales-demo-zipnova-mp, 14/10/2026.
     *
     * Las dos van juntas (`mercadopago_access_token` y `mercadopago_public_key`): con una sola no
     * hay con qué cobrar ni con qué armar el checkout, así que un payload a medias se ignora (se
     * loguea CUÁL falta, nunca un valor) y sigue lo que haya dejado la restauración o el `.env`.
     *
     * Escribe lo mismo, en los mismos dos lugares, que `conectar_mercado_pago_desde_env()` (es el
     * mismo cuerpo: `conectar_mercado_pago_con()`), y también pisa la conexión que haya restaurado
     * `restaurar_mercado_pago()`. No llama a Mercado Pago: el admin ya las probó contra
     * `GET /users/me` cuando Lucas las cargó.
     *
     * 🔴 Recibe `$data` solo para sacar estas dos claves: el payload entero NUNCA se loguea ni se
     * persiste (lleva otras credenciales: serper, token de ingreso). Un test lo fija.
     *
     * @param User $user Dueño recién creado de la demo.
     * @param array<string, mixed> $data Payload del demo-setup.
     * @return bool true si quedó conectada con las credenciales del payload.
     */
    private static function conectar_mercado_pago_desde_payload(User $user, array $data)
    {
        $access_token = self::credencial_del_payload($data, 'mercadopago_access_token');
        $public_key   = self::credencial_del_payload($data, 'mercadopago_public_key');

        if (is_null($access_token) || is_null($public_key)) {
            // Se avisa solo si vino ALGUNA de las dos: un payload sin ninguna es el caso normal
            // (admin sin desplegar o sin credenciales cargadas) y no merece una línea de log.
            if (!is_null($access_token) || !is_null($public_key)) {
                Log::warning('DemoSetupHelper: el payload trae credenciales de Mercado Pago incompletas (falta '
                    . (is_null($access_token) ? 'mercadopago_access_token' : 'mercadopago_public_key')
                    . '); se ignoran.');
            }

            return false;
        }

        return self::conectar_mercado_pago_con($user, $access_token, $public_key, self::ORIGEN_PAYLOAD);
    }

    /**
     * Cuerpo compartido de las dos formas de conectar Mercado Pago con credenciales "fijas" de
     * demo (el `.env` y el payload del admin): escribe el conector y lo espeja en
     * `payment_methods`, con el mismo método que usa el callback del OAuth. Es el cuerpo que antes
     * vivía entero en `conectar_mercado_pago_desde_env()`; se movió acá SIN cambiar lo que escribe
     * (misión credenciales-demo-zipnova-mp, 14/10/2026).
     *
     * Nunca lanza: un error se loguea sin valores (de una `QueryException` solo la clase y el
     * SQLSTATE, porque su mensaje trae el SQL con los bindings, o sea el token) y devuelve false.
     *
     * @param User $user Dueño recién creado de la demo (o del sistema local).
     * @param string $access_token Access Token de Mercado Pago.
     * @param string $public_key Public Key de Mercado Pago.
     * @param string $origen `self::ORIGEN_CONFIG` o `self::ORIGEN_PAYLOAD`: solo para el texto del log.
     * @return bool true si quedó conectada.
     */
    private static function conectar_mercado_pago_con(User $user, $access_token, $public_key, $origen)
    {
        // Texto del log según de dónde salieron las credenciales (el de la config es el de siempre).
        $de_donde = $origen === self::ORIGEN_PAYLOAD ? 'del admin' : 'de la config';

        try {
            $connector = PlatformConnector::find_or_create_for_user_and_slug((int) $user->id, Platform::SLUG_MERCADO_PAGO);

            if (!$connector) {
                Log::warning('DemoSetupHelper: falta la plataforma "mercado_pago" en el catálogo, no se conectó con las credenciales de demo ' . $de_donde . '.');

                return false;
            }

            $connector->access_token     = $access_token;
            $connector->public_key       = $public_key;
            $connector->refresh_token    = null;
            $connector->expires_at       = null;
            $connector->platform_user_id = null;
            $connector->status           = PlatformConnector::STATUS_CONECTADO;
            $connector->error_message    = null;
            $connector->save();

            $service = new MercadoPagoOAuthService();
            $service->espejar_en_payment_methods((int) $user->id, $access_token, $public_key);

            Log::info('DemoSetupHelper: Mercado Pago conectado con las credenciales de demo ' . $de_donde . '.', [
                'user_id' => $user->id,
            ]);

            return true;
        } catch (\Throwable $e) {
            $detalle = ($e instanceof \Illuminate\Database\QueryException)
                ? 'QueryException (SQLSTATE '.$e->getCode().')'
                : $e->getMessage();

            Log::error('DemoSetupHelper: no se pudo conectar Mercado Pago con las credenciales de demo ' . $de_donde . ': '.$detalle);

            return false;
        }
    }

    /**
     * Una credencial del payload, limpia, o null si no vino utilizable (ausente, no es texto o está
     * vacía después de `trim`). Un número o un array no son una credencial: el admin las manda como
     * texto, y aceptar otra cosa sería adivinar.
     *
     * @param array<string, mixed> $data Payload del demo-setup.
     * @param string $clave Nombre del campo.
     * @return string|null
     */
    private static function credencial_del_payload(array $data, $clave)
    {
        if (!isset($data[$clave]) || !is_string($data[$clave])) {
            return null;
        }

        $valor = trim($data[$clave]);

        return $valor === '' ? null : $valor;
    }

    /**
     * Fotografía la conexión de Zipnova del dueño antes del `migrate:fresh`, que la borra junto
     * con todo lo demás. Mismo mecanismo que `foto_de_mercado_pago()` (ver ese docblock para el
     * porqué) — misión `demo-integraciones-zipnova-mp`, 16/9/2026.
     *
     * Zipnova no tiene espejo en otra tabla (no es un medio de pago, es una integración de
     * envíos): alcanza con guardar lo que vive en `platform_connectors` — la credencial, la
     * cuenta y la configuración comercial (`extra_config`: depósito, bulto por defecto, envío
     * gratis desde $, webhook registrado) — y devolvérselo tal cual a `restaurar_zipnova()`.
     *
     * Devuelve null —y no rompe el setup— si el dueño no tiene conector con token, si la tabla
     * todavía no existe (primer armado de una instancia) o si el token no se puede descifrar
     * (APP_KEY rotada): en cualquiera de esos casos no hay nada que restaurar.
     *
     * @param int $user_id Dueño de la demo (`config('app.USER_ID')`): es el mismo id antes y después del fresh.
     * @return array<string, mixed>|null
     */
    private static function foto_de_zipnova($user_id)
    {
        if ((int) $user_id <= 0) {
            // Sin USER_ID en el .env de la instancia no hay dueño que fotografiar. Se dice, porque
            // el resultado es que la demo pierde la conexión en cada rearmado sin ninguna otra señal.
            Log::warning('DemoSetupHelper: config(app.USER_ID) vacío, no se puede fotografiar la conexión de Zipnova.');

            return null;
        }

        try {
            $connector = PlatformConnector::find_for_user_and_slug((int) $user_id, Platform::SLUG_ZIPNOVA);

            if (!$connector) {
                return null;
            }

            $access_token = $connector->access_token;

            if (empty($access_token)) {
                return null;
            }

            $foto = [
                'access_token'     => $access_token,
                'platform_user_id' => $connector->platform_user_id,
                'status'           => $connector->status,
                'extra_config'     => $connector->extra_config,
            ];

            Log::info('DemoSetupHelper: foto de la conexión de Zipnova tomada antes del rearmado.', [
                'user_id'          => $user_id,
                'platform_user_id' => $foto['platform_user_id'],
            ]);

            return $foto;
        } catch (\Throwable $e) {
            // Nunca se loguea el token. Un fallo acá no frena el setup: la demo se arma sin la
            // conexión, que es lo que pasaba siempre hasta esta misión.
            Log::warning('DemoSetupHelper: no se pudo tomar la foto de la conexión de Zipnova: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Vuelve a dejar la conexión de Zipnova tal como estaba antes del `migrate:fresh`.
     *
     * A diferencia de Mercado Pago acá no hay espejo que reponer en otra tabla ni webhook que
     * volver a registrar contra la API de Zipnova: el webhook ya está dado de alta del lado de
     * Zipnova apuntando a esta misma instancia, así que alcanza con reponer la fila de
     * `platform_connectors` tal cual estaba.
     *
     * Necesita que la fila `zipnova` de `platforms` ya exista (la asegura una migración, igual
     * que la de Mercado Pago), así que esto se llama al final de `run()`, después de `tienda()`.
     *
     * @param User $user Dueño recién creado de la demo.
     * @param array<string, mixed>|null $foto Lo que devolvió `foto_de_zipnova()`.
     * @return void
     */
    private static function restaurar_zipnova(User $user, $foto)
    {
        if (empty($foto) || empty($foto['access_token'])) {
            return;
        }

        try {
            $connector = PlatformConnector::find_or_create_for_user_and_slug((int) $user->id, Platform::SLUG_ZIPNOVA);

            if (!$connector) {
                Log::warning('DemoSetupHelper: falta la plataforma "zipnova" en el catálogo, no se restauró la conexión de Zipnova.');

                return;
            }

            $connector->access_token     = $foto['access_token'];
            $connector->platform_user_id = $foto['platform_user_id'];
            // El estado vuelve como estaba, igual que en Mercado Pago.
            $connector->status        = !empty($foto['status']) ? $foto['status'] : PlatformConnector::STATUS_CONECTADO;
            $connector->error_message = null;
            $connector->extra_config  = $foto['extra_config'];
            $connector->save();

            Log::info('DemoSetupHelper: conexión de Zipnova restaurada después del rearmado.', [
                'user_id'          => $user->id,
                'platform_user_id' => $foto['platform_user_id'],
            ]);
        } catch (\Throwable $e) {
            // Una QueryException trae el SQL con los bindings, y el token va en claro. De esas
            // se loguea solo la clase y el SQLSTATE, igual que en `restaurar_mercado_pago()`.
            $detalle = ($e instanceof \Illuminate\Database\QueryException)
                ? 'QueryException (SQLSTATE '.$e->getCode().')'
                : $e->getMessage();

            Log::error('DemoSetupHelper: no se pudo restaurar la conexión de Zipnova: '.$detalle);
        }
    }

    /**
     * Conecta Zipnova con las credenciales de demo de `config('services.zipnova')`, cuando no hay
     * ninguna conexión previa que restaurar — misión mp-zipnova-seed-local, 17/9/2026. Espejo de
     * `conectar_mercado_pago_desde_env()` de acá arriba: mismo motivo, mismo criterio de "es un
     * default, no una fuente que gane siempre" (ver ese docblock).
     *
     * 🔴 NO llama a la API real de Zipnova (`ZipnovaConexionService::conectar()` sí lo hace: pega
     * contra `GET /accounts`/`GET /addresses` y registra un webhook). Acá se escribe el conector
     * directo, igual que Mercado Pago no pasa por el OAuth real: correr esto en cada
     * `migrate:fresh --seed` local pegaría contra la cuenta real de ComercioCity y le registraría
     * a Zipnova un webhook apuntando a `empresa.local`, inalcanzable desde afuera. Por eso
     * `extra_config` queda en los defaults de `ZipnovaCredentialsHelper::config_defaults()` (sin
     * depósito de origen elegido): alcanza para que `ZipnovaCredentialsHelper::esta_conectado()`
     * de true y la tarjeta del ABM muestre "Conectado"; cotizar con depósito elegido o generar una
     * etiqueta real necesita entrar a la tarjeta y correr "Actualizar depósitos" una vez, con
     * conexión a internet — igual que le pasa a cualquier comercio recién conectado.
     *
     * Sin las dos credenciales cargadas no hace nada — es el estado de hoy, sin ninguna instancia
     * de demo ni ninguna base local configurada. Un error nunca frena el setup ni el seed.
     *
     * `public` por el mismo motivo que `conectar_mercado_pago_desde_env()`: `DatabaseSeeder::run()`
     * también la llama.
     *
     * @param User $user Dueño recién creado de la demo (o del sistema local).
     * @return void
     */
    public static function conectar_zipnova_desde_env(User $user)
    {
        $api_token  = config('services.zipnova.demo_api_token');
        $api_secret = config('services.zipnova.demo_api_secret');

        if (empty($api_token) || empty($api_secret)) {
            return;
        }

        try {
            $connector = PlatformConnector::find_or_create_for_user_and_slug((int) $user->id, Platform::SLUG_ZIPNOVA);

            if (!$connector) {
                Log::warning('DemoSetupHelper: falta la plataforma "zipnova" en el catálogo, no se conectó con las credenciales de demo de la config.');

                return;
            }

            $connector->access_token     = ZipnovaClient::codificar_credencial($api_token, $api_secret);
            $connector->platform_user_id = config('services.zipnova.demo_account_id');
            $connector->status           = PlatformConnector::STATUS_CONECTADO;
            $connector->error_message    = null;
            $connector->extra_config     = ZipnovaCredentialsHelper::config_defaults();
            $connector->save();

            Log::info('DemoSetupHelper: Zipnova conectado con las credenciales de demo de la config.', [
                'user_id' => $user->id,
            ]);
        } catch (\Throwable $e) {
            $detalle = ($e instanceof \Illuminate\Database\QueryException)
                ? 'QueryException (SQLSTATE '.$e->getCode().')'
                : $e->getMessage();

            Log::error('DemoSetupHelper: no se pudo conectar Zipnova con las credenciales de demo de la config: '.$detalle);
        }
    }

    /**
     * Conecta Zipnova con las credenciales de demo del payload del admin, si vinieron COMPLETAS
     * (`zipnova_api_token` y `zipnova_api_secret`; `zipnova_account_id` es opcional) — misión
     * credenciales-demo-zipnova-mp, 14/10/2026.
     *
     * A diferencia de `conectar_zipnova_desde_env()` —que escribe el conector crudo y no llama a
     * Zipnova—, acá se usa el MISMO servicio que la tarjeta del ABM,
     * `ZipnovaConexionService::conectar()`, por tres motivos:
     *  1. VALIDA las credenciales contra `GET /accounts` ANTES de guardar: un token mal cargado en
     *     el admin no deja una conexión "Conectada" que después no cotiza.
     *  2. Trae los depósitos y deja el de origen ya elegido: sin eso la demo quedaba conectada pero
     *     sin poder cotizar hasta que alguien tocaba «Actualizar depósitos» a mano.
     *  3. Registra el webhook de estados apuntando a ESTA instancia, como cualquier comercio real.
     *     Si ya había una conexión restaurada con un webhook, `conectar()` lo da de baja y registra
     *     el nuevo (por eso esto corre DESPUÉS de `restaurar_zipnova()`).
     *
     * 🔴 No frena el setup nunca. Si Zipnova rechaza las credenciales (401/403), no responde, o
     * hay un error de base, se loguea el motivo SIN secretos y devuelve false: no se guardó nada
     * (el servicio persiste recién después de validar) y queda lo que dejó la cadena de siempre
     * (conexión restaurada o `.env`).
     *
     * Si viaja `zipnova_account_id` y no coincide con la cuenta que devuelve Zipnova, gana lo que
     * dice Zipnova y se loguea el desacuerdo (sin valores).
     *
     * 🔴 Logs sin valores: ni el token, ni el secret, ni el cuerpo de la respuesta de Zipnova ni el
     * mensaje de la excepción. De una `ZipnovaException` solo se loguea el código HTTP.
     *
     * @param User $user Dueño recién creado de la demo.
     * @param array<string, mixed> $data Payload del demo-setup (solo se leen las tres claves de Zipnova).
     * @return bool true si quedó conectada con las credenciales del payload.
     */
    private static function conectar_zipnova_desde_payload(User $user, array $data)
    {
        $api_token  = self::credencial_del_payload($data, 'zipnova_api_token');
        $api_secret = self::credencial_del_payload($data, 'zipnova_api_secret');

        if (is_null($api_token) || is_null($api_secret)) {
            // Solo se avisa si vino ALGUNA: sin ninguna es el caso normal (ver el equivalente de MP).
            if (!is_null($api_token) || !is_null($api_secret)) {
                Log::warning('DemoSetupHelper: el payload trae credenciales de Zipnova incompletas (falta '
                    . (is_null($api_token) ? 'zipnova_api_token' : 'zipnova_api_secret')
                    . '); se ignoran.');
            }

            return false;
        }

        // Cuenta que dice el admin (opcional): se compara con la que devuelva Zipnova.
        $account_id_esperado = self::credencial_del_payload($data, 'zipnova_account_id');

        try {
            $connector = (new ZipnovaConexionService())->conectar(
                (int) $user->id,
                $api_token,
                $api_secret,
                self::url_del_webhook_de_zipnova()
            );

            if (!is_null($account_id_esperado) && (string) $connector->platform_user_id !== $account_id_esperado) {
                Log::warning('DemoSetupHelper: el zipnova_account_id del payload no coincide con la cuenta que devolvió Zipnova; se usó la de Zipnova.', [
                    'user_id' => $user->id,
                ]);
            }

            $config = ZipnovaCredentialsHelper::config_desde_conector($connector);

            Log::info('DemoSetupHelper: Zipnova conectado con las credenciales de demo del admin.', [
                'user_id'        => $user->id,
                'origen_elegido' => !empty($config['origin_id']),
                'webhook_alta'   => !empty($config['webhook_id']),
            ]);

            return true;
        } catch (ZipnovaException $e) {
            // Solo el código HTTP: el mensaje y el body de Zipnova no se loguean (ver el docblock).
            Log::warning('DemoSetupHelper: Zipnova no aceptó las credenciales de demo del admin (HTTP ' . $e->getStatus() . '); no se conectó y el setup sigue.');
        } catch (ZipnovaConexionException $e) {
            // Los mensajes de esta excepción son frases fijas del servicio, sin datos del payload.
            Log::warning('DemoSetupHelper: no se pudo conectar Zipnova con las credenciales de demo del admin: ' . $e->getMessage());
        } catch (\Throwable $e) {
            // Una QueryException trae el SQL con los bindings (el token va en el INSERT del conector):
            // de esa solo la clase y el SQLSTATE. De cualquier otra, solo la clase.
            $detalle = ($e instanceof \Illuminate\Database\QueryException)
                ? 'QueryException (SQLSTATE ' . $e->getCode() . ')'
                : get_class($e);

            Log::error('DemoSetupHelper: no se pudo conectar Zipnova con las credenciales de demo del admin: ' . $detalle);
        }

        return false;
    }

    /**
     * URL pública del webhook de Zipnova de ESTA instancia: `<root de la API>/api/zipnova/webhook`.
     *
     * Mismo criterio que la tarjeta del ABM (`ZipnovaIntegracionController::conectar()`): sale del
     * `root()` del request y no de `APP_URL`, porque en el shared hosting la API se sirve bajo
     * `/public` y los `.env` de los clientes no siempre tienen `APP_URL` al día.
     *
     * Fuera de un request HTTP real (artisan, cola, tests) el "request" es el de consola, cuyo root
     * es `http://localhost`: ahí se usa `config('app.url')`, que es lo único que sabe cuál es esta
     * instancia. El demo-setup del admin siempre entra por HTTP, así que ese es el camino real.
     *
     * @return string
     */
    private static function url_del_webhook_de_zipnova()
    {
        $root = app()->runningInConsole() ? '' : (string) request()->root();

        if (trim($root) === '') {
            $root = (string) config('app.url');
        }

        return rtrim($root, '/') . ZipnovaIntegracionController::RUTA_WEBHOOK;
    }

    /**
     * Con qué criterio de visibilidad de precios arranca la tienda online.
     *
     * 🔴 UNA DEMO ARRANCA EN `all` (misión demo-lista-para-grabar, 25/8/2026). Hasta acá toda
     * instancia nacía con el id 3, que en `OnlinePriceTypeSeeder` es
     * `only_buyers_with_comerciocity_client`: "solo los usuarios registrados que estén vinculados
     * a un Cliente del sistema". En la tienda de la demo eso se veía como un cartel
     * "Inicie sesion o Solicite alta de cliente para ver precios" en cada tarjeta de producto
     * (medido el 25/8/2026 en `https://tienda.comerciocity.store`: 38 productos con imagen y marca
     * real, y ni un precio). O sea que el clip del ecommerce mostraba un catálogo sin precios.
     *
     * `all` es el slug exacto que mira `tienda-spa`, verificado en el código de ese repo y no
     * asumido: `src/mixins/generals.js::puede_ver_precios()` devuelve `false` solo para
     * `only_registered` (sin sesión) y para `only_buyers_with_comerciocity_client` (sin sesión o
     * sin Client vinculado); cualquier otro valor —`all` entre ellos— cae al `return true` final.
     * Del lado de `tienda-api`, `CommerceController` levanta la relación con
     * `->with('online_configuration.online_price_type')`, así que lo que viaja al SPA es la fila
     * entera, slug incluido. `users.listas_de_precio` no participa: la tienda no lo mira.
     *
     * 🔴 Y NO SE CAMBIA PARA UN CLIENTE REAL. Este helper corre también en la instalación de un
     * comercio de verdad, y con qué criterio publica sus precios es una decisión suya, no un
     * default que podamos mover de costado: para esas instancias sigue valiendo el id 3 de
     * siempre. Por eso el parámetro, y no un cambio del literal.
     *
     * Los DOS ids se resuelven por SLUG y no por número, incluido el del cliente real que antes
     * era un `3` pelado: `OnlinePriceTypeSeeder` está en `base_seeders()`, así que las filas ya
     * existen cuando esto corre, y atarse a la posición dentro de esa lista es exactamente el tipo
     * de acoplamiento que hubo que venir a corregir acá. Los fallbacks numéricos son la posición
     * que hoy ocupa cada slug en el seeder, y cubren una instancia armada por un camino que no lo
     * haya corrido.
     *
     * @param bool $es_instancia_de_demostracion
     * @return int
     */
    private static function online_price_type_id_inicial($es_instancia_de_demostracion)
    {
        if ($es_instancia_de_demostracion) {
            return self::online_price_type_id_por_slug('all', 1);
        }

        return self::online_price_type_id_por_slug('only_buyers_with_comerciocity_client', 3);
    }

    /**
     * Id de un `OnlinePriceType` buscado por slug, con la posición que ocupa en
     * `OnlinePriceTypeSeeder` como último recurso.
     *
     * @param string $slug
     * @param int $id_por_defecto
     * @return int
     */
    private static function online_price_type_id_por_slug($slug, $id_por_defecto)
    {
        $id = OnlinePriceType::where('slug', $slug)->value('id');

        return is_null($id) ? $id_por_defecto : (int) $id;
    }

    /**
     * Id de la plantilla de diseño "ComercioCity" con la que arranca la tienda online.
     *
     * 🔴 SE RESUELVE POR SLUG Y NO CON UN NUMERO PELADO, por el mismo motivo que
     * `online_price_type_id_por_slug()` de aca arriba: `online_templates` se puebla con
     * `OnlineTemplateSeeder`, que esta en `base_seeders()` y corre ANTES que `tienda()` dentro de
     * `run()`, asi que la fila ya existe cuando esto se ejecuta; atarse a la posicion que ocupa
     * dentro de ese seeder es exactamente el acoplamiento que hubo que venir a corregir en el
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
     * Alta de los dos puntos de venta AFIP de ejemplo (RRII y Monotributo).
     *
     * @param User $user
     */
    private static function puntos_de_venta_afip($user)
    {
        AfipInformation::create([
            'iva_condition_id'      => 1,
            'razon_social'          => 'Empresa de '.$user->company_name,
            'domicilio_comercial'   => 'Pellegrini 1876',
            'cuit'                  => '20175018841',
            'punto_venta'           => 4,
            'ingresos_brutos'       => '20175018841',
            'inicio_actividades'    => Carbon::now()->subYears(5),
            'user_id'               => $user->id,
            'description'           => 'Responsable Inscripto',
        ]);

        AfipInformation::create([
            'iva_condition_id'      => 2,
            'razon_social'          => 'Empresa de '.$user->company_name,
            'domicilio_comercial'   => 'Pellegrini 1876',
            'cuit'                  => '20423548984',
            'punto_venta'           => 2,
            'ingresos_brutos'       => '20423548984',
            'inicio_actividades'    => Carbon::now()->subYears(5),
            'user_id'               => $user->id,
            'description'           => 'Monotributista',
        ]);
    }

    /**
     * Persiste hasta 3 direcciones de sucursal a partir de los campos address_1..3.
     *
     * @param array<string, mixed> $data
     */
    private static function crear_depositos(array $data)
    {
        for ($i = 1; $i <= 3; $i++) {
            $address = $data['address_'.$i] ?? null;
            if (!empty($address)) {
                Log::info('DemoSetupHelper: creando address '.$address);
                Address::create([
                    'street'  => $address,
                    'user_id' => config('app.USER_ID'),
                ]);
            }
        }
    }

    /**
     * Persiste hasta 3 listas de precios a partir de los campos price_type_1..3.
     *
     * M1 (misión prueba-listas-siempre, 3/11/2026): si el payload no trae ninguna, nace la lista
     * «Precio final» (ver PriceTypeHelper::crear_lista_precio_final() y UserSetupHelper).
     *
     * @param array<string, mixed> $data
     */
    private static function crear_price_types(array $data)
    {
        $trae_listas = false;

        for ($i = 1; $i <= 3; $i++) {
            if (isset($data['price_type_'.$i]) && trim((string) $data['price_type_'.$i]) !== '') {
                $trae_listas = true;
            }
        }

        // Las listas del payload valen solo con `use_price_lists` (como siempre).
        if (empty($data['use_price_lists']) || !$trae_listas) {
            Log::info('DemoSetupHelper: el payload no trae listas; se crea la lista «'.PriceTypeHelper::NOMBRE_PRECIO_FINAL.'»');
            PriceTypeHelper::crear_lista_precio_final((int) config('app.USER_ID'));
            return;
        }

        for ($i = 1; $i <= 3; $i++) {
            $price_type = $data['price_type_'.$i] ?? null;
            if (!empty($price_type)) {
                Log::info('DemoSetupHelper: creando lista de precios '.$price_type);
                PriceType::create([
                    'num'                 => $i,
                    'name'                => $price_type,
                    'percentage'          => 5 * $i,
                    'position'            => $i,
                    'ocultar_al_publico'  => 0,
                    'user_id'             => config('app.USER_ID'),
                ]);
            }
        }
    }
}
