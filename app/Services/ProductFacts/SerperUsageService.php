<?php

namespace App\Services\ProductFacts;

use App\Models\SerperUsageEvent;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Una fila durable por llamada real. Sin red en el camino del negocio. */
class SerperUsageService
{
    /**
     * La regla ÚNICA de «consulta cobrada» por fila (misión config-asistente-consumo-plan, 14/12/2026): una llamada
     * que falló no se cobra, `/resolve` (`credits = 0`) vale 0, una búsqueda paga vale sus créditos y una ok sin
     * créditos informados vale 1. La usan la suma (consultas_cobradas()) y el listado del detalle del consumo, así
     * que lo que se lista por fila siempre suma lo que se cobra.
     */
    const SQL_CONSULTAS_COBRADAS = 'CASE WHEN ok = 1 THEN COALESCE(credits, 1) ELSE 0 END';

    public static function record(array $context, $endpoint, $query, $response, $started)
    {
        try {
            $body = $response ? $response->json() : null;
            $credits = is_array($body) && isset($body['credits']) && is_numeric($body['credits']) && $body['credits'] >= 0
                ? (float) $body['credits'] : null;
            // /resolve es gratuito por contrato del proveedor, también si no responde. Viaja como search
            // para mantener compatibilidad con la ingesta del admin, identificado por su proceso exclusivo.
            if ($endpoint === 'search' && ($context['process'] ?? '') === SerperLinkResolver::PROCESO) {
                $credits = 0.0;
            }
            SerperUsageEvent::create([
                'event_uuid' => (string) Str::uuid(),
                'user_id' => $context['user_id'] ?? null,
                'auth_user_id' => $context['auth_user_id'] ?? null,
                'auth_user_name' => isset($context['auth_user_name']) ? mb_substr($context['auth_user_name'], 0, 190) : null,
                'process' => mb_substr($context['process'] ?? 'imagenes', 0, 80),
                'endpoint' => $endpoint,
                'query' => mb_substr((string) $query, 0, 255),
                'ok' => $response ? $response->successful() : false,
                'http_status' => $response ? $response->status() : null,
                // Una búsqueda paga sin créditos informados conserva consumo desconocido; /resolve es gratuito por contrato.
                'credits' => $credits,
                'duration_ms' => (int) max(0, round((microtime(true) - $started) * 1000)),
                'occurred_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar una consulta de Serper.');
        }
    }

    /**
     * Cuántas consultas de Serper se le cobran a un dueño en un rango (misión serper-cobro-por-negocio, 9/12/2026).
     *
     * Regla única de «consulta cobrada», la misma que usa el admin para mostrarla:
     *   SUM(CASE WHEN ok = 1 THEN COALESCE(credits, 1) ELSE 0 END)
     *   - una llamada que falló (`ok = 0`) no se cobra: Serper tampoco la cobra;
     *   - `/resolve` (`credits = 0`) vale 0;
     *   - una búsqueda paga vale sus créditos (una consulta puede valer 2);
     *   - una búsqueda ok sin créditos informados vale 1: nunca es gratis.
     *
     * El costo NO se guarda en las filas: se calcula al leer (consultas × precio), así un cambio de precio no obliga
     * a recalcular nada.
     *
     * 🔴 NUNCA LANZA: si la tabla no está migrada o la base falla, devuelve 0.0 (el tope de gasto sigue midiendo los
     * tokens) y deja un warning.
     *
     * @param  int  $owner_id  El dueño (`user_id` de los eventos).
     * @param  \Carbon\Carbon  $desde  Inicio del rango, inclusive.
     * @param  \Carbon\Carbon  $hasta  Fin del rango, inclusive.
     * @return float  Consultas cobradas.
     */
    public static function consultas_cobradas($owner_id, Carbon $desde, Carbon $hasta)
    {
        try {

            $owner_id = (int) $owner_id;

            if ($owner_id <= 0) {

                return 0.0;
            }

            $total = SerperUsageEvent::where('user_id', $owner_id)
                ->whereBetween('occurred_at', [$desde, $hasta])
                ->selectRaw('COALESCE(SUM(' . self::SQL_CONSULTAS_COBRADAS . '), 0) as consultas')
                ->value('consultas');

            return (float) $total;

        } catch (\Throwable $e) {

            Log::warning('No se pudieron contar las consultas cobradas de Serper.');

            return 0.0;
        }
    }

    public function sync()
    {
        $ownerId = (int) config('app.USER_ID');
        if ($ownerId <= 0) {
            return 0;
        }
        // Una base compartida puede tener otros dueños: la credencial de esta instancia sólo representa al suyo.
        $events = SerperUsageEvent::where('user_id', $ownerId)->whereNull('synced_at')->orderBy('id')->limit(100)->get();
        if ($events->isEmpty()) {
            return 0;
        }
        $payload = $events->map(function ($event) {
            $row = $event->only(['event_uuid', 'auth_user_id', 'auth_user_name', 'process', 'endpoint', 'query', 'ok', 'http_status', 'credits', 'duration_ms']);
            $row['occurred_at'] = $event->occurred_at->toIso8601String();
            return $row;
        })->all();
        $result = app(CentralProductFactsClient::class)->request('POST', 'serper-usage', ['events' => $payload]);
        if (!isset($result['accepted']) || (int) $result['accepted'] !== count($payload)) {
            throw new ProductFactsException('El admin no confirmó el lote de consumo de Serper.');
        }
        SerperUsageEvent::whereIn('id', $events->pluck('id'))->whereNull('synced_at')->update(['synced_at' => now()]);
        return count($payload);
    }
}
