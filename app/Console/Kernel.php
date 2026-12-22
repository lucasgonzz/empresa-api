<?php

namespace App\Console;

use App\Http\Controllers\Helpers\DemoTrackingConfigHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\combo\ComboCalculadoEsquemaHelper;
use App\Models\AiArchivo;
use App\Models\AiMessage;
use App\Models\Combo;
use App\Models\DimensionSearchRun;
use App\Models\ExportHistory;
use App\Models\ImportHistory;
use App\Models\MercadoPagoQrCobro;
use App\Models\PlatformConnector;
use App\Models\SyncToMeliArticle;
use App\Models\SyncToTNArticle;
use App\Models\User;
use App\Services\CupoEmbeddingsDePrueba;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * En producción debe existir un único cron cada minuto:
     *   * * * * * cd /ruta/empresa-api && php artisan schedule:run >> /dev/null 2>&1
     *
     * 🔴 Regla del schedule (misión actualizar-sin-el-vps, 9/9/2026): CERO procesos nuevos cuando
     * no hay nada que hacer. Cada comando que el scheduler dispara es un `php artisan` aparte, y
     * arrancar Laravel son 0,3-0,5 s de CPU; en el VPS, con 17 instancias, eran ~80 arranques por
     * minuto (entre medio núcleo y uno, permanente) para que casi todos salieran en su primera
     * línea. Por eso los comandos de cada minuto llevan un `->when()` que decide ADENTRO del
     * proceso de schedule:run (que ya está booteado) si hay trabajo, y recién ahí se paga el
     * arranque. Para quien sí tiene trabajo el comportamiento es exactamente el de antes.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // Sin masivas pendientes no arranca otro PHP por negocio y minuto.
        $schedule->command('masivas:reanudar-pendientes')->everyMinute()->withoutOverlapping(5)->runInBackground()
            ->when(function () {
                return $this->gate_de_datos(function () {
                    return \App\Http\Controllers\Helpers\masivas\EjecucionPorTandasHelper::hay_pendientes();
                });
            });

        $schedule->command('serper:sincronizar-consumo')->everyMinute()->withoutOverlapping(5)->runInBackground()
            ->when(function () {
                try {
                    return \Illuminate\Support\Facades\Schema::hasTable('serper_usage_events')
                        && \App\Models\SerperUsageEvent::where('user_id', (int) config('app.USER_ID'))->whereNull('synced_at')->exists();
                } catch (\Throwable $e) {
                    return false;
                }
            });

        // Horario editado en el sistema (misión agente-empleados-horario-laboral): sólo si quedó algo sin confirmar.
        $schedule->command('horarios:enviar-al-admin')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()
            ->when(function () {
                return $this->gate_de_datos(function () {
                    return \App\Services\BusinessHoursAdminSync::hay_para_enviar();
                });
            });

        // «El local» del admin (misión el-local-fase-2, 3/11/2026): sin eventos, sin clave o en pausa no arranca nada.
        $schedule->command('local:enviar-actividad')->everyMinute()->withoutOverlapping(5)->runInBackground()
            ->when(function () {
                return \App\Services\LocalActividad::hay_para_enviar();
            });

        // Procesa la cola de jobs hasta vaciarla (reemplaza cron directo de queue:work.
        // Nota: no usar ['--stop-when-empty' => true]; Laravel lo serializa como --stop-when-empty="1"
        // y Symfony rechaza ese flag (no acepta valor), el worker falla sin procesar jobs.
        // withoutOverlapping(75) previene que el scheduler arranque un segundo worker en paralelo
        // mientras uno anterior todavía está procesando jobs pesados (timeout = 60 min = 3600 seg).
        // El margen de 75 min asegura que el anterior haya terminado antes de que se permita uno nuevo.
        //
        // Solo en shared hosting. En el VPS la cola la maneja supervisor, con un queue:work de larga
        // vida por instancia; si el scheduler ademas programara el suyo, quedarian dos workers
        // compitiendo por los mismos jobs. La instancia se identifica por VPS=true en su .env, la
        // misma variable que ya usa config/filesystems.php para decidir el prefijo /public de los
        // archivos. El default false de env('VPS') deja intacto el comportamiento de toda instancia
        // que no la declare, que es el caso de todas las del shared.
        //
        // Y un segundo interruptor, independiente del anterior: QUEUE_SCHEDULER_WORKER (config
        // queue.scheduler_worker, misión actualizar-sin-el-vps). Apaga este worker en cualquier
        // instancia que ya tenga otro consumidor de la cola, sin depender de que VPS esté declarada
        // — es lo que se va a setear en false en las instancias del VPS. Default true: el shared
        // hosting, donde este worker es lo ÚNICO que procesa la cola, sigue igual.
        //
        // Dos colas, no una (misión colas-excel-asistente, 21/9/2026): 'default' (asistente de IA,
        // sync a Tienda Nube/Meli, notificaciones — todo lo liviano) y 'excel' (import/export de
        // catálogo: ProcessArticleChunk, los export de artículos/proveedores/clientes, etc. — jobs
        // con timeout de 600 a 3600 segundos). Antes de este cambio, un Excel grande retenía el
        // único worker y el asistente esperaba detrás (documentado desde el 17/9 en el docblock de
        // RunExcelAnalysisJob, sin resolver hasta ahora). Los jobs pesados eligen su cola seteando
        // la propiedad $queue en su propio constructor (uno por clase, en app/Jobs/) — 🔴 NO con un
        // método viaQueue(): ese hook de Laravel solo existe para event listeners en cola
        // (Illuminate\Events\Dispatcher), nunca se invoca para Jobs despachados con dispatch(),
        // Bus::chain() ni Bus::batch() — un primer intento con viaQueue() quedó como código muerto
        // hasta que el chequeo de esta misma misión lo encontró leyendo Illuminate\Bus\Dispatcher
        // (pushCommandToQueue() lee $command->queue directamente) y verificándolo con tinker contra
        // el Laravel real instalado. Acá solo hace falta el segundo consumidor.
        //
        // 🔴 Las DOS líneas llevan runInBackground(): sin eso, la primera bloquea el proceso de
        // schedule:run entero (síncrono) hasta vaciar 'default', incluido cualquier job largo que
        // quedara ahí por error — y de paso retrasaba el arranque de la segunda línea. Con
        // runInBackground() en las dos, arrancan en paralelo cada minuto y ninguna bloquea al resto
        // del schedule. Es un cambio de comportamiento real de la línea que ya existía, no solo un
        // agregado — está pensado a propósito, no es un descuido.
        //
        // En el VPS esto no se agenda (la condición de abajo da false): el $queue de cada job queda
        // en null con VPS=true, así que todo sigue yendo a 'default', la única cola que el
        // supervisor de cada cliente ya consume hoy. Separar también ahí requeriría tocar la config
        // de supervisor de 21+ clientes en producción — cambio de infraestructura aparte, fuera del
        // alcance de esta misión.
        if (! config('app.VPS') && config('queue.scheduler_worker')) {
            $schedule->command('queue:work --stop-when-empty')
                ->everyMinute()
                ->withoutOverlapping(75)
                ->runInBackground();

            /*
             * 🔴 --memory y --max-time (misión importacion-excel-motor-rapido, 24/9/2026). Sin
             * --memory, el worker usa el tope por defecto de Laravel (128 MB) y un lote de la
             * importación de Excel pasa de 250 MB: al terminar CADA lote el worker ve la memoria
             * "excedida" y se va, y el lote siguiente espera al próximo minuto del scheduler.
             * Medido el 24/9/2026 con 30.000 filas: un lote de 1.000 tarda ~20 s y después la cola
             * quedaba parada hasta el minuto siguiente, o sea que el reloj de pared lo ponía el
             * scheduler y no el motor (30 lotes = 30 minutos). 512 es el mismo tope que usa el
             * supervisor del VPS (migrar-cliente). --max-time=1200 hace que el worker se vaya solo
             * entre dos jobs a los 20 minutos, lejos del SIGKILL de Hostinger a los 30 (ver
             * cc-cron.sh): nunca se lo mata a mitad de un lote, y el minuto siguiente arranca
             * otro. Sólo en esta cola: la 'default' tiene jobs livianos.
             */
            $schedule->command('queue:work --queue=excel --stop-when-empty --memory=512 --max-time=1200')
                ->everyMinute()
                ->withoutOverlapping(75)
                ->runInBackground();
        }

        // Usuario dueño de la instancia (config app.USER_ID) con extensiones cargadas.
        $company_owner = $this->resolve_company_owner_for_schedule();

        // Worker vivo del turno del asistente en el shared (misión asistente-whatsapp-velocidad, D7).
        // Sin --stop-when-empty: queda esperando con --sleep=1, que es lo que lo diferencia del de
        // `default`. En VPS la cola es null y no se programa nada, salvo que la instancia prenda
        // QUEUE_ASISTENTE_WORKER_VPS (misión asistente-cola-vps): ahí rige esa opción y no
        // `scheduler_worker`, y el evento de abajo es el mismo que el del shared.
        //
        // SIN withoutOverlapping y con --max-time=65 (Enmienda 8): con el mutex, un turno que cruzaba el
        // arranque del minuto hacía saltear ese tick y no había worker hasta el minuto siguiente (hueco
        // medido el 22/11: un mensaje de truvari esperó 32 s). Ahora cada minuto arranca un worker aunque
        // el anterior siga ocupado, y cada uno se pisa unos segundos con el siguiente (65 > 60), así no
        // queda hueco. Tope natural de procesos: un worker ocioso muere a los 65 s y sólo sobrevive el
        // que está contestando un turno, o sea dos a la vez como mucho en la práctica. Dos workers son
        // seguros: cada fila de `jobs` la reserva uno solo y ResponderMensajeChatIaJob ya serializa por
        // conversación (hay_un_turno_anterior_en_curso).
        $cola_asistente = \App\Http\Controllers\Helpers\asistente_ia\AsistenteCanalHelper::cola_del_turno_whatsapp_para_el_schedule($company_owner);
        if ($cola_asistente !== null) {
            // exec (no command): el comando lleva delante el cierre de los candados heredados del cron
            // (Enmienda 7; ver AsistenteCanalHelper::PREFIJO_CIERRE_DE_CANDADOS_HEREDADOS).
            $schedule->exec(\App\Http\Controllers\Helpers\asistente_ia\AsistenteCanalHelper::comando_del_worker_del_turno_whatsapp($cola_asistente))
                ->everyMinute()
                ->runInBackground();
        }

        // Worker de la cola propia de embeddings, en shared Y en VPS (misión embeddings-lote-cola).
        //
        // Los embeddings de artículos (lotes del comando, job de un artículo de los observers y el
        // finalizador de la tanda) van a `<cola>_embeddings` para no tapar a `default`. El consumidor es
        // ESTE scheduler en todos los entornos y no supervisor: en el shared el cron corre schedule:run y
        // en el VPS cada cliente ya tiene el programa `_schedule` con cc-schedule-runner.sh, así que la
        // cola nueva llega con el código, sin tocar supervisor. Por eso va FUERA del `if` del shared de
        // más arriba.
        //
        // 🔴 Tres decisiones que no son obvias:
        //  - `exec` con PREFIJO_CIERRE_DE_CANDADOS_HEREDADOS y no `command()`: en el shared un worker de
        //    hasta 20 minutos retendría el flock del cron y haría saltear el schedule:run siguiente
        //    entero, incluido el worker de `default` (informe 20261121-asistente-whatsapp-velocidad).
        //  - withoutOverlapping(25) > --max-time=1200 (20 min): UN solo worker de embeddings por
        //    instancia (cuida el rate limit de OpenAI) y debajo del SIGKILL de 30 min de Hostinger.
        //  - when(hay pendientes): no arranca un artisan por minuto si no hay nada (el motivo por el que
        //    el VPS apagó el worker de `default` del scheduler, ver config/queue.php).
        // Se registra si el interruptor está prendido y el dueño tiene agentes_ia, o si quedan jobs
        // pendientes en la cola propia (vuelta atrás sin huérfanos).
        $cola_embeddings = \App\Services\ColaDeEmbeddings::cola_para_el_schedule($company_owner);
        if ($cola_embeddings !== null) {
            $schedule->exec(\App\Services\ColaDeEmbeddings::comando_del_worker($cola_embeddings))
                ->everyMinute()
                ->withoutOverlapping(\App\Services\ColaDeEmbeddings::MINUTOS_DEL_MUTEX)
                ->runInBackground()
                ->when(function () use ($cola_embeddings) {
                    return \App\Services\ColaDeEmbeddings::hay_pendientes($cola_embeddings);
                });
        }

        // Sincronización de artículos pendientes hacia Tienda Nube solo si tiene la extensión.
        //
        // El when() es la misma consulta con la que arranca el comando (sync_to_t_n_articles del
        // dueño en 'pendiente'), con el mismo enfriamiento por HTTP 429. El filtro vive en
        // schedule:run para evitar un proceso artisan adicional cuando el lote debe esperar.
        if ($company_owner && UserHelper::hasExtencion('usa_tienda_nube', $company_owner)) {
            $schedule->command('sync_articles_to_tienda_nube')
                ->everyMinute()
                ->withoutOverlapping(15)
                ->when(function () {
                    return $this->gate_de_datos(function () {
                        $userId = (int) config('app.USER_ID');
                        return SyncToTNArticle::pendingForOwner($userId)->exists()
                            && !SyncToTNArticle::owner_rate_limited($userId);
                    });
                });
        }

        // Sincronización de artículos pendientes hacia Mercado Libre solo si tiene la extensión.
        // Mismo gate que Tienda Nube, sobre sync_to_meli_articles.
        //
        // Misión mercado-libre-integracion (27/10/2026): el gate cuenta solo lo que el comando va a
        // tomar de verdad (pendientes sin intento o con el último hace más de 2 minutos, y
        // en_progreso colgados hace más de 30). Un artículo que ML mandó a esperar vuelve a
        // `pendiente` con `attempted_at` de recién: sin esto se arrancaba un artisan por minuto
        // para no hacer nada.
        if ($company_owner && UserHelper::hasExtencion('usa_mercado_libre', $company_owner)) {
            $schedule->command('sync_to_meli_articles')
                ->everyMinute()
                ->withoutOverlapping(15)
                ->when(function () {
                    return $this->gate_de_datos(function () {
                        $user_id = config('app.USER_ID');

                        // Sin cuenta de ML conectada el comando no tiene con qué trabajar (sale en
                        // su primera línea): no se arranca un artisan por minuto para eso
                        // (revisión de merge, 27/10/2026). Mismo criterio que meli_sync_orders.
                        $conectado = PlatformConnector::mercadoLibreConnected()
                            ->where('user_id', $user_id)
                            ->whereNotNull('access_token')
                            ->exists();

                        if (!$conectado) {
                            return false;
                        }

                        return SyncToMeliArticle::where('user_id', $user_id)
                            ->where(function ($query) {
                                $query->where(function ($pendientes) {
                                    $pendientes->where('status', 'pendiente')
                                        ->where(function ($intento) {
                                            $intento->whereNull('attempted_at')
                                                ->orWhere('attempted_at', '<=', now()->subMinutes(2));
                                        });
                                })->orWhere(function ($colgadas) {
                                    $colgadas->where('status', 'en_progreso')
                                        ->where('attempted_at', '<', now()->subMinutes(30));
                                });
                            })
                            ->exists();
                    });
                });

            // Pedidos de Mercado Libre por consulta periódica (no por notificaciones: la app de ML
            // tiene UNA URL de notificaciones para todos los clientes). Cada 5 minutos, solo con la
            // cuenta conectada; un pedido pago genera la venta solo (ver OrderDownloaderService).
            $schedule->command('meli_sync_orders')
                ->everyFiveMinutes()
                ->withoutOverlapping(10)
                ->when(function () {
                    return $this->gate_de_datos(function () {
                        return PlatformConnector::mercadoLibreConnected()
                            ->where('user_id', config('app.USER_ID'))
                            ->whereNotNull('access_token')
                            ->exists();
                    });
                });
        }

        // Genera embeddings vectoriales de artículos nuevos o modificados,
        // solo si el usuario tiene la extensión agentes_ia activa.
        // withoutOverlapping(25) previene acumulación si un ciclo tarda más de lo esperado
        // (primer índice completo de catálogos grandes) con margen antes del próximo ciclo de 30 min.
        //
        // EMBEDDINGS_OMITIR_IMPORTACION apaga este scheduler entero (además del disparo post-import
        // de FinalizeArticleImport, ver ese archivo). Existe para las demos por turno: un lead
        // que sube un Excel de prueba de miles de artículos no tiene que generarle embeddings a
        // ninguno — la creación manual de un artículo sigue embebiendo al toque igual, porque eso
        // vive en ArticleObserver/DescriptionObserver y no pasa por acá. Default false: ningún
        // cliente real nota que esta variable existe. Las pruebas de siete días usan su presupuesto.
        //
        // EMBEDDINGS_GENERACION_PAUSADA (misión busqueda-lenta-y-pausa-embeddings) es OTRO
        // interruptor, con OTRO propósito: no es por instancia de demo, es la pausa global de
        // TODO el parque. No reemplaza a EMBEDDINGS_OMITIR_IMPORTACION ni se mezcla con ella -- las
        // dos se evalúan por separado y cualquiera de las dos alcanza para no agendar. El comando ya
        // corta solo si está pausado (mismo chequeo en GenerateArticleEmbeddings::handle()), así que
        // esto no es estrictamente necesario para la corrección; es consistente con la filosofía ya
        // escrita acá arriba: cero arranques de artisan cuando no hay nada que hacer.
        //
        // Se lee con config('services.openai.embeddings_generacion_pausada'), no con env()
        // directo: con config:cache activo (lo normal en producción) env() fuera de config/
        // devuelve el default. Ver config/services.php.
        if (
            $company_owner
            && UserHelper::hasExtencion('agentes_ia', $company_owner)
            && ! CupoEmbeddingsDePrueba::omitir_importacion((int) $company_owner->id)
            && ! config('services.openai.embeddings_generacion_pausada')
        ) {
            $schedule->command('articles:generate-embeddings')
                ->everyThirtyMinutes()
                ->withoutOverlapping(25);
        }

        // El sueño consolida enseñanzas del día argentino anterior en la memoria del onboarding.
        // El comando repite el gate y usa checkpoints: un fallo no pierde ni duplica el lote.
        if ($company_owner && UserHelper::hasExtencion('agentes_ia', $company_owner)) {
            $schedule->command('agente:consolidar-memoria')
                ->timezone('America/Argentina/Buenos_Aires')
                ->dailyAt('03:00')
                ->runInBackground()
                ->withoutOverlapping(65);

            // Retención de los errores de WhatsApp (misión errores-whatsapp-resumen, 15/12/2026): una vez por día a las 04:50
            // borra los ya resueltos hace más de 60 días. Sólo si la tabla existe (el código puede llegar antes que la migración).
            $schedule->command('whatsapp:purgar-errores')
                ->dailyAt('04:50')
                ->withoutOverlapping(30)
                ->when(function () {
                    return $this->tabla_existe_para_el_schedule('whatsapp_error_events');
                });

            // Tareas propias del asistente (misión agente-tareas-programadas): cada minuto, sólo si hay una
            // tarea vencida (con 2 min de anticipo) o un turno por cerrar. Barrido corto: despacha el job y sale.
            $schedule->command('asistente:despertar-tareas')->everyMinute()->withoutOverlapping(5)->runInBackground()->when(function () use ($company_owner) {
                return $this->gate_de_datos(function () use ($company_owner) {
                    return $this->tabla_existe_para_el_schedule('ai_tareas_del_asistente')
                        && $this->tabla_existe_para_el_schedule('ai_tareas_del_asistente_ejecuciones')
                        && (\App\Http\Controllers\Helpers\asistente_ia\DespertadorDeTareasIaHelper::hay_para_despertar($company_owner)
                            || \App\Http\Controllers\Helpers\asistente_ia\DespertadorDeTareasIaHelper::hay_para_cerrar($company_owner));
                });
            });

            // Publicaciones programadas en Facebook e Instagram (misión meta-conexion-clientes, 10/12/2026): cada minuto, sólo
            // si hay una programada vencida (con `->when()`, como todo lo de cada minuto: cero procesos si no hay trabajo).
            // El comando toma cada fila con lockForUpdate y la pasa a `publicando`, así que dos corridas no la repiten.
            $schedule->command('meta:publicar-programadas')->everyMinute()->withoutOverlapping(5)->runInBackground()->when(function () use ($company_owner) {
                return $this->gate_de_datos(function () use ($company_owner) {
                    return $this->tabla_existe_para_el_schedule('meta_publicaciones')
                        && \App\Services\Meta\MetaPublicacionService::hay_vencidas((int) $company_owner->id);
                });
            });

            // Limpieza de las copias públicas de fotos para Meta (misión meta-fotos-del-chat, 15/12/2026): una vez por día, de madrugada,
            // y sólo si la carpeta `meta/` existe (sin ninguna publicación con foto no hay nada que borrar). Borra únicamente meta/*.jpg
            // de más de 100 días.
            $schedule->command('meta:limpiar-fotos-publicas')->dailyAt('04:30')->withoutOverlapping(30)->runInBackground()->when(function () {
                return \Illuminate\Support\Facades\Storage::disk('public')->exists('meta');
            });

            // Vigilancia de los anuncios de Meta que armó el asistente (misión meta-campanas-agente, 14/12/2026): cada hora, sólo
            // con el interruptor de anuncios prendido y algún objeto ACTIVE en el registro. Pausa lo rechazado o lo que gasta sin
            // rendir y avisa cerca del tope; NUNCA activa nada.
            $schedule->command('meta:vigilar-campanas')->hourly()->withoutOverlapping(30)->runInBackground()->when(function () {
                return config('services.meta.anuncios_disponibles') && $this->gate_de_datos(function () {
                    return $this->tabla_existe_para_el_schedule('meta_objetos_publicitarios')
                        && \App\Services\Meta\MetaVigilanciaService::hay_activos();
                });
            });

            // Aviso al dueño «tenés clientes esperando respuesta» (misión asistente-diario-20261219, Z2): cada hora al minuto 5 (para no
            // coincidir con los hourly() en punto). Registra UN aviso por dueño con los chats que tienen un seguimiento sin atender
            // hace más de 2 horas; el comando valida el horario comercial, el saldo de IA y el canal del asistente. Sólo si existen la
            // tabla de avisos y la columna `follow_up_avisado_at` (el código puede llegar antes que la migración).
            $schedule->command('whatsapp:avisar-chats-sin-atender')->hourlyAt(5)->withoutOverlapping(30)->runInBackground()->when(function () {
                return $this->gate_de_datos(function () {
                    return $this->tabla_existe_para_el_schedule('ai_avisos_del_asistente')
                        && \App\Models\WhatsappChat::follow_up_available()
                        && \Illuminate\Support\Facades\Schema::hasColumn('whatsapp_chats', 'follow_up_avisado_at');
                });
            });
        }

        // sugerencias:generar (05:00) y compras:generar (05:30) YA NO SE AGENDAN (misión
        // modulo-ia-mostrador, 14/9/2026): las carpetas Stock y Compras del mostrador del módulo
        // IA las reemplazan. Los hechos de esas dos carpetas los calcula el API a pedido de la
        // skill /mostrador (admin-sync/mostrador/hechos) con los mismos motores
        // (StockSuggestionService, PurchaseSuggestionService + CoberturaService), sin persistir
        // corridas. Los dos comandos y sus rutas API (stock-suggestion, purchase-suggestion)
        // siguen existiendo para correr a mano y para los SPA viejos; solo se apaga el cron.

        // Corrida automática del motor de ofertas por cliente, solo con la extensión
        // motor_de_ofertas. El comando decide adentro si hoy toca según la periodicidad, y ese
        // doble gate es a propósito (el de acá evita el SELECT; el de adentro cubre la corrida
        // a mano). 06:00: conserva su lugar en la ventana nocturna aunque sugerencias:generar y
        // compras:generar ya no corran antes. withoutOverlapping(60) cubre padrones de clientes
        // grandes. Sigue agendado: alimenta Promociones, que queda en Tienda Online.
        if ($company_owner && UserHelper::hasExtencion('motor_de_ofertas', $company_owner)) {
            $schedule->command('ofertas:generar')
                ->dailyAt('06:00')
                ->withoutOverlapping(60);
        }

        // Rollup diario del tracking de comportamiento de compradores de la tienda
        // (misión tracking-buyers-tienda): colapsa el día de ayer de
        // buyer_tracking_events en buyer_tracking_daily. 03:30 porque el día de ayer
        // ya está cerrado y la tienda a esa hora no tiene tráfico; withoutOverlapping(30)
        // cubre una tienda con muchos grupos por día.
        //
        // Costo permanente en los ~40 clientes reales: CERO consultas a la base. El
        // gate por extensión de este if corta antes de que el comando arranque, y el
        // $company_owner que mira ya está resuelto arriba (:34) para el resto del
        // schedule — o sea que ni siquiera agrega el SELECT que sí paga
        // demo:flush-eventos acá abajo. Y si alguien lo corre a mano, el comando
        // repite el gate adentro.
        if ($company_owner && UserHelper::hasExtencion('tracking_buyers', $company_owner)) {
            $schedule->command('tracking:agregar-buyers')
                ->dailyAt('03:30')
                ->withoutOverlapping(30);
        }

        // Retención de los eventos crudos del tracking de compradores: borra por lotes
        // lo de más de 90 días. 04:00, media hora después del rollup, para que el
        // agregado del día ya esté escrito antes de que se toque nada; el agregado no
        // se purga nunca. withoutOverlapping(30) porque el borrado por lotes de una
        // tabla grande puede tardar.
        //
        // Mismo costo permanente que el de arriba en los ~40 clientes reales: cero,
        // por el mismo gate.
        if ($company_owner && UserHelper::hasExtencion('tracking_buyers', $company_owner)) {
            $schedule->command('tracking:purgar-buyers')
                ->dailyAt('04:00')
                ->withoutOverlapping(30);
        }

        // Vencimiento de puntos de clientes, solo con la extensión puntos_clientes. Mismo patrón
        // que ofertas:generar: el comando decide adentro si hay programa activo y si vence algo (o
        // sale en una línea), y ese doble gate es a propósito -- el de acá evita el SELECT, el de
        // adentro cubre la corrida a mano. 04:30 y no 03:30/04:00/05:00/05:30/06:00: no se pisa con
        // ninguno de los cinco comandos ya agendados del mismo comercio.
        //
        // Costo permanente en los ~40 clientes reales sin el módulo: CERO consultas a la base. El
        // gate de este if corta antes de que el comando arranque y el $company_owner ya está
        // resuelto arriba (:34) para el resto del schedule.
        if ($company_owner && UserHelper::hasExtencion('puntos_clientes', $company_owner)) {
            $schedule->command('puntos:vencer')
                ->dailyAt('04:30')
                ->withoutOverlapping(30);
        }

        // Conciliación de lotes y vencimientos (misión lotes-formulas-remitos, a1): manda al lote
        // "Sin identificar" lo que las escrituras de stock que esquivan el motor (importaciones)
        // desfasaron. 04:10: dentro de la ventana nocturna y sin pisar a los comandos de 04:00 y
        // 04:30. Costo permanente sin la extensión: CERO consultas (el gate corta antes de que el
        // comando arranque; $company_owner ya está resuelto arriba).
        if ($company_owner && UserHelper::hasExtencion('lotes_vencimientos', $company_owner)) {
            $schedule->command('lotes:conciliar')
                ->dailyAt('04:10')
                ->withoutOverlapping(30);
        }

        // Contabilidad por partida doble (misión contabilidad-nucleo, b1): genera los asientos de lo que
        // cambió (cada minuto, solo si hay eventos pendientes) y concilia por hash de noche (04:20, sin
        // pisar a los comandos de 04:10 y 04:30). Costo permanente sin la extensión: CERO (ni se agenda).
        if ($company_owner && UserHelper::hasExtencion('contabilidad', $company_owner)) {
            $schedule->command('contabilidad:procesar')
                ->everyMinute()
                ->withoutOverlapping(10)
                ->runInBackground()
                ->when(function () {
                    return $this->gate_de_datos(function () {
                        return \Illuminate\Support\Facades\DB::table('accounting_events')
                            ->whereNull('processed_at')
                            ->where('attempts', '<', 5)
                            ->exists();
                    });
                });

            $schedule->command('contabilidad:conciliar')
                ->dailyAt('04:20')
                ->withoutOverlapping(60);
        }

        // Bienes de uso (misión bienes-de-uso, d2): amortiza el 1 de cada mes a las 04:40 (dentro de la ventana
        // nocturna, sin pisar a los comandos de 04:00 a 04:30). Costo permanente sin la extensión: CERO (ni se agenda).
        if ($company_owner && UserHelper::hasExtencion('bienes_de_uso', $company_owner)) {
            $schedule->command('bienes-uso:amortizar')
                ->monthlyOn(1, '04:40')
                ->withoutOverlapping(30);
        }

        // Reporte de inventario (stock mínimo, sin stock, valuación) de cada comercio, una vez por
        // noche (misión optimizacion-vps-fase1, 4.0.24). 04:00: después del backup nocturno del VPS
        // (03:15) y con el servidor sin uso — sigue siendo el único momento en que conviene disparar
        // una corrida que en catálogos grandes (537k artículos en servian) tarda 18-20 min.
        //
        // Desde la misión reporte-inventario-manual (15/9/2026) esta corrida nocturna y el botón
        // Actualizar (`generate()`) son las DOS ÚNICAS formas de generar el reporte: se sacó la red
        // de seguridad que tenía InventoryPerformanceController::index() (regenerar si el último
        // reporte tenía más de 7 días), que lo disparaba en horario comercial con el servidor en uso
        // — justo lo que se quería evitar. withoutOverlapping(120) y no el default de 1440: el job
        // tiene timeout de 60 min, y si un día se cuelga, el comando no queda mudo un día entero.
        //
        // Sin gate por extensión (el reporte es de todos los comercios) y sin ->when(): corre una
        // vez por día, no por minuto, y adentro el candado atómico de Cache::add evita que se pise
        // con una generación pedida a mano. El comando resuelve el dueño por app.USER_ID igual que
        // el resto del schedule; sin USER_ID (dev/testing) recorre los dueños con actividad.
        $schedule->command('inventario:generar')
            ->dailyAt('04:00')
            ->withoutOverlapping(120);

        // Red de seguridad de los combos calculados (misión combos-calculados, 30/9/2026): rehace la
        // cuenta de todos los combos con "calcular en base a los artículos". Los combos se
        // recalculan solos cuando cambia un componente (ComboCalculadoHelper, enganchado en
        // setFinalPrice, las masivas y el cierre de las importaciones), pero existen escrituras que
        // ningún gancho ve: consultas directas a `articles` (DB::table), correcciones de datos por
        // comando, cambios de cotización que no pasan por setFinalPrice. Sin esta corrida un combo
        // podría quedar con una cuenta vieja por tiempo indefinido y sin que nada lo denuncie.
        //
        // 02:30: antes del backup del VPS (03:15) y de la ventana 03:30-04:30 del resto de los
        // comandos nocturnos. Idempotente y barata: solo escribe los combos cuyo número cambió.
        //
        // 🔴 Costo permanente en los ~40 clientes que NO usan combos calculados: el ->when() decide
        // adentro del proceso de schedule:run (regla del schedule, ver el docblock de arriba) y con
        // cero combos calculados no arranca ningún artisan. Si no se puede decidir (esquema sin
        // migrar), gate_de_datos() devuelve true y el comando sale solo en su primera línea.
        $schedule->command('combos:recalcular')
            ->dailyAt('02:30')
            ->withoutOverlapping(60)
            ->when(function () {
                return $this->gate_de_datos(function () {
                    return ComboCalculadoEsquemaHelper::disponible()
                        && Combo::where('calcular_desde_articulos', 1)->exists();
                });
            });

        // Cierre mensual del rendimiento del comercio (company_performances / article_performances,
        // misión optimizacion-vps-fase1, 4.0.24): el día 1 borra lo que se fue calculando durante
        // el mes anterior y lo recrea completo, así que es idempotente y una segunda corrida el
        // mismo día da el mismo resultado. En el shared convive con el cron manual que algunas
        // instancias ya tenían (dos corridas el día 1); en el VPS nunca corrió — supervisor sólo
        // tiene queue y schedule — y con esto empieza a correr.
        //
        // 06:30: después de la ventana 03:30-06:00 de los otros comandos nocturnos del mismo
        // comercio. withoutOverlapping(120): recorre un mes entero de ventas.
        //
        // 🔴 El ->when() con app.USER_ID no es cosmética: sin USER_ID el comando cae a su lista
        // hardcodeada de ids [121, 228, 2] (Colman, HiperMax, Fenix), que en cualquier otra base
        // son otros comercios o no existen. En una instancia de cliente USER_ID siempre está.
        $schedule->command('set_company_performances')
            ->monthlyOn(1, '06:30')
            ->withoutOverlapping(120)
            ->when(function () {
                return ! empty(config('app.USER_ID'));
            });

        // check_stocks NO se agenda, a propósito (decisión de la misión optimizacion-vps-fase1).
        // No es una función del cliente: recorre TODO el catálogo con ->get() (en servian son 537k
        // modelos Eloquent en memoria, un OOM seguro), hace una consulta a stock_movements por
        // artículo (N+1) y le manda un mail a Lucas con los que no coinciden con su último
        // movimiento. Queda como corrida manual hasta que se reescriba como una consulta agregada.

        // Reintenta cada 5 minutos los mensajes de soporte no sincronizados a admin-api.
        $schedule->command('support:retry-pending-syncs')->everyFiveMinutes();

        // Barrido de los eventos de la demo que quedaron sin empujar al admin (misión 50).
        // Cada minuto porque el panel del lead lo poléa cada 10 segundos esperando ver el
        // movimiento en vivo; el push inmediato va por afterResponse y esto es la red de abajo.
        //
        // En una instancia que no es de demo el comando sale en su primera línea — pero ojo:
        // sale DESPUÉS de un SELECT a demo_tracking_config. Lo que la misión 50 exige en cero es
        // el camino del request del usuario, y ahí sí es cero; esto es el cron, y no hay forma
        // de saber si hay canal sin preguntárselo a la base.
        //
        // Ese SELECT ahora se hace acá, en el when(), con el mismo hay_canal() que el comando
        // evalúa primero: en los ~40 clientes reales el costo permanente pasa de "un artisan por
        // minuto que sale en su primera línea" a un SELECT sobre una tabla vacía en el proceso
        // que ya está corriendo. En demo, demo2 y demo3 hay canal y el comando corre cada minuto
        // como siempre. Si la tabla todavía no existe, hay_canal() ya devuelve false (y loguea).
        $schedule->command('demo:flush-eventos')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->when(function () {
                return DemoTrackingConfigHelper::hay_canal();
            });

        /*
         * Barrido de la prueba gratuita (misión prueba-experiencia-empresa, 3/11/2026): el primer pedido de la
         * tienda (lo escribe tienda-api en la base, no hay request de empresa) y el vencimiento (el negocio
         * puede no volver a entrar). El when() mira el .env y nada más: en los ~40 clientes reales no se
         * dispara ni un artisan.
         */
        $schedule->command('prueba:barrido')
            ->everyFiveMinutes()
            ->withoutOverlapping(5)
            ->when(function () {
                return \App\Http\Controllers\Helpers\PruebaHelper::puede_haber_prueba();
            });

        $schedule->call(function () {
            if (!$this->tabla_existe_para_el_schedule('importaciones_de_prueba')) {
                return;
            }
            \App\Models\ImportacionDePrueba::whereIn('estado', \App\Models\ImportacionDePrueba::EN_CURSO)
                ->orderBy('id')->chunkById(100, function ($corridas) {
                    foreach ($corridas as $corrida) {
                        \App\Jobs\AvanzarImportacionDePrueba::dispatch((int) $corrida->id);
                    }
                });
        })->name('prueba:avanzar-importaciones')->everyMinute()->withoutOverlapping(3);

        // Captura el snapshot de deuda diario (clientes y proveedores) a las 23:59.
        // Registra los saldos actuales de credit_accounts para análisis histórico.
        $schedule->command('debt:snapshot')->dailyAt('23:59');

        // Limpieza de los archivos del agente personal (misión agente-mejoras-uso-real, 29/10/2026):
        // borra los Excel de exportar_excel cuyo link ya venció (7 días), el binario del disco privado
        // y su fila de `ai_archivos`.
        //
        // 03:45: dentro de la ventana nocturna, después del backup del VPS (03:15). Por la regla del
        // schedule, el ->when() decide adentro de schedule:run: sin la tabla (la ventana de un
        // upgrade) o sin ningún archivo vencido, que es lo normal en casi todos los clientes, no se
        // arranca ningún artisan. Si no se puede decidir, gate_de_datos() devuelve true y el comando
        // sale solo en su primera línea.
        $schedule->command('asistente:limpiar-archivos')
            ->dailyAt('03:45')
            ->withoutOverlapping(30)
            ->when(function () {
                return $this->tabla_existe_para_el_schedule('ai_archivos')
                    && $this->gate_de_datos(function () {
                        return AiArchivo::where('expires_at', '<', now())->exists();
                    });
            });

        // Vigía de los turnos colgados del asistente (misión agente-mejoras-uso-real, ronda de arreglos,
        // 30/10/2026): cierra los mensajes del asistente que siguen en 'pendiente' después de 10 minutos
        // (la cola sin consumidor o el worker caído; el admin deja de esperar a los 180 s) con el texto
        // de siempre y, si eran de WhatsApp, le deja al dueño un aviso citando su pedido. Ver
        // VigiaDeTurnosIaHelper. withoutOverlapping(10) por lo mismo que los watchdogs de abajo.
        //
        // El when() mira solo si hay alguno colgado (el mismo umbral del comando): lo normal es que no
        // haya ninguno, y entonces no se arranca ningún artisan (regla del schedule).
        $schedule->command('asistente:vigilar-turnos')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->when(function () {
                return $this->gate_de_datos(function () {
                    return AiMessage::where('rol', 'assistant')
                        ->where('estado', 'pendiente')
                        ->where('created_at', '<', now()->subMinutes(\App\Http\Controllers\AiConversationController::MINUTOS_VENCIMIENTO_PENDIENTE))
                        ->exists();
                });
            });

        // Watchdog de importaciones colgadas: desbloquea imports que murieron sin dejar traza.
        // withoutOverlapping(10) permite reintentos si el comando muere; por default (1440 min = 24 horas)
        // el comando quedaría "trabado" un día entero sin poder correr de nuevo.
        // Corre cada 5 min, 10 min de margen es suficiente sin dejarlo mudo por 24 horas.
        //
        // El when() mira solo si hay alguna importación en estado activo (los mismos dos estados
        // que busca el comando, sin el umbral de minutos: eso lo sigue decidiendo el comando).
        // Sin ninguna en curso no hay nada que pueda estar colgado, y ese es el estado normal de
        // una instancia el 99 % del tiempo. Con una en curso el comando corre igual que antes.
        $schedule->command('imports:detectar-colgadas')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->when(function () {
                return $this->gate_de_datos(function () {
                    return ImportHistory::whereIn('status', ['en_preparacion', 'en_proceso'])->exists();
                });
            });

        // Watchdog de historiales colgados: desbloquea exportaciones (y a futuro imports) que murieron sin traza.
        // withoutOverlapping(10) permite reintentos si el comando muere; por default (1440 min = 24 horas)
        // el comando quedaría "trabado" un día entero sin poder correr de nuevo.
        // Corre cada 5 min, 10 min de margen es suficiente sin dejarlo mudo por 24 horas.
        //
        // Mismo gate que el de importaciones, sobre export_histories en 'pending'/'processing'
        // (los dos estados que busca DetectarHistorialesColgados::tipos()). Si algún día se suma
        // otro tipo de historial a ese comando, hay que sumarlo también acá.
        $schedule->command('historiales:detectar-colgados')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->when(function () {
                return $this->gate_de_datos(function () {
                    return ExportHistory::whereIn('status', ['pending', 'processing'])->exists();
                });
            });

        // Vigía de la búsqueda masiva de peso y medidas (misión medidas-vigia-de-corridas, 30/10/2026):
        // reanuda solo las corridas `en_proceso` que llevan 15 minutos sin señal de vida. La base del VPS
        // se cae cada noche cerca de las 00:00; si el corte es más largo de lo que el tramo aguanta
        // esperando, la corrida queda en proceso sin ningún job en la cola y nada la levantaba. El comando
        // reanuda con el mismo camino del botón de la pantalla, con un tope de 6 reanudaciones por corrida
        // cada 24 horas, y NUNCA toca una detenida o fallida (esas son una decisión de una persona).
        //
        // El when() cumple la regla de arriba: sin ninguna corrida en proceso y sin señal (el estado
        // normal de TODAS las instancias salvo mientras una busca) no se arranca ningún artisan. Antes de
        // consultar se mira si la tabla existe, con el resultado cacheado unos minutos, porque un cliente con
        // una versión vieja no la tiene. Mismo criterio de tiempo que DimensionSearchRun::esta_trabada(); la
        // decisión final la toma el comando. withoutOverlapping(10) por si reanudar queda esperando un lock.
        $schedule->command('medidas:reanudar-trabadas')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->when(function () {
                if (!$this->tabla_existe_para_el_schedule('dimension_search_runs')) {
                    return false;
                }

                return $this->gate_de_datos(function () {
                    $limite = now()->subMinutes(DimensionSearchRun::MINUTOS_PARA_TRABADA);

                    return DimensionSearchRun::where('status', DimensionSearchRun::STATUS_EN_PROCESO)
                        ->where(function ($query) use ($limite) {
                            $query->where('last_progress_at', '<', $limite)
                                ->orWhere(function ($sin_senal) use ($limite) {
                                    $sin_senal->whereNull('last_progress_at')
                                        ->where('started_at', '<', $limite);
                                });
                        })
                        ->exists();
                });
            });

        // Renueva los access_token de Mercado Pago próximos a vencer (grupo 170, prompt 598).
        // Corre para TODOS los comercios con conector de Mercado Pago (no depende de
        // company_owner / extensiones), porque el vínculo OAuth es por conector, no por
        // instancia. Desde la misión de ABM -> Integraciones esos tokens viven en
        // `platform_connectors` y no más en `online_configurations.mp_*`.
        $schedule->command('mercadopago:refresh-tokens')
            ->daily()
            ->withoutOverlapping();

        // Cobros con QR de Mercado Pago que quedaron pendientes (misión cobro-qr-mercado-pago,
        // 26/10/2026): consulta su orden en MP y aplica lo que MP conteste (nunca vence nada sin
        // respuesta de MP), y recupera las órdenes que MP no confirmó al crearlas. Es la red de
        // abajo del polling del modal de Vender, porque esta misión no usa webhooks. Cada minuto
        // porque un pago que entró con el modal cerrado tiene que aparecer pronto.
        //
        // El when() cumple la regla de arriba: sin ningún cobro pendiente (el estado normal de
        // casi todas las instancias, y de TODAS las que no usan el QR) no se arranca ningún
        // artisan. Antes de consultar se mira si la tabla existe, con el resultado cacheado unos
        // minutos (`tabla_existe_para_el_schedule()`): en la ventana entre subir los archivos y
        // migrar, gate_de_datos() escribiría un warning por minuto en el log. withoutOverlapping(15):
        // cada cobro son hasta tres llamadas de 15 s, y un lock vencido antes de tiempo dejaría
        // correr dos conciliaciones a la vez.
        $schedule->command('mercadopago:qr-conciliar')
            ->everyMinute()
            ->withoutOverlapping(15)
            ->when(function () {
                if (!$this->tabla_existe_para_el_schedule('mercado_pago_qr_cobros')) {
                    return false;
                }

                return $this->gate_de_datos(function () {
                    return MercadoPagoQrCobro::where('estado', MercadoPagoQrCobro::ESTADO_PENDIENTE)->exists();
                });
            });

        // Renueva los access_token de Zippin próximos a vencer (grupo 171, prompt 599).
        // Corre para TODOS los comercios con zippin_enabled=true (no depende de company_owner /
        // extensiones), porque el vínculo OAuth es por online_configuration, no por instancia.
        $schedule->command('zippin:refresh-tokens')
            ->daily()
            ->withoutOverlapping();

        // Estado de los envíos en curso en Zipnova (misión zipnova-envios, 14/9/2026). Es la red de
        // abajo del webhook `POST /api/zipnova/webhook`: si el WAF del hosting frena los avisos
        // (pasó con Kapso) o el comercio conectó sin webhook, el operador igual ve el estado con
        // no más de media hora de atraso. Corre para TODOS los comercios con envíos en curso (el
        // conector es por comercio, no por instancia) y el comando saltea lo sincronizado hace
        // menos de 30 minutos. Sin ->when(): la consulta que decide si hay trabajo es la misma
        // que hace el comando, y cada 30 minutos (no cada minuto) un arranque de artisan no pesa.
        $schedule->command('zipnova:sincronizar-envios')
            ->everyThirtyMinutes()
            ->withoutOverlapping(25);
    }

    /**
     * Resuelve el usuario dueño de la instancia para evaluar extensiones en el schedule.
     *
     * @return User|null
     */
    protected function resolve_company_owner_for_schedule()
    {
        // ID del dueño configurado en .env (una instancia = un cliente).
        $user_id = config('app.USER_ID');

        if (empty($user_id)) {
            return null;
        }

        return User::with('extencions')->find($user_id);
    }

    /**
     * Evalúa un gate de datos de un `->when()` sin que una excepción tumbe schedule:run entero.
     *
     * Los filtros del schedule corren adentro del proceso de schedule:run y
     * `Event::filtersPass()` no atrapa nada: si la consulta tira (la tabla todavía no existe en
     * la ventana entre copiar el código y correr las migraciones de un upgrade, la base no
     * responde, etc.), la excepción cortaría el schedule:run de ESE minuto para todos los
     * comandos que vienen después. El gate es un ahorro, no una guarda: si no se puede decidir,
     * se corre el comando como hasta hoy, y se deja una línea en el log.
     *
     * @param  \Closure  $gate  Devuelve true si hay trabajo para el comando.
     * @return bool
     */
    protected function gate_de_datos(\Closure $gate)
    {
        try {
            return (bool) $gate();
        } catch (\Throwable $e) {
            Log::warning('Kernel: no se pudo evaluar el gate de un comando del schedule, se corre igual: ' . $e->getMessage());

            return true;
        }
    }

    /**
     * Indica si una tabla existe, para los gates del schedule, sin escribir nada en el log y con
     * el resultado cacheado 5 minutos (un `information_schema` por minuto en cada instancia sería
     * justo el costo que la regla del schedule quiere evitar).
     *
     * Se cachea también el "no existe": después de migrar, el comando arranca a lo sumo 5 minutos
     * más tarde, que para una tabla nueva sin filas no cambia nada. Si el caché no responde se
     * pregunta directo, y si la base tampoco, se contesta false en silencio: el comando que
     * depende de esa tabla no tendría con qué trabajar.
     *
     * @param  string  $tabla
     * @return bool
     */
    protected function tabla_existe_para_el_schedule($tabla)
    {
        $consultar = function () use ($tabla) {
            try {
                return Schema::hasTable($tabla);
            } catch (\Throwable $e) {
                return false;
            }
        };

        try {
            return (bool) Cache::remember('schedule_tabla_existe_' . $tabla, 300, $consultar);
        } catch (\Throwable $e) {
            return (bool) $consultar();
        }
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        // $this->load() escanea todas las clases Command dentro de app/Console/Commands
        // y las registra automáticamente (no hace falta listarlas una por una acá).
        // El comando `reconciliar_stock_variantes` (prompt 521, reconciliación defensiva
        // de stock de variantes) queda disponible por este mismo mecanismo; a propósito
        // no se le agrega entrada en $schedule() porque es de corrida manual, no periódica.
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
