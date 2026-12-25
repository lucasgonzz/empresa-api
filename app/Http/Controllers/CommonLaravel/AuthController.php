<?php

namespace App\Http\Controllers\CommonLaravel;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\AnnualRecapHelper;
use App\Http\Controllers\Helpers\AssignedClientsScopeHelper;
use App\Http\Controllers\Helpers\ActualizacionDelSistemaHelper;
use App\Http\Controllers\Helpers\SistemaBloqueadoHelper;
use App\Http\Controllers\Helpers\DemoIngresoTokenHelper;
use App\Http\Controllers\Helpers\MostradorHelper;
use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\PrimerRecorridoHelper;
use App\Http\Controllers\Helpers\PruebaHitosHelper;
use App\Http\Controllers\Helpers\VersionSessionTransferHelper;
use App\Models\User;
use App\Notifications\SessionForcedLogoutNotification;
use App\Services\LocalActividad;
use App\Services\SupportTourService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    /**
     * Modo de login maestro detectado en el request actual.
     * Valores posibles: null | 'login' | 'login_full'.
     *
     * @var string|null
     */
    protected $master_login_mode = null;

    /** @var string|null Documento antepuesto al comando maestro en este ingreso. */
    protected $documento_login_maestro = null;

    /**
     * Clave de sesión para indicar que el login actual es maestro (loginLucas)
     * y no debe tomar el lock de sesión única por last_activity/session_id.
     *
     * @var string
     */
    protected $master_login_bypass_activity_key = 'master_login_bypass_user_last_activity';
    
    function login(Request $request) {
        $request->session()->forget(MostradorHelper::AUTORIZACION_MAESTRA);

        $login = false;
        $user = null;
        $user_last_activity = false;
        $user_last_activity_wait_minutes = 0;
        /**
         * Determina si en este login se debe omitir la sincronización offline.
         */
        $skip_offline_articles_sync = false;

        if ($this->loginLucas($request)) {
            /**
             * Marca la sesión actual como login maestro para evitar
             * ocupar el lock de sesión única del usuario.
             */
            session()->forget(['acceso_soporte_token_id', 'demo_ingreso_token_id']);
            session()->put($this->master_login_bypass_activity_key, true);
            $user = $this->procesar_login();
            /** Solo en login maestro básico se omite descarga offline. */
            $skip_offline_articles_sync = $this->master_login_mode === 'login';
            
            $login = true;
        } else if (Auth::attempt(['doc_number' => $request->doc_number, 
                           'password' => $request->password], $request->remember)) {
            /** Un ingreso propio reemplaza cualquier identidad técnica anterior. */
            session()->forget(['acceso_soporte_token_id', 'demo_ingreso_token_id']);
            session()->forget($this->master_login_bypass_activity_key);

            /*
             * Prueba gratuita vencida (misión prueba-experiencia-empresa, 3/11/2026): la credencial es
             * correcta, pero la prueba terminó. Se contesta el mismo 403 `prueba_vencida` que el middleware
             * (con el WhatsApp de soporte) y NO `login: false`: el negocio tiene que ver la pantalla «Tu
             * prueba terminó», no «credenciales incorrectas». Antes del candado de sesión única a propósito:
             * una prueba vencida no tiene por qué ocupar el candado.
             */
            if (PruebaHelper::vencida_para(Auth::user())) {
                $owner_id = PruebaHelper::owner_id_de(Auth::user());
                Auth::logout();

                return PruebaHelper::respuesta_vencida($owner_id);
            }

            /*
             * Sistema en actualización (misión aviso-actualizacion-sistema, 25/11/2026): la credencial es
             * correcta pero no se puede ingresar mientras el estado del dueño sea `actualizando`. Va DESPUÉS de
             * `Auth::attempt` (una credencial inválida se contesta igual que siempre, sin revelar el estado) y
             * ANTES del candado de sesión única (un login cortado no puede tomarlo). El acceso maestro entra por
             * la rama de arriba (`loginLucas`) y no pasa por acá: el humo del pipeline sigue entrando.
             */
            if (ActualizacionDelSistemaHelper::bloquea_el_ingreso(Auth::user())) {
                Auth::logout();

                return ActualizacionDelSistemaHelper::respuesta_marca_de_login();
            }

            /*
             * Sistema bloqueado por administración (misión cobranza-sincronia-y-bloqueo): mismo lugar y mismo motivo
             * que el corte de arriba (después de `Auth::attempt`, antes del candado de sesión única).
             */
            if (SistemaBloqueadoHelper::bloquea_el_ingreso(Auth::user())) {
                $owner_bloqueado = SistemaBloqueadoHelper::owner_id_de(Auth::user());
                Auth::logout();

                return SistemaBloqueadoHelper::respuesta_marca_de_login($owner_bloqueado);
            }
            
            if ($this->checkUserLastActivity()) {

                $user = $this->procesar_login();

                $login = true;

                /**
                 * «El local» del admin (misión el-local-fase-2, 3/11/2026): el negocio entró. Va en esta rama y en
                 * `login_forzado()`, y NO en `procesar_login()`: por ahí pasan también el login maestro (alguien
                 * mirando), el cambio de versión y `forzar_pestana()` (la persona ya estaba adentro). Esos caminos, si
                 * son de verdad, aparecen por `actividad` en el primer request. Es una fila en una tabla, sin red, y
                 * nunca tira una excepción: no puede frenar el login.
                 */
                LocalActividad::login_de($user);

                // Hito de la prueba gratuita (C2): cada ingreso. Cero costo fuera de una instancia de prueba.
                PruebaHitosHelper::emitir('prueba.ingreso', ['user_id' => (int) $user->id, 'via' => 'login'], PruebaHelper::owner_id_de($user));

                Log::info("Usuario {$user->name}, doc: {$user->doc_number} entro desde: ".$request->header('referer'));
            } else {
                $user_last_activity_wait_minutes = $this->getUserLastActivityWaitMinutes(Auth()->user());
                Auth::logout();
                Log::info('no paso user_last_activity');
                $user_last_activity = true;
            }
        } 

        /**
         * Persiste en sesión si hay que omitir sincronización offline en esta sesión.
         */
        session()->put('skip_offline_articles_sync', $skip_offline_articles_sync);

        if ($user) {
            $user->skip_offline_articles_sync = $skip_offline_articles_sync;
            $user->master_login_mode = $this->master_login_mode;
            /**
             * Misión imagenes-catalogo-completo (27/9/2026): la SPA muestra "Buscar imágenes para
             * todo el catálogo" solo en la sesión del acceso maestro. Clave nueva y opcional: un
             * frontend viejo la ignora.
             */
            $user->es_acceso_maestro = $this->is_master_login_activity_bypass_enabled();
            $user->asistente_personal_autorizado = MostradorHelper::maestro_autorizado($request);
            // `user.prueba` (misión prueba-experiencia-empresa): null fuera del modo prueba.
            $this->adjuntar_contexto_de_sesion($user);
        }

        return response()->json([
            'login'                 => $login,
            'user'                  => $user,
            'user_last_activity'    => $user_last_activity,
            'user_last_activity_wait_minutes' => $user_last_activity_wait_minutes,
        ], 200);
    }

    /**
     * Variante de `login()` para el botón "cerrar la otra sesión e ingresar acá": el usuario ya
     * vio el cartel de "cuenta en uso en otro dispositivo" y pidió expulsarlo.
     *
     * A propósito NO pasa por `loginLucas()`: este endpoint es solo para el camino normal de
     * credenciales. El login maestro ya tiene su propia exención del candado
     * (`debe_omitir_candado_de_actividad()`) y no necesita "forzar" nada — si alguien manda el
     * comando maestro acá, se trata como credenciales inválidas.
     *
     * Nunca confía en que el cliente ya validó las credenciales en el intento anterior: vuelve a
     * correr `Auth::attempt()` de cero. Sin esto, cualquiera que supiera el doc_number de otra
     * persona podría expulsar su sesión sin saber la contraseña.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse Misma forma que `login()`.
     */
    function login_forzado(Request $request) {
        $request->session()->forget(MostradorHelper::AUTORIZACION_MAESTRA);

        $login = false;
        $user = null;
        $user_last_activity = false;
        $user_last_activity_wait_minutes = 0;

        if (Auth::attempt(['doc_number' => $request->doc_number,
                           'password' => $request->password], $request->remember)) {

            $auth_user = Auth()->user();

            // Prueba gratuita vencida: mismo 403 que en login() (misión prueba-experiencia-empresa).
            if (PruebaHelper::vencida_para($auth_user)) {
                $owner_id = PruebaHelper::owner_id_de($auth_user);
                Auth::logout();

                return PruebaHelper::respuesta_vencida($owner_id);
            }

            // Sistema en actualización: mismo corte que en login(), antes de tocar el candado del otro dispositivo.
            if (ActualizacionDelSistemaHelper::bloquea_el_ingreso($auth_user)) {
                Auth::logout();

                return ActualizacionDelSistemaHelper::respuesta_marca_de_login();
            }

            // Sistema bloqueado por administración: mismo corte que en login().
            if (SistemaBloqueadoHelper::bloquea_el_ingreso($auth_user)) {
                $owner_bloqueado = SistemaBloqueadoHelper::owner_id_de($auth_user);
                Auth::logout();

                return SistemaBloqueadoHelper::respuesta_marca_de_login($owner_bloqueado);
            }

            /**
             * Libera el candado que tenía tomado el otro dispositivo. Mismo método que ya usan
             * logout() y create_version_session_token() -no hay una segunda forma de liberarlo.
             */
            $this->removeUserLastActivity($auth_user);

            session()->forget(['acceso_soporte_token_id', 'demo_ingreso_token_id']);
            session()->forget($this->master_login_bypass_activity_key);

            if ($this->checkUserLastActivity()) {
                /**
                 * Recién ACÁ, con el candado ya confirmado libre para este login, se avisa al
                 * dispositivo que lo tenía tomado. Adentro del if a propósito: si quedara afuera
                 * del if (emitido siempre que Auth::attempt() dé bien, sin importar el resultado
                 * de este chequeo), una carrera rarísima -otro request retomando el candado justo
                 * entre el removeUserLastActivity() de arriba y este checkUserLastActivity()-
                 * expulsaría al dispositivo viejo IGUAL aunque este login termine fallando, y los
                 * dos dispositivos quedarían afuera.
                 *
                 * Por qué no hace falta preocuparse porque el dispositivo NUEVO reciba su propio
                 * aviso: `InstantBroadcastChannel` (fuera de consola) agenda el despacho real en
                 * `app()->terminating()`, que corre recién después de que esta respuesta ya se
                 * envió -el nuevo dispositivo todavía ni empezó a procesar `res.data.user`, mucho
                 * menos a autenticarse contra `/broadcasting/auth` para poder suscribirse a su
                 * propio canal privado-.
                 */
                $auth_user->notify(new SessionForcedLogoutNotification());

                $user = $this->procesar_login();
                $login = true;
                /** «El local» del admin: mismo aviso que en `login()`, ver el motivo ahí. */
                LocalActividad::login_de($user);
                PruebaHitosHelper::emitir('prueba.ingreso', ['user_id' => (int) $user->id, 'via' => 'login'], PruebaHelper::owner_id_de($user));

                Log::info("Usuario {$user->name}, doc: {$user->doc_number} forzo el ingreso expulsando otro dispositivo, desde: ".$request->header('referer'));
            } else {
                /** Paridad con login(): si por una carrera el candado no queda libre, no dejar la sesión autenticada a medias. */
                Auth::logout();
            }
        }

        session()->put('skip_offline_articles_sync', false);

        if ($user) {
            $user->skip_offline_articles_sync = false;
            $user->master_login_mode = null;
            $user->es_acceso_maestro = false;
            $user->asistente_personal_autorizado = false;
            $this->adjuntar_contexto_de_sesion($user);
        }

        return response()->json([
            'login'                 => $login,
            'user'                  => $user,
            'user_last_activity'    => $user_last_activity,
            'user_last_activity_wait_minutes' => $user_last_activity_wait_minutes,
        ], 200);
    }

    function procesar_login() {

        $user = $this->get_auth_user();

        // Una verificación de soporte no cuenta como un ingreso real del usuario.
        if (!$this->is_master_login_activity_bypass_enabled()) {
            $this->set_login_at($user);
        }

        $user = $this->set_employee_props($user);

        UserHelper::set_sessions($user);

        return $user;
    }


    function set_employee_props($user) {
        if ($user->owner_id) {
            $owner = User::where('id', $user->owner_id)
                            ->withAll()
                            ->first();

            $user->owner_extencions = $owner->extencions;
            $user->owner_configuration = $owner->configuration;
            $user->iva_included = $owner->iva_included;
            $user->ask_amount_in_vender = $owner->ask_amount_in_vender;
            $user->owner = $owner;
            $user->owner->extencions = $owner->extencions;
            // Log::info('set_employee_props para '.$user->name);
            // Log::info('owner_extencions: ');
            // Log::info($user->owner_extencions);
        }
        /*
         * Misión vender-tras-migrar-precio-final (4/11/2026): con esto la SPA sabe, sin el catálogo de
         * listas, que la cuenta tiene la «Precio final» sola y no frena una venta si el catálogo no llega.
         * Clave nueva y opcional: un SPA viejo la ignora.
         */
        $user->solo_lista_precio_final = !is_null(PriceTypeHelper::lista_precio_final_unica($user));

        /*
         * Misión soporte-t241-m78 (consulta de cuentas corrientes limitada a los clientes asignados): si el empleado
         * está limitado, el payload de la sesión lleva la clave `assigned_clients_scope` y los permisos EFECTIVOS
         * (se le agrega `client.index` y se le quitan los de editar/importar/exportar clientes y planes de pago),
         * así la SPA arma menú, ruta y botones con los `can()` de siempre. Es sólo el payload: la relación se
         * reemplaza en memoria y NUNCA se guarda, `permission_empresa_user` no cambia. Quien no está limitado
         * (dueño, administrador, opción apagada, sin el permiso) recibe el payload idéntico al de hoy.
         */
        $effective_permissions = AssignedClientsScopeHelper::effective_permissions_for_session($user);

        if (!is_null($effective_permissions)) {
            $user->setRelation('permissions', $effective_permissions);
            $user->assigned_clients_scope = true;
        }

        return $user;
    }

    function get_auth_user() {
        $user = Auth()->user();
        if ($user) {
            return User::where('id', $user->id)
                        ->withAll()
                        ->first();
        }
        return null;
    }

    function set_login_at($user) {
        $user->login_at = Carbon::now();
        $user->save();
        Log::info('se puso login a '.$user->name.' a las '.$user->login_at->format('d/m/y H'));
    }

    function set_logout_at($user_id) {
        $user = User::find($user_id);
        $user->logout_at = Carbon::now();
        $user->save();
    }

    // function set_sessions($auth_user) {



    //     // Convertimos el user a array seguro (solo lo necesario)

    //     $user_data = (object) $auth_user->attributesToArray();
    //     $user_data->permissions    = $auth_user->permissions;

    //     // Hacemos lo mismo con el owner
    //     $owner = UserHelper::getFullModel();

    //     $owner_data = (object) $owner->attributesToArray();
    //     $owner_data->extencions    = $owner->extencions;

    //     // Log::info('Session ID before: ', session()->all());

    //     session()->put('auth_user', $user_data);
    //     session()->put('owner', $owner_data);

    //     // session([
    //     //     'auth_user' => $user_data,
    //     //     'owner'     => $owner_data,
    //     // ]);

    //     // Log::info('Session ID after: ', session()->all());

    //     // Log::info('set_sessions auth_user:');
    //     // Log::info($auth_user);
    //     // session(['auth_user' => $auth_user, 'owner' => UserHelper::getFullModel()]);
    // }

    /**
     * Crea un token de un solo uso para iniciar sesión en la versión SPA/API destino
     * tras un login válido en otra versión (misma base de datos).
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function create_version_session_token(Request $request)
    {
        if (!Auth::check()) {
            return response()->json(['token' => null], 401);
        }

        /** Usuario autenticado en la versión origen. */
        $auth_user = Auth::user();

        /**
         * Libera el candado de sesión única ACÁ, en la misma request que genera el token de
         * transferencia, y no como efecto colateral del `/logout` que el SPA dispara después
         * (`check_version()` en empresa-spa). Ese `/logout` es un pedido de red aparte que puede
         * no llegar a completarse -corte de red, timeout, la pestaña ya navegó- y hasta ahora era
         * el ÚNICO lugar que soltaba el candado: si fallaba, el usuario quedaba con el
         * session_id de la versión vieja tomado y sin ningún logout exitoso que lo libere.
         *
         * El síntoma reportado por clientes: el login automático en la versión destino fallaba
         * a veces, y al intentar entrar a mano ahí mismo aparecía "cuenta bloqueada, usada en
         * otro dispositivo" -aunque no hubiera ningún otro dispositivo, era la propia sesión
         * vieja que nunca soltó el candado-. Liberándolo acá, el candado queda libre apenas se
         * decide el cambio de versión, sin depender de que nada más después salga bien.
         */
        /**
         * 🔴 Misión acceso-soporte-firmado (30/10/2026): una sesión de acceso de soporte NO libera el candado ni
         * marca `logout_at`. El candado y `logout_at` son del dueño REAL (la sesión de soporte nunca tomó el
         * candado, está eximida), y soltárselo desde acá dejaría entrar a otro dispositivo encima de la sesión
         * que el dueño tiene abierta. Es la misma regla que ya sigue `logout()`.
         *
         * Pendiente conocido: la sesión DESTINO de este cambio de versión se abre como un login normal
         * (el token de transferencia no lleva el marcador de soporte), así que ahí sí tomaría el candado. El
         * acceso de soporte se emite apuntando al frente correcto, por lo que este cambio de versión no
         * debería darse; si se diera, el agente reentra con un acceso nuevo.
         */
        $es_sesion_de_soporte = $this->es_sesion_de_soporte();
        $master_login_bypass = $this->is_master_login_activity_bypass_enabled();
        $preservar_sesion_real = $es_sesion_de_soporte || $master_login_bypass;

        if (!$preservar_sesion_real) {
            $this->removeUserLastActivity($auth_user);
        }

        /**
         * Estado de login maestro de ESTA sesión (origen), leído antes de vaciarla más abajo.
         * Se persiste junto al token para que login_from_version_session_token() lo reproduzca
         * en la API destino.
         *
         * Sin esto, un login maestro que atraviesa la redirección de versión llegaba al otro
         * lado como una sesión cualquiera del usuario real: tomaba su candado de sesión única
         * (en vez de eximirse, como hace login() para un login maestro directo) y disparaba la
         * descarga de artículos offline -exactamente lo que el login maestro básico existe para
         * evitar-, porque la sesión nueva arrancaba de cero sin ningún rastro de que el login
         * que la originó era maestro.
         */
        $skip_offline_articles_sync = (bool) session('skip_offline_articles_sync', false);
        /**
         * Marcador de demo de esta sesión (misión vigencia-token-demo-rojos, 3/11/2026). Viaja con el
         * token porque sin marcador `DemoSessionVigente` no mira nada: la sesión destino sobrevivía a
         * la revocación. Que esté revocada ya lo frenó `demo.session.vigente` en la ruta.
         */
        $demo_ingreso_token_id = session('demo_ingreso_token_id');

        $plain_token = VersionSessionTransferHelper::create_for_user(
            $auth_user->id,
            $master_login_bypass,
            $skip_offline_articles_sync,
            $demo_ingreso_token_id
        );

        /**
         * Y acá mismo se CIERRA la sesión del frente origen, en esta misma request. Va después
         * de emitir el token porque el token se emite para el usuario autenticado: primero se
         * genera, después se cierra.
         *
         * Por qué acá y no en el `/logout` que el SPA dispara a continuación: ese `/logout` es
         * otro pedido de red, lo hace best-effort y con `.catch()` silencioso, y redirige igual
         * aunque falle. O sea que hasta ahora la sesión del origen podía quedar ABIERTA sin que
         * nada lo denunciara. Y eso importa justo cuando más duele: si el login automático en el
         * frente destino falla, el usuario vuelve al origen a entrar a mano y se encuentra con
         * una sesión colgada -y su propio candado tomado- en vez de la pantalla de login. Con el
         * cierre acá, el usuario siempre puede entrar a mano en el origen, sin depender de que
         * un segundo pedido llegue a destino.
         *
         * Se sigue exactamente el mismo procedimiento que `logout()` en este archivo -las mismas
         * claves de sesión, el mismo orden- para que no queden dos formas distintas de cerrar
         * sesión que después se desincronicen. Lo único que no se repite es
         * `removeUserLastActivity()`, que ya corrió más arriba.
         *
         * 🔴 La forma de la respuesta NO cambia: sigue siendo `{token: <string|null>}` con 200.
         * Es un contrato con empresa-spa y un SPA viejo tiene que seguir leyendo `res.data.token`
         * igual; lo único que se agrega es un efecto de lado.
         */
        if (!$preservar_sesion_real) {
            $this->set_logout_at($auth_user->id);
        }

        session()->forget('acceso_soporte_token_id');
        session()->forget($this->master_login_bypass_activity_key);
        session()->forget('skip_offline_articles_sync');
        session()->forget('session_id');
        session()->forget('auth_user');
        session()->forget('owner');

        if ($master_login_bypass) {
            Auth::guard('web')->logoutCurrentDevice();
        } else {
            Auth::logout();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['token' => $plain_token], 200);
    }

    /**
     * Consume un token de transferencia e inicia sesión web en la API destino.
     *
     * @param Request $request Debe incluir `token` (string).
     * @return \Illuminate\Http\JsonResponse Misma forma que `login`.
     */
    public function login_from_version_session_token(Request $request)
    {
        $request->session()->forget(MostradorHelper::AUTORIZACION_MAESTRA);

        $login = false;
        $user = null;
        $user_last_activity = false;
        $user_last_activity_wait_minutes = 0;

        /** Token enviado por el SPA destino desde el query string. */
        $plain_token = trim((string) $request->input('token', ''));

        /** Datos del token, o null si expiró o ya se usó. */
        $transfer = VersionSessionTransferHelper::consume($plain_token);

        if ($transfer) {
            /** Modelo a autenticar en esta API. */
            $candidate = User::find($transfer['user_id']);

            /**
             * La sesión destino sigue siendo de demo: la revocación la corta igual que a la de
             * origen (misión vigencia-token-demo-rojos, 3/11/2026).
             */
            $es_transferencia_de_demo = !empty($transfer['demo_ingreso_token_id']);

            /**
             * El token se emitió con la demo vigente y la revocaron antes de consumirlo (dura 5 minutos):
             * no se abre sesión. Sale por el mismo `login: false` de un token vencido, que la SPA ya maneja.
             */
            if ($es_transferencia_de_demo && !DemoIngresoTokenHelper::sesion_demo_vigente($transfer['demo_ingreso_token_id'])) {
                $candidate = null;
            }

            if ($candidate) {
                Auth::login($candidate, false);

                /*
                 * Sistema en actualización: la transferencia de sesión entre versiones también es un ingreso y
                 * se corta igual que login(). La transferencia del acceso maestro (`master_login_bypass`) no:
                 * es la que usa el humo del pipeline.
                 */
                if (!$transfer['master_login_bypass'] && ActualizacionDelSistemaHelper::bloquea_el_ingreso($candidate)) {
                    Auth::logout();

                    return ActualizacionDelSistemaHelper::respuesta_marca_de_login();
                }

                // Sistema bloqueado por administración: la transferencia entre versiones también se corta (salvo el acceso maestro).
                if (!$transfer['master_login_bypass'] && SistemaBloqueadoHelper::bloquea_el_ingreso($candidate)) {
                    $owner_bloqueado = SistemaBloqueadoHelper::owner_id_de($candidate);
                    Auth::logout();

                    return SistemaBloqueadoHelper::respuesta_marca_de_login($owner_bloqueado);
                }

                if ($es_transferencia_de_demo) {
                    session()->put('demo_ingreso_token_id', $transfer['demo_ingreso_token_id']);
                }

                if ($transfer['master_login_bypass']) {
                    /**
                     * Reproduce acá la misma rama maestra de login(): la sesión destino queda
                     * eximida del candado de sesión única (debe_omitir_candado_de_actividad())
                     * sin pasar por checkUserLastActivity(), igual que un login maestro directo.
                     * Sin esto, cada redirección de un login maestro tomaría el candado del
                     * cliente real en la versión destino.
                     */
                    session()->forget(['acceso_soporte_token_id', 'demo_ingreso_token_id']);
                    session()->put($this->master_login_bypass_activity_key, true);
                    session()->put('skip_offline_articles_sync', $transfer['skip_offline_articles_sync']);

                    $user = $this->procesar_login();
                    $login = true;
                    Log::info(
                        'Login maestro por transferencia de version para user_id: '.$transfer['user_id']
                        .' desde referer: '.$request->header('referer')
                    );
                } else {
                    session()->forget($this->master_login_bypass_activity_key);
                    session()->put('skip_offline_articles_sync', $transfer['skip_offline_articles_sync']);

                    /**
                     * Una demo está eximida del candado (`debe_omitir_candado_de_actividad()`), y
                     * `checkUserLastActivity()` no mira eso: sin este corte el lead se quedaría
                     * afuera si otra sesión tiene el candado tomado.
                     */
                    if ($es_transferencia_de_demo || $this->checkUserLastActivity()) {
                        $user = $this->procesar_login();
                        $login = true;
                        Log::info(
                            'Login por transferencia de version para user_id: '.$transfer['user_id']
                            .' desde referer: '.$request->header('referer')
                        );
                    } else {
                        $user_last_activity_wait_minutes = $this->getUserLastActivityWaitMinutes(Auth::user());
                        Auth::logout();
                        $user_last_activity = true;
                    }
                }

                /**
                 * El SPA destino usa este `user` DIRECTO -App.vue lo pasa a setUser() sin pasar
                 * por un auth/me aparte-, así que el flag tiene que viajar acá mismo, igual que
                 * ya hace login() para un login directo.
                 */
                if ($user) {
                    $user->skip_offline_articles_sync = $transfer['skip_offline_articles_sync'];
                    // Mismo flag que login() y get_user() (misión imagenes-catalogo-completo): el
                    // SPA destino usa este `user` directo, sin pasar por auth/me.
                    $user->es_acceso_maestro = $this->is_master_login_activity_bypass_enabled();
                    $user->asistente_personal_autorizado = MostradorHelper::maestro_autorizado($request);
                    // Mismo flag que get_user(): el SPA destino usa este `user` directo y con él
                    // decide si muestra el panel de la demo.
                    $user->es_sesion_demo = $this->es_sesion_de_demo_para_el_spa();
                    $this->adjuntar_contexto_de_sesion($user);
                }
            }
        }

        return response()->json([
            'login' => $login,
            'user' => $user,
            'user_last_activity' => $user_last_activity,
            'user_last_activity_wait_minutes' => $user_last_activity_wait_minutes,
        ], 200);
    }

    public function logout(Request $request) {
        /**
         * Usuario autenticado en el guard web antes de destruir la sesión Laravel.
         */
        $auth_user = Auth::user();

        /**
         * ¿Es un acceso de soporte de un solo uso? Se mira ANTES de vaciar la sesión, más abajo.
         *
         * 🔴 El candado de sesión única (`session_id`/`last_activity`) y `logout_at` son del dueño REAL, no
         * de esta sesión: la de soporte nunca tomó el candado (está eximida, ver
         * `debe_omitir_candado_de_actividad()`). Si el logout de soporte lo liberara, cerrar la sesión del
         * agente le soltaría el candado a la sesión que el dueño tiene abierta en su caja, y otro
         * dispositivo podría entrar encima de él; y `logout_at` le mentiría diciendo que el dueño cerró
         * sesión a esa hora.
         */
        $es_sesion_de_soporte = $this->es_sesion_de_soporte();
        $es_sesion_maestra = $this->is_master_login_activity_bypass_enabled();

        /**
         * Libera el lock de sesión única para que el mismo u otro dispositivo
         * pueda volver a iniciar sesión de inmediato tras cerrar sesión.
         */
        if ($auth_user && !$es_sesion_de_soporte && !$es_sesion_maestra) {
            $this->removeUserLastActivity($auth_user);
            $this->set_logout_at($auth_user->id);
        }

        /**
         * «El local» del admin (misión el-local-fase-2, 3/11/2026): el login maestro, la demo y el soporte no son el
         * comercio yéndose. Se mira ANTES de vaciar la sesión, que es de donde sale. `create_version_session_token()` no
         * emite a propósito: cambiar de versión no es irse, y el `/logout` que la SPA manda después ya llega sin usuario.
         */
        if ($auth_user && !$this->debe_omitir_candado_de_actividad()) {
            LocalActividad::de_la_persona('logout', $auth_user);
        }

        /** Limpia flags y datos cacheados en sesión PHP. */
        session()->forget('acceso_soporte_token_id');
        session()->forget($this->master_login_bypass_activity_key);
        session()->forget('skip_offline_articles_sync');
        session()->forget('session_id');
        session()->forget('auth_user');
        session()->forget('owner');

        if ($es_sesion_maestra) {
            // Cerrar la sesión maestra tampoco invalida el «Recordarme» del dispositivo real.
            Auth::guard('web')->logoutCurrentDevice();
        } else {
            Auth::logout();
        }

        /**
         * Invalida la sesión Laravel y regenera el token CSRF para que el próximo
         * login no arrastre cookies ni `session_id` de la sesión anterior.
         */
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response(null, 200);
    }

    public function get_user() {
        /**
         * Se evita escribir last_activity/session_id cuando la sesión no tiene que ocupar el
         * candado de sesión única: el login maestro (acceso de soporte), el ingreso a la demo
         * por magic link y el acceso de soporte de un solo uso (token firmado por el admin).
         * Ver `debe_omitir_candado_de_actividad()`.
         */
        if ($this->debe_omitir_candado_de_actividad()) {
            $user = UserHelper::getFullModel(false);
            $user = $this->set_employee_props($user);
            $user->skip_offline_articles_sync = (bool) session('skip_offline_articles_sync', false);
            /**
             * Marcador de sesion de demo (mision 52). Va en las DOS ramas de este metodo: esta
             * es la del bypass de login maestro, que es justo la que menos se prueba.
             */
            $user->es_sesion_demo = $this->es_sesion_de_demo_para_el_spa();
            /**
             * Marcador de acceso de soporte (misión acceso-soporte-firmado). Va en las DOS ramas, y
             * esta es la que realmente lo recibe: la sesión de soporte está eximida del candado. Clave
             * nueva y opcional: un SPA viejo la ignora.
             */
            $user->es_sesion_soporte = $this->es_sesion_de_soporte();
            $user->asistente_personal_autorizado = MostradorHelper::maestro_autorizado(request());
            /**
             * Si la sesión entró por el login maestro (misión imagenes-catalogo-completo): con
             * esto la SPA muestra "Buscar imágenes para todo el catálogo". Va en las DOS ramas.
             * Una sesión de soporte NO es acceso maestro: esto da false para ella.
             */
            $user->es_acceso_maestro = $this->is_master_login_activity_bypass_enabled();
            // `user.prueba` (misión prueba-experiencia-empresa, 3/11/2026): null fuera del modo prueba.
            $this->adjuntar_contexto_de_sesion($user);
            UserHelper::set_sessions($user);
            return response()->json(['user' => $user], 200);
        }

        if ($this->checkUserLastActivity()) {
            // $user = UserHelper::user(false);
            $user = UserHelper::getFullModel(false);
            $user = $this->set_employee_props($user);
            /**
             * Reinyecta el flag de sesión para que el frontend mantenga el comportamiento.
             */
            $user->skip_offline_articles_sync = (bool) session('skip_offline_articles_sync', false);
            /**
             * Marcador de sesion de demo (mision 52), con el mismo patron que la linea de arriba.
             *
             * Viaja aca y no en una llamada propia porque esta respuesta el arranque YA la paga
             * para todos los usuarios (App.vue despacha auth/me), asi que el costo es cero: ni un
             * request ni una query mas --session()->has() lee la sesion que este request ya
             * cargo--. Y sobrevive al F5 por construccion, porque la fuente es la cookie de
             * sesion y no una variable de JavaScript.
             */
            $user->es_sesion_demo = $this->es_sesion_de_demo_para_el_spa();
            // Marcador de acceso de soporte (misión acceso-soporte-firmado), en las DOS ramas. Hoy acá
            // da siempre false (la sesión de soporte entra por la rama eximida de arriba), pero se
            // calcula igual en vez de fijarlo, por lo mismo que `es_acceso_maestro` más abajo.
            $user->es_sesion_soporte = $this->es_sesion_de_soporte();
            // Mismo flag que la rama de arriba (misión imagenes-catalogo-completo). Hoy acá da
            // siempre false (el maestro entra por la rama de arriba), pero se calcula igual en vez
            // de fijarlo: si mañana cambia la condición de esa rama, el flag sigue diciendo la verdad.
            $user->es_acceso_maestro = $this->is_master_login_activity_bypass_enabled();
            $user->asistente_personal_autorizado = false;
            // `user.prueba` (misión prueba-experiencia-empresa, 3/11/2026): null fuera del modo prueba.
            $this->adjuntar_contexto_de_sesion($user);
            UserHelper::set_sessions($user);
            return response()->json(['user' => $user], 200);
        }

        /**
         * 🔴 Misión candado-sesion-por-pestana (19/9/2026): antes de devolver el 403 plano, se
         * distingue el motivo real. `Auth::check()` acá SIEMPRE es true -si no lo fuera, el
         * middleware `auth:sanctum` del grupo de rutas ya habría cortado antes de llegar a este
         * método-, así que el 403 de abajo nunca significa "sin sesión": significa "el candado
         * de sesión única lo tiene otra pestaña o dispositivo".
         *
         * Cuando la fila que tiene tomado el candado es la MISMA sesión Laravel (mismo
         * navegador, otra pestaña -ver AuthHelper::es_misma_sesion_otra_pestana()-), el frontend
         * no tiene ninguna contraseña que pedir de nuevo: por eso viaja la clave nueva y
         * opcional `misma_sesion_otra_pestana`, que un consumidor viejo de este endpoint
         * simplemente ignora.
         */
        $response = ['user' => null];
        if ($this->es_misma_sesion_otra_pestana()) {
            $response['misma_sesion_otra_pestana'] = true;
        }
        return response()->json($response, 403);
    }

    /**
     * ¿El candado que rechazó el `get_user()` de arriba pertenece a este MISMO navegador (otra
     * pestaña), y no a un dispositivo distinto? Delega a AuthHelper con el mismo patrón
     * defensivo (`class_exists`/`method_exists`) que `checkUserLastActivity()` de más abajo,
     * porque este controller es compartido entre proyectos y no todos tienen AuthHelper con
     * este método.
     *
     * @return bool
     */
    function es_misma_sesion_otra_pestana() {
        if (class_exists('App\Http\Controllers\Helpers\AuthHelper')) {
            $auth_helper = new \App\Http\Controllers\Helpers\AuthHelper();
            if (method_exists($auth_helper, 'es_misma_sesion_otra_pestana')) {
                $user = Auth()->user();
                if ($user) {
                    return $auth_helper->es_misma_sesion_otra_pestana($user);
                }
            }
        }
        return false;
    }

    /**
     * Pestaña nueva del mismo navegador, ya logueado, que perdió el candado estricto de
     * sesión (owner con `bloquear_pestanas_duplicadas` activo) reclama la sesión para sí.
     *
     * Distinto de `login_forzado()`: acá NO hay contraseña que pedir -la cookie de Laravel ya
     * demostró quién es, `auth:sanctum` ya autenticó el request antes de llegar acá-, así que
     * no se vuelve a correr `Auth::attempt()`. El mecanismo para "ganar" el candado es el mismo
     * que ya usa `login_forzado()`: liberar lo que tiene tomado la otra pestaña
     * (`removeUserLastActivity()`) y volver a correr `checkUserLastActivity()`, que en la
     * siguiente vuelta entra por la rama de "candado libre" y guarda el `X-Tab-Id` de ESTA
     * pestaña (mandado por el mismo interceptor de axios que ya viaja en todas las requests).
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse Misma forma que login()/login_forzado().
     */
    function forzar_pestana(Request $request) {
        $login = false;
        $user = null;
        $user_last_activity = false;
        $user_last_activity_wait_minutes = 0;

        $auth_user = Auth()->user();

        /**
         * Una sesión de soporte (acceso-soporte-firmado) NUNCA reclama el candado: este método libera el del
         * dueño real, lo toma para sí y encima avisa a su pestaña que se cierre. La SPA solo lo ofrece tras el
         * 403 de `get_user()` que una sesión de soporte jamás recibe (entra por la rama eximida), pero la ruta
         * existe y alcanza con llamarla a mano. Se contesta como un rechazo normal (`login: false`) sin tocar nada.
         */
        if ($auth_user && $this->es_sesion_de_soporte()) {
            $auth_user = null;
        }

        if ($auth_user) {
            $this->removeUserLastActivity($auth_user);

            if ($this->checkUserLastActivity()) {
                /**
                 * Avisa a la pestaña vieja que se cierra -mismo broadcast y mismo canal privado
                 * que ya usa login_forzado() para expulsar al dispositivo anterior-.
                 */
                $auth_user->notify(new SessionForcedLogoutNotification());

                $user = $this->procesar_login();
                $login = true;
                Log::info("Usuario {$user->name}, doc: {$user->doc_number} tomo esta pestaña expulsando la otra, desde: ".$request->header('referer'));
            }
        }

        if ($user) {
            $user->skip_offline_articles_sync = false;
            $user->master_login_mode = null;
            $this->adjuntar_contexto_de_sesion($user);
        }

        return response()->json([
            'login'                 => $login,
            'user'                  => $user,
            'user_last_activity'    => $user_last_activity,
            'user_last_activity_wait_minutes' => $user_last_activity_wait_minutes,
        ], 200);
    }

    /**
     * Informa si la sesión actual está en modo bypass de lock de actividad.
     *
     * @return bool
     */
    function is_master_login_activity_bypass_enabled() {
        return (bool) session($this->master_login_bypass_activity_key, false);
    }

    /**
     * Informa si la sesión actual entró a una demo por magic link.
     *
     * La fuente es el marcador que deja `DemoIngresoController::store()` después de regenerar la
     * sesión. Es el mismo que ya se usa para `es_sesion_demo` en `get_user()`: sobrevive al F5
     * porque vive en la cookie de sesión y no en una variable de JavaScript.
     *
     * Sigue siendo TRUE en una prueba gratuita: es lo que hace que esa sesión no tome el candado de
     * sesión única (`debe_omitir_candado_de_actividad()`). Lo que se le anuncia al SPA es otra cosa:
     * ver `es_sesion_de_demo_para_el_spa()`.
     *
     * @return bool
     */
    function es_sesion_de_demo() {
        return session()->has('demo_ingreso_token_id');
    }

    /**
     * El valor de `es_sesion_demo` que viaja al SPA (4/11/2026, misión prueba-defectos-asistente-y-vender).
     *
     * 🔴 En una PRUEBA GRATUITA (`FOR_USER=prueba`) da siempre false. La prueba entra por el mismo link
     * mágico que una demo, así que su sesión lleva el marcador y el SPA montaba «Tu asistente de la demo»
     * y la guía de videos de un lead. Ese chat vive en el admin y solo atiende a un lead de demo: para una
     * prueba contestaba 503 en cada intento, y con texto de demo. El marcador de la sesión se conserva (el
     * corte por revocación de DemoSessionVigente, el candado de sesión y los hitos de la prueba lo siguen
     * usando); lo que se apaga es lo que se le ANUNCIA al SPA.
     *
     * @return bool
     */
    function es_sesion_de_demo_para_el_spa() {
        if (PruebaHelper::puede_haber_prueba()) {
            return false;
        }

        return $this->es_sesion_de_demo();
    }

    private function adjuntar_contexto_de_sesion(User $user): void
    {
        $user->es_sesion_soporte = $this->es_sesion_de_soporte();
        PruebaHelper::adjuntar_resumen($user);
        // Las pruebas conservan user.prueba.primer_recorrido. Un alta paga no activa ese modo.
        if (!PruebaHelper::puede_haber_prueba()) {
            $tour = PrimerRecorridoHelper::enabled_tour($user, request());
            if ($tour !== null) {
                $user->primer_recorrido = PrimerRecorridoHelper::resumen($tour);
            }
        }
        $user->robotito_soporte_habilitado = SupportTourService::sesion_web_propia(request(), $user, true);
        // Recap anual (misión recap-anual-link, contrato C3): {year, url} o null; sólo el dueño real, sin pedidos HTTP.
        $user->recap_anual = AnnualRecapHelper::pending_for_session($user, request());
    }

    /**
     * Informa si la sesión actual es un acceso de soporte de un solo uso (misión acceso-soporte-firmado,
     * 30/10/2026).
     *
     * La fuente es el marcador `acceso_soporte_token_id` que deja `AccesoSoporteController::canjear()` después
     * de regenerar la sesión, con el mismo patrón que `es_sesion_de_demo()`: vive en la cookie de sesión, así
     * que sobrevive al F5 y a un `auth/me` posterior.
     *
     * 🔴 NO es lo mismo que el login maestro: esta sesión NO lleva la clave
     * `master_login_bypass_user_last_activity`, y por lo tanto `es_acceso_maestro` da false.
     *
     * @return bool
     */
    function es_sesion_de_soporte() {
        return session()->has('acceso_soporte_token_id');
    }

    /**
     * Informa si esta sesión tiene que OMITIR el candado de sesión única.
     *
     * Son tres casos, y por motivos distintos:
     *
     * 1. **Login maestro.** El acceso de soporte no puede ocupar la sesión única del cliente:
     *    si la ocupara, entrar a mirar un problema dejaría al cliente afuera de su propio sistema.
     *
     * 2. **Ingreso a la demo por magic link.** 🔴 Sin esto, un lead con su link válido puede
     *    recibir la pantalla de login sin ninguna explicación y sin forma de destrabarlo.
     *    Medido el 26/8/2026 contra producción: `POST /api/demo/ingreso` devolvía 200 {"ok":true}
     *    —el token validaba bien— y el `GET /api/user` siguiente devolvía 403, 6 de 6 veces,
     *    porque otra sesión tenía el candado tomado. Alcanza con que Lucas tenga la demo abierta.
     *
     *    Es seguro eximirla porque la cuenta de demo no es la de un cliente real: cada instancia
     *    tiene su propia base y su propio usuario, con `migrate:fresh` entre turno y turno, y un
     *    solo token vigente por usuario. Es una cuenta descartable por turno, pensada para que
     *    entre quien tenga el token.
     *
     *    Decisión de Lucas del 26/8/2026, con la alternativa sobre la mesa: se descartó que el
     *    magic link se robara el candado ("el último que entra manda") porque expulsaría a Lucas
     *    de la demo justo mientras acompaña la llamada del lead.
     *
     * 3. **Acceso de soporte de un solo uso** (misión acceso-soporte-firmado, 30/10/2026). El agente
     *    (Claude Code, Codex) entra como el DUEÑO del comercio con un token que emitió el admin. Si esa
     *    sesión tomara el candado, el dueño real vería «tu cuenta está siendo utilizada en otro
     *    dispositivo» en su propio sistema mientras el agente mira un problema: es el mismo motivo que
     *    eximió al login maestro, y el mismo patrón que se le sumó a la demo. Alcanza con NO escribir
     *    `session_id`/`last_activity` (que es lo que hace `get_user()` en la rama eximida) para que el
     *    dueño no note nada. Va por su propio marcador (`acceso_soporte_token_id`) y NO por la clave del
     *    login maestro: así la sesión de soporte no hereda `es_acceso_maestro` (mínimo privilegio) y el
     *    login maestro queda exactamente como estaba.
     *
     * 🔴 El candado sigue valiendo IGUAL para el login normal, que es donde protege de verdad:
     * un cliente real con sesiones concurrentes. Esta exención no toca ese camino.
     *
     * @return bool
     */
    function debe_omitir_candado_de_actividad() {
        return $this->is_master_login_activity_bypass_enabled()
            || $this->es_sesion_de_demo()
            || $this->es_sesion_de_soporte();
    }

    public function loginLucas($request) {
        /** Normaliza el valor ingresado en doc_number para detectar comandos maestros. */
        $doc_number = trim((string) $request->doc_number);
        // Alias compatible: también se acepta el nombre del modo que devuelve la API.
        $doc_number = preg_replace('/loginlucas_full$/i', 'loginlucas full', $doc_number);
        $doc_number_lower = strtolower($doc_number);

        /** Guarda el texto previo al comando para intentar login por documento. */
        $prefixed_doc_number = null;
        $is_login_command = false;
        $is_login_full_command = false;

        /**
         * Compatibilidad:
         * - "loginlucas"
         * - "loginlucas full"
         * - "<cualquier texto> loginlucas"
         * - "<cualquier texto> loginlucas full"
         */
        if (
            $doc_number_lower === 'loginlucas'
            || substr($doc_number_lower, -11) === ' loginlucas'
        ) {
            $is_login_command = true;
            /** Extrae el posible documento escrito antes de "loginlucas". */
            if ($doc_number_lower !== 'loginlucas') {
                $prefixed_doc_number = trim(substr($doc_number, 0, -11));
            }
        }

        if (
            $doc_number_lower === 'loginlucas full'
            || substr($doc_number_lower, -16) === ' loginlucas full'
        ) {
            $is_login_full_command = true;
            /** Extrae el posible documento escrito antes de "loginlucas full". */
            if ($doc_number_lower !== 'loginlucas full') {
                $prefixed_doc_number = trim(substr($doc_number, 0, -16));
            }
        }

        if ($is_login_command || $is_login_full_command) {
            /** Define modo para usarlo luego en login() y respuesta al frontend. */
            if ($is_login_full_command) {
                $this->master_login_mode = 'login_full';
            } else {
                $this->master_login_mode = 'login';
            }

            /**
             * Si hay texto previo al comando, lo interpreta como doc_number preferido.
             * Si no existe usuario para ese documento, mantiene el fallback histórico.
             */
            $user = null;
            if (!empty($prefixed_doc_number)) {
                $user = User::where('doc_number', $prefixed_doc_number)->first();
            }

            if (!$user) {
                $user = User::whereNull('owner_id')->first();
            }

            /** Evita errores cuando no hay usuarios aptos para login maestro. */
            if (!$user) {
                Log::warning('loginLucas sin usuario candidato para autenticar.');
                return false;
            }

            // El usuario ya está resuelto. Pasar por Auth::attempt requeriría cambiarle
            // la contraseña y podía dejarla alterada si fallaba el pedido.
            Auth::guard('web')->login($user, false);
            $this->documento_login_maestro = $prefixed_doc_number;
            Log::info('Login maestro iniciado', ['user_id' => $user->id]);

            return true;
        }
        return false;
    }

    function checkUserLastActivity() {
        if (class_exists('App\Http\Controllers\Helpers\AuthHelper')) {
            $auth_helper = new \App\Http\Controllers\Helpers\AuthHelper();
            if (method_exists($auth_helper, 'checkUserLastActivity')) {
                return $auth_helper->checkUserLastActivity();
            }
        }
        return true;
    }

    /**
     * Delega la liberación del lock de sesión única al AuthHelper.
     *
     * @param User|null $user Usuario cuya sesión única debe liberarse.
     * @return void
     */
    function removeUserLastActivity($user = null) {
        if (!$user) {
            $user = Auth()->user();
        }

        if (!$user) {
            return;
        }

        if (class_exists('App\Http\Controllers\Helpers\AuthHelper')) {
            $auth_helper = new \App\Http\Controllers\Helpers\AuthHelper();
            if (method_exists($auth_helper, 'removeUserLastActivity')) {
                return $auth_helper->removeUserLastActivity($user);
            }
        }
    }

    function getUserLastActivityWaitMinutes($user = null) {
        if (!$user) {
            return 0;
        }

        if (class_exists('App\Http\Controllers\Helpers\AuthHelper')) {
            $auth_helper = new \App\Http\Controllers\Helpers\AuthHelper();
            if (method_exists($auth_helper, 'get_remaining_wait_minutes')) {
                return $auth_helper->get_remaining_wait_minutes($user);
            }
        }

        return 0;
    }

}
