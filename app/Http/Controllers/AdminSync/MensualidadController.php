<?php

namespace App\Http\Controllers\AdminSync;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\MensualidadHelper;
use App\Http\Controllers\Helpers\SistemaBloqueadoHelper;
use App\Http\Middleware\AdminApiKey;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/**
 * Endpoints de sincronización de mensualidad hacia admin-api.
 *
 * Estos endpoints son la capa opcional de sincronización: empresa-api sigue
 * siendo la fuente de verdad del cálculo (mismo cálculo que
 * UserPaymentExpiredAtController, usado por la vista Blade). Admin solo
 * consume/actualiza estos datos a través del canal admin-sync existente.
 */
class MensualidadController extends Controller
{
    /**
     * GET admin-sync/mensualidad-info/{user_id?}
     *
     * Devuelve el estado actual de la mensualidad de un cliente (precios
     * guardados + fecha de vencimiento), los conteos vivos (empleados,
     * ecommerce, mercado libre, tienda nube) y los datos fiscales cargados
     * en AfipInformation, para que admin arme el mismo desglose que la Blade.
     *
     * @param  int|null $user_id  Id del cliente (dueño). Si es null, se usa config('app.USER_ID').
     * @return JsonResponse
     */
    public function show($user_id = null): JsonResponse
    {
        // Si no viene user_id, se asume el dueño configurado en la instancia (igual que la Blade)
        if (is_null($user_id)) {
            $user_id = config('app.USER_ID');
        }

        // Cargamos empleados, extensiones y datos fiscales (con su condición de IVA) para armar el desglose completo
        $user = User::with(['employees', 'extencions', 'afip_information.iva_condition'])->findOrFail($user_id);

        // Conteos vivos: misma lógica que UserPaymentExpiredAtController y la vista Blade (ahora en MensualidadHelper)
        $conteos = MensualidadHelper::conteos_vivos($user);

        // Datos fiscales (AfipInformation): puede no existir si el cliente no lo cargó todavía
        $afip_information = null;
        if (!is_null($user->afip_information)) {
            $afip_information = [
                'cuit'                => $user->afip_information->cuit,
                'razon_social'        => $user->afip_information->razon_social,
                // Nombre de la condición de IVA (relación iva_condition), null si no está cargada
                'condicion_iva'       => !is_null($user->afip_information->iva_condition) ? $user->afip_information->iva_condition->name : null,
                'domicilio_comercial' => $user->afip_information->domicilio_comercial,
                'ingresos_brutos'     => $user->afip_information->ingresos_brutos,
            ];
        }

        return response()->json([
            'user_id'              => (int) $user->id,
            'company_name'         => $user->company_name,
            'payment_expired_at'   => $user->payment_expired_at ? $user->payment_expired_at->format('Y-m-d') : null,
            'precio_plan'          => $user->precio_plan,
            'precio_por_cuenta'    => $user->precio_por_cuenta,
            'precio_ecommerce'     => $user->precio_ecommerce,
            'precio_mercado_libre' => $user->precio_mercado_libre,
            'precio_tienda_nube'   => $user->precio_tienda_nube,
            'total_mensualidad'    => $user->total_mensualidad,
            'online'               => $user->online,
            'conteos'              => $conteos,
            'afip_information'     => $afip_information,
            // C5 (misión prueba-experiencia-empresa, 3/11/2026): clave nueva y opcional, un admin viejo la ignora.
            'operaciones_mes'      => $this->operaciones_del_mes((int) $user->id),
            // Contrato de mensualidad v2 (misión cobranza-sincronia-y-bloqueo): claves nuevas y opcionales, un admin
            // viejo las ignora. `marcas_de_cobro` = lo que el admin decidió cobrar (null = sin decisión, cobra por
            // conteo vivo); `sistema_bloqueado` = el bloqueo administrativo vigente.
            'marcas_de_cobro'      => MensualidadHelper::marcas_de_cobro($user),
            'sistema_bloqueado'    => (bool) $user->sistema_bloqueado,
            'version_contrato_mensualidad' => 2,
        ], 200);
    }

    /**
     * Las operaciones del mes calendario en curso (C5, programa «Prueba gratuita de 7 días»): ventas, compras
     * y gastos REGISTRADOS, se facturen o no, en la zona horaria de la app. El admin arma con esto la cuota
     * con excedentes de los planes por operaciones.
     *
     * Lo sembrado por el demo setup (`semilla_registros`) no cuenta: una prueba que todavía no importó sus
     * datos tiene ~150 ventas de ejemplo en el mes, y no son operaciones del negocio.
     *
     * @param int $user_id
     * @return array{mes: string, ventas: int, compras: int, gastos: int, total: int}
     */
    private function operaciones_del_mes($user_id): array
    {
        $desde = Carbon::now()->startOfMonth();
        $hasta = Carbon::now()->endOfMonth();
        $schema = DB::connection()->getSchemaBuilder();
        $hay_marcas = $schema->hasTable('semilla_registros');

        $contar = function ($tabla) use ($user_id, $desde, $hasta, $schema, $hay_marcas) {
            $query = DB::table($tabla)
                ->where('user_id', $user_id)
                ->whereBetween('created_at', [$desde, $hasta]);

            if ($schema->hasColumn($tabla, 'deleted_at')) {
                $query->whereNull('deleted_at');
            }

            if ($hay_marcas) {
                $query->whereNotExists(function ($sub) use ($tabla) {
                    $sub->select(DB::raw(1))
                        ->from('semilla_registros')
                        ->where('semilla_registros.tabla', $tabla)
                        ->whereColumn('semilla_registros.registro_id', $tabla . '.id');
                });
            }

            return (int) $query->count();
        };

        $ventas  = $contar('sales');
        $compras = $contar('provider_orders');
        $gastos  = $contar('expenses');

        return [
            'mes'     => $desde->format('Y-m'),
            'ventas'  => $ventas,
            'compras' => $compras,
            'gastos'  => $gastos,
            'total'   => $ventas + $compras + $gastos,
        ];
    }

    /**
     * PUT admin-sync/mensualidad-update/{user_id?}
     *
     * Recalcula y persiste la mensualidad de un cliente y aplica las decisiones del admin (contrato v2, misión
     * cobranza-sincronia-y-bloqueo):
     *  - fecha de próximo pago y precios: opcionales (ausente = se conserva lo guardado);
     *  - marcas de cobro `tiene_ecommerce|tiene_mercado_libre|tiene_tienda_nube`: opcionales (ausente o null = no se
     *    tocan); sólo cambian lo que se COBRA, no prenden extensiones ni la tienda;
     *  - `bloquear_sistema`: opcional (ausente o null = no se toca); true bloquea el ingreso de todos los usuarios.
     * El payload viejo (los 6 campos de siempre) se aplica igual que antes.
     *
     * @param  Request  $request
     * @param  int|null $user_id  Id del cliente (dueño). Si es null, se usa config('app.USER_ID').
     * @return JsonResponse
     */
    public function update(Request $request, $user_id = null): JsonResponse
    {
        // Si no viene user_id, se asume el dueño configurado en la instancia (igual que la Blade)
        if (is_null($user_id)) {
            $user_id = config('app.USER_ID');
        }

        // Cargamos empleados y extensiones para recalcular el total_mensualidad
        $user = User::with(['employees', 'extencions'])->findOrFail($user_id);

        // Fecha y precios base opcionales (ausente = se conserva); marcas y bloqueo opcionales y booleanos.
        $request->validate([
            'payment_expired_at'    => ['sometimes', 'nullable', 'date'],
            'precio_plan'           => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'precio_por_cuenta'     => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'precio_ecommerce'      => ['nullable', 'numeric', 'min:0'],
            'precio_mercado_libre'  => ['nullable', 'numeric', 'min:0'],
            'precio_tienda_nube'    => ['nullable', 'numeric', 'min:0'],
            'tiene_ecommerce'       => ['sometimes', 'nullable', 'boolean'],
            'tiene_mercado_libre'   => ['sometimes', 'nullable', 'boolean'],
            'tiene_tienda_nube'     => ['sometimes', 'nullable', 'boolean'],
            'bloquear_sistema'      => ['sometimes', 'nullable', 'boolean'],
        ]);

        // Precios base: el que viene, o el guardado (si el cliente nunca tuvo, 0).
        $precio_plan       = $request->filled('precio_plan') ? $request->precio_plan : (float) ($user->precio_plan ?? 0);
        $precio_por_cuenta = $request->filled('precio_por_cuenta') ? $request->precio_por_cuenta : (float) ($user->precio_por_cuenta ?? 0);

        // Precios individuales por servicio: si la clave viene, vacío = null (cae al precio por cuenta); si no viene, se conserva.
        $precio_ecommerce     = $request->has('precio_ecommerce')     ? ($request->filled('precio_ecommerce')     ? $request->precio_ecommerce     : null) : $user->precio_ecommerce;
        $precio_mercado_libre = $request->has('precio_mercado_libre') ? ($request->filled('precio_mercado_libre') ? $request->precio_mercado_libre : null) : $user->precio_mercado_libre;
        $precio_tienda_nube   = $request->has('precio_tienda_nube')   ? ($request->filled('precio_tienda_nube')   ? $request->precio_tienda_nube   : null) : $user->precio_tienda_nube;

        // Marcas de cobro: las guardadas, pisadas por las que vengan con valor (ausente o null = no se toca).
        $marcas = MensualidadHelper::marcas_de_cobro($user);
        foreach (MensualidadHelper::COLUMNAS_DE_MARCAS as $clave => $columna) {
            if (!is_null($request->input($clave))) {
                $marcas[$clave] = $request->boolean($clave);
            }
        }

        // Total mensualidad: plan base (dueño) + empleados + módulos, con las marcas del admin o el conteo vivo.
        $total_mensualidad = MensualidadHelper::calcular_total($user, [
            'precio_plan'          => $precio_plan,
            'precio_por_cuenta'    => $precio_por_cuenta,
            'precio_ecommerce'     => $precio_ecommerce,
            'precio_mercado_libre' => $precio_mercado_libre,
            'precio_tienda_nube'   => $precio_tienda_nube,
        ], $marcas);

        // Fecha de próximo pago: sólo si viene con valor.
        if ($request->filled('payment_expired_at')) {
            $user->payment_expired_at = $request->payment_expired_at;
        }
        $user->precio_plan          = $precio_plan;
        $user->precio_por_cuenta    = $precio_por_cuenta;
        $user->precio_ecommerce     = $precio_ecommerce;
        $user->precio_mercado_libre = $precio_mercado_libre;
        $user->precio_tienda_nube   = $precio_tienda_nube;
        $user->total_mensualidad    = $total_mensualidad;

        // Marcas: sólo si la columna existe (una instancia sin migrar sigue aplicando fecha y precios).
        foreach (MensualidadHelper::COLUMNAS_DE_MARCAS as $clave => $columna) {
            if (!is_null($request->input($clave)) && MensualidadHelper::existe_columna($columna)) {
                $user->{$columna} = $marcas[$clave];
            }
        }

        // Bloqueo: sólo si viene con valor, la columna existe y el request trae una clave de admin VÁLIDA contra una
        // clave cargada en la instancia (misma comprobación que `admin.api.key:siempre`). Bloquear o liberar abre y
        // cierra una puerta: en una instancia sin clave, o con el gate apagado, cualquiera podría hacerlo (incluido el
        // propio cliente bloqueado). Sin clave válida se IGNORA (sin 401) y el resto se aplica; la respuesta dice
        // `bloqueo_aplicado` con el valor real. Al bloquear se fija cuándo; al desbloquear se limpia.
        if (!is_null($request->input('bloquear_sistema'))
            && MensualidadHelper::existe_columna('sistema_bloqueado')
            && app(AdminApiKey::class)->clave_valida($request)) {
            $bloquear = $request->boolean('bloquear_sistema');

            if ($bloquear && !$user->sistema_bloqueado) {
                $user->sistema_bloqueado_at = Carbon::now();
            } elseif (!$bloquear) {
                $user->sistema_bloqueado_at = null;
            }

            $user->sistema_bloqueado = $bloquear;
        }

        $user->save();

        // El bloqueo (o desbloqueo) se nota en la request siguiente, sin esperar la cache de 10 segundos.
        SistemaBloqueadoHelper::olvidar_cache($user->id);

        /** Marcas finales guardadas y lo que se cobra de cada módulo (confirmación para el admin). */
        $marcas_finales = MensualidadHelper::marcas_de_cobro($user);

        return response()->json([
            'ok'                           => true,
            'payment_expired_at'           => $user->payment_expired_at,
            'total_mensualidad'            => $user->total_mensualidad,
            'version_contrato_mensualidad' => 2,
            // Valor final del bloqueo (viene siempre en la versión nueva, aunque no se haya mandado).
            'bloqueo_aplicado'             => (bool) $user->sistema_bloqueado,
            // true cuando las tres marcas quedaron decididas (ninguna en null).
            'marcas_de_cobro_aplicadas'    => !in_array(null, $marcas_finales, true),
            'cobro'                        => MensualidadHelper::cobro($user, $marcas_finales),
        ], 200);
    }
}
