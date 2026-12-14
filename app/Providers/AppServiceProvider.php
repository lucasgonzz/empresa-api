<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Relations\Relation;

use App\Database\Connectors\RetryingMySqlConnector;
use App\Models\Article;
use App\Models\Category;
use App\Models\Description;
use App\Models\PriceType;
use App\Models\SubCategory;
use App\Models\User;
use App\Observers\ArticleObserver;
use App\Observers\CategoryObserver;
use App\Observers\DescriptionObserver;
use App\Observers\PriceTypeObserver;
use App\Observers\SubCategoryObserver;
use App\Observers\UserEtiquetaMedidaObserver;
use App\Observers\UserSaleDeletionReasonObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        Schema::defaultStringLength(191);

        // Guardar al arrancar, también con config:cache: una casilla aplicada en runtime no
        // puede convertirse en el respaldo de la próxima prueba de otro negocio.
        $this->app->instance(\App\Services\Mail\PruebaDeCorreoService::class,
            new \App\Services\Mail\PruebaDeCorreoService($this->app['config']->get('mail', [])));

        // Reintenta la conexión a MySQL ante una saturación transitoria de la cuenta compartida
        // de Hostinger (misión reintento-conexion-mysql, 15/9/2026) en vez de romper el request al
        // primer fallo. Ver el docblock de la clase para el detalle y la relación con el reintento
        // que Laravel ya trae de fábrica. Configurable sin deploy vía DB_RETRY_MAX_INTENTOS /
        // DB_RETRY_ESPERA_BASE_MS — leído de config('database.retry') y no de env() directo acá:
        // con config:cache corrido (producción) un env() fuera de config/ cae siempre al default
        // sin avisar (config/database.php trae el porqué completo, ya documentado en el resto del
        // repo).
        $this->app->singleton('db.connector.mysql', function () {
            return new RetryingMySqlConnector(
                (int) config('database.retry.max_intentos', 3),
                (int) config('database.retry.espera_base_ms', 200) * 1000
            );
        });
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Relation::enforceMorphMap([
            'article' => 'App\Models\Article',
            /*
             * Misión combos-calculados (30/9/2026): el combo tiene fotos propias en la tabla
             * `images` (`imageable_type = 'combo'`) y con el mapa impuesto un modelo que no está
             * acá no puede ser el dueño de una relación polimórfica: `Combo::images()` y el
             * `Image::create(['imageable_type' => 'combo'])` de ImageController::setImage()
             * reventarían con ClassMorphViolationException. La tienda (tienda-api) tiene el mismo
             * alias apuntando a su propio modelo `App\Combo`: los DOS tienen que llamarse `combo`,
             * porque el alias es lo que queda escrito en la base compartida.
             */
            'combo' => 'App\Models\Combo',
            'promocion_vinoteca' => 'App\Models\PromocionVinoteca',
            'client' => 'App\Models\Client',
            'provider' => 'App\Models\Provider',
            /*
             * Misión asistente-mcp (22/9/2026): `personal_access_tokens.tokenable` es polimórfica
             * (morphMany de Laravel\Sanctum\HasApiTokens) y con el mapa impuesto, un modelo que
             * no está acá no puede ser el dueño de NINGUNA relación polimórfica: User::tokens() y
             * User::createToken() reventaban con ClassMorphViolationException. Hasta esta misión
             * el repo no creaba tokens (el SPA se autentica por cookie), así que nadie lo notó; la
             * clave de conexión al servidor MCP es el primer createToken() y necesita esta línea.
             */
            'user' => 'App\Models\User',
        ]);


        Article::observe(ArticleObserver::class);
        /* La descripción vive en otra tabla: sin este observer, editarla dejaba el embedding viejo. */
        Description::observe(DescriptionObserver::class);
        Category::observe(CategoryObserver::class);
        SubCategory::observe(SubCategoryObserver::class);
        User::observe(UserEtiquetaMedidaObserver::class);
        /* «Vendo en dólares» (misión venta-en-dolares): memoria por proceso del flag del dueño, ver UserHelper::$flag_en_memoria. */
        User::retrieved(function ($user) {
            \App\Http\Controllers\Helpers\UserHelper::recordar_flag_en_memoria($user);
        });
        User::saved(function ($user) {
            \App\Http\Controllers\Helpers\UserHelper::recordar_flag_en_memoria($user);
        });
        /* Dueño nuevo -> sus tres motivos de eliminación de ventas por defecto (sólo owner_id null). */
        User::observe(UserSaleDeletionReasonObserver::class);
        /* Lista de precios nueva -> su diseño de etiquetas de góndola, venga del camino que venga. */
        PriceType::observe(PriceTypeObserver::class);

        /*
         * Contabilidad por partida doble (misión contabilidad-nucleo, b1): un mismo observer deja una fila
         * en la bandeja de eventos cuando cambia un documento que genera asientos. Sin la extensión no hace
         * ninguna consulta ni escritura (lo decide `AccountingGate` en memoria).
         */
        $accounting_observer = \App\Observers\AccountingSourceObserver::class;
        \App\Models\Sale::observe($accounting_observer);
        \App\Models\AfipTicket::observe($accounting_observer);
        \App\Models\CurrentAcount::observe($accounting_observer);
        \App\Models\ProviderOrder::observe($accounting_observer);
        \App\Models\ProviderOrderAfipTicket::observe($accounting_observer);
        \App\Models\Expense::observe($accounting_observer);
        \App\Models\Cheque::observe($accounting_observer);
        \App\Models\MovimientoCaja::observe($accounting_observer);
        \App\Models\MovimientoEntreCaja::observe($accounting_observer);
        \App\Models\DeliveryNote::observe($accounting_observer);

        // La memoria de "ya anote este documento" vive una request (o un job de la cola).
        $this->app->terminating(function () {
            \App\Http\Controllers\Helpers\contabilidad\asientos\AccountingEventRecorder::forget_recorded();
        });
        \Illuminate\Support\Facades\Queue::before(function () {
            \App\Http\Controllers\Helpers\contabilidad\asientos\AccountingEventRecorder::forget_recorded();
        });
        \Illuminate\Support\Facades\Queue::after(function () {
            \App\Http\Controllers\Helpers\contabilidad\asientos\AccountingEventRecorder::forget_recorded();
        });

        /*
         * Auditoría de cambios (misión auditoria-de-cambios, 30/9/2026): un listener global de los
         * eventos de Eloquent deja una fila en `audit_logs` por cada cambio de cualquier modelo.
         * Se registra acá, en una sola línea, y no en cada modelo: así cubre también a los modelos
         * que se agreguen después. Qué se excluye y por qué: config/audit_log.php.
         */
        \App\Services\AuditLog\AuditLogRecorder::register();
    }
}
