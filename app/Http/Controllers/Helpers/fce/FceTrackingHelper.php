<?php

namespace App\Http\Controllers\Helpers\fce;

use App\Models\FceTracking;
use App\Models\FceTrackingEvent;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Logica del seguimiento de FCE MiPyME (mision fce-mipyme): alta perezosa de las filas, armado de cada fila con
 * sus estados efectivos (aceptacion tacita, cobro, anulacion, alertas), listado con filtros, resumen y acciones
 * del usuario. Las cuentas puras (fechas, alertas) viven en `FceTrackingStatusResolver`.
 *
 * No genera asientos ni mueve plata, stock ni cuenta corriente: el cobro se LEE de la cuenta corriente del cliente.
 */
class FceTrackingHelper
{
    /** Tipos de comprobante que son Factura de Credito Electronica (A, B y C). */
    const TIPOS_FCE = ['201', '206', '211'];

    /** Agente de deposito colectivo por defecto. */
    const AGENTE_POR_DEFECTO = 'Caja de Valores';

    /** Acciones que acepta `aplicar_accion`. */
    const ACCIONES = ['accept', 'reject', 'reset_pending', 'transfer_to_agent', 'undo_transfer', 'mark_collected', 'unmark_collected', 'notes'];

    /**
     * Alta perezosa e idempotente: crea la fila de cada FCE autorizada del dueño que todavia no la tiene.
     * No hay gancho en la emision: se llama al listar y al pedir el resumen.
     *
     * @param int $owner_id
     * @return void
     */
    public static function asegurar_seguimientos($owner_id)
    {
        // Consulta barata y sin columnas pesadas: casi siempre no falta ninguna y no se lee ningun XML de ARCA.
        if (is_null(self::consulta_de_faltantes($owner_id)->value('afip_tickets.id'))) {
            return;
        }

        // El pedido a ARCA (`request`, un XML) se lee SOLO aca y de a lotes, para no cargar miles en memoria.
        self::consulta_de_faltantes($owner_id)
            ->select('afip_tickets.id', 'afip_tickets.sale_id', 'afip_tickets.afip_fecha_emision', 'afip_tickets.created_at',
                'afip_tickets.request', 'sales.client_id')
            ->chunkById(200, function ($faltantes) use ($owner_id) {
                self::insertar_seguimientos($faltantes, $owner_id);
            }, 'afip_tickets.id', 'id');
    }

    /**
     * Comprobantes FCE autorizados del dueño que todavia no tienen seguimiento (sin elegir columnas).
     *
     * @param int $owner_id
     * @return \Illuminate\Database\Query\Builder
     */
    protected static function consulta_de_faltantes($owner_id)
    {
        return DB::table('afip_tickets')
            ->join('sales', 'sales.id', '=', 'afip_tickets.sale_id')
            ->where('sales.user_id', $owner_id)
            ->whereIn('afip_tickets.cbte_tipo', self::TIPOS_FCE)
            ->where('afip_tickets.resultado', 'A')
            ->whereNull('afip_tickets.deleted_at')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))->from('fce_trackings')->whereColumn('fce_trackings.afip_ticket_id', 'afip_tickets.id');
            });
    }

    /**
     * Inserta el seguimiento de un lote de comprobantes: lee el vencimiento de pago del pedido (o lo estima) y
     * lo guarda, asi el listado nunca vuelve a leer el XML.
     *
     * @param \Illuminate\Support\Collection $faltantes
     * @param int $owner_id
     * @return void
     */
    protected static function insertar_seguimientos($faltantes, $owner_id)
    {
        $ahora = Carbon::now();

        $filas = [];

        foreach ($faltantes as $ticket) {

            $emision = !empty($ticket->afip_fecha_emision)
                ? substr($ticket->afip_fecha_emision, 0, 10)
                : Carbon::parse($ticket->created_at)->format('Y-m-d');

            $vencimiento = FceTrackingStatusResolver::read_payment_due_date($ticket->request);

            $estimado = is_null($vencimiento);

            if ($estimado) {
                // Sin la etiqueta en el pedido guardado: emision + 30 dias, marcado como estimado.
                $vencimiento = Carbon::parse($emision)->addDays(FceTrackingStatusResolver::DIAS_PARA_ACEPTAR)->format('Y-m-d');
            }

            $filas[] = [
                'user_id'                    => $owner_id,
                'afip_ticket_id'             => $ticket->id,
                'sale_id'                    => $ticket->sale_id,
                'client_id'                  => $ticket->client_id,
                'acceptance_status'          => 'pending',
                'payment_due_date'           => $vencimiento,
                'payment_due_date_estimated' => $estimado ? 1 : 0,
                'acceptance_deadline'        => FceTrackingStatusResolver::acceptance_deadline($emision),
                'origin'                     => 'local',
                'created_at'                 => $ahora,
                'updated_at'                 => $ahora,
            ];
        }

        // insertOrIgnore: el unique por comprobante hace segura la carrera entre dos aperturas del modulo.
        DB::table('fce_trackings')->insertOrIgnore($filas);
    }

    /**
     * Listado con filtros y paginacion, ordenado por vencimiento de pago ascendente.
     *
     * @param array $filtros  acceptance, collection, alert, client_id, from, until, page, per_page (hasta 100).
     * @param int $owner_id
     * @return array  models, total, per_page, current_page, last_page.
     */
    public static function listar($filtros, $owner_id)
    {
        self::asegurar_seguimientos($owner_id);

        $filas = self::filas_del_duenio($owner_id, isset($filtros['client_id']) && $filtros['client_id'] !== '' ? (int) $filtros['client_id'] : null);

        $resultado = [];

        foreach ($filas as $fila) {

            if (!empty($filtros['acceptance']) && $fila['acceptance'] !== $filtros['acceptance']) {
                continue;
            }

            if (!empty($filtros['collection']) && $fila['collection'] !== $filtros['collection']) {
                continue;
            }

            if (!empty($filtros['alert']) && !in_array($filtros['alert'], $fila['alerts'], true)) {
                continue;
            }

            if (!empty($filtros['from']) && $fila['issue_date'] < substr($filtros['from'], 0, 10)) {
                continue;
            }

            if (!empty($filtros['until']) && $fila['issue_date'] > substr($filtros['until'], 0, 10)) {
                continue;
            }

            $resultado[] = $fila;
        }

        usort($resultado, function ($a, $b) {
            return [$a['payment_due_date'], $a['id']] <=> [$b['payment_due_date'], $b['id']];
        });

        $por_pagina = isset($filtros['per_page']) ? max(1, min(100, (int) $filtros['per_page'])) : 25;
        $pagina = isset($filtros['page']) ? max(1, (int) $filtros['page']) : 1;
        $total = count($resultado);

        return [
            'models'       => array_slice($resultado, ($pagina - 1) * $por_pagina, $por_pagina),
            'total'        => $total,
            'per_page'     => $por_pagina,
            'current_page' => $pagina,
            'last_page'    => max(1, (int) ceil($total / $por_pagina)),
        ];
    }

    /**
     * Resumen de alertas con conteos e importes (lo pendiente de cobro).
     *
     * @param int $owner_id
     * @return array
     */
    public static function resumen($owner_id)
    {
        self::asegurar_seguimientos($owner_id);

        $resumen = [
            'due_soon'                     => ['count' => 0, 'amount' => 0.0],
            'overdue'                      => ['count' => 0, 'amount' => 0.0],
            'acceptance_soon'              => ['count' => 0],
            'rejected_without_credit_note' => ['count' => 0],
            'pending_total_amount'         => 0.0,
            'by_currency'                  => [],
        ];

        foreach (self::filas_del_duenio($owner_id) as $fila) {

            if ($fila['cancelled_by_credit_note']) {
                continue;
            }

            $moneda = !empty($fila['currency']) ? $fila['currency'] : 'PES';

            if (!isset($resumen['by_currency'][$moneda])) {
                $resumen['by_currency'][$moneda] = [
                    'due_soon'             => ['count' => 0, 'amount' => 0.0],
                    'overdue'              => ['count' => 0, 'amount' => 0.0],
                    'pending_total_amount' => 0.0,
                ];
            }

            $resumen['by_currency'][$moneda]['pending_total_amount'] += $fila['pending_amount'];

            foreach (['due_soon', 'overdue'] as $alerta) {
                if (in_array($alerta, $fila['alerts'], true)) {
                    // El conteo de primer nivel suma todas las monedas; los importes se separan por moneda.
                    $resumen[$alerta]['count']++;
                    $resumen['by_currency'][$moneda][$alerta]['count']++;
                    $resumen['by_currency'][$moneda][$alerta]['amount'] += $fila['pending_amount'];
                }
            }

            foreach (['acceptance_soon', 'rejected_without_credit_note'] as $alerta) {
                if (in_array($alerta, $fila['alerts'], true)) {
                    $resumen[$alerta]['count']++;
                }
            }
        }

        foreach ($resumen['by_currency'] as $moneda => $datos) {
            $resumen['by_currency'][$moneda]['pending_total_amount'] = round($datos['pending_total_amount'], 2);
            $resumen['by_currency'][$moneda]['due_soon']['amount'] = round($datos['due_soon']['amount'], 2);
            $resumen['by_currency'][$moneda]['overdue']['amount'] = round($datos['overdue']['amount'], 2);
        }

        // Los importes de primer nivel son SOLO de pesos (PES): nunca se suman pesos con otras monedas.
        if (isset($resumen['by_currency']['PES'])) {
            $resumen['due_soon']['amount'] = $resumen['by_currency']['PES']['due_soon']['amount'];
            $resumen['overdue']['amount'] = $resumen['by_currency']['PES']['overdue']['amount'];
            $resumen['pending_total_amount'] = $resumen['by_currency']['PES']['pending_total_amount'];
        }

        return $resumen;
    }

    /**
     * Una fila con su historial.
     *
     * @param int $id
     * @param int $owner_id
     * @return array|null  null si no existe o es de otro dueño.
     */
    public static function detalle($id, $owner_id)
    {
        $tracking = FceTracking::where('id', $id)->where('user_id', $owner_id)->withAll()->first();

        if (is_null($tracking)) {
            return null;
        }

        return self::fila_con_historial($tracking);
    }

    /**
     * Aplica una accion del usuario sobre un seguimiento, con la fila bloqueada dentro de una transaccion. Una
     * accion repetida (ya aceptada, ya rechazada, ya marcada...) responde igual sin cambios ni evento nuevo.
     *
     * @param int $id
     * @param int $owner_id
     * @param int|null $employee_id  Usuario que la registra (null si es el dueño).
     * @param array $datos  action, date, reason, agent_name, notes.
     * @return array  La fila con sus estados efectivos y su historial.
     *
     * @throws \DomainException  404 si no existe; 422 con el mensaje si algo la impide.
     */
    public static function aplicar_accion($id, $owner_id, $employee_id, $datos)
    {
        $accion = isset($datos['action']) ? (string) $datos['action'] : '';

        return DB::transaction(function () use ($id, $owner_id, $employee_id, $datos, $accion) {

            $tracking = FceTracking::where('id', $id)->where('user_id', $owner_id)->lockForUpdate()->first();

            if (is_null($tracking)) {
                throw new DomainException('El seguimiento no existe.', 404);
            }

            if (!in_array($accion, self::ACCIONES, true)) {
                throw new DomainException('Elegí una acción válida para la factura.', 422);
            }

            $fecha = self::fecha_de_la_accion($accion, $datos);

            $motivo = isset($datos['reason']) ? trim((string) $datos['reason']) : '';

            if ($accion === 'reject' && $motivo === '') {
                throw new DomainException('Escribí el motivo del rechazo', 422);
            }

            self::validar_fecha($accion, $datos, $fecha);

            $cambios = [];
            $evento = null;

            switch ($accion) {

                case 'accept':
                    if ($tracking->acceptance_status !== 'accepted') {
                        $cambios = ['acceptance_status' => 'accepted', 'acceptance_status_date' => $fecha, 'rejection_reason' => null];
                        $evento = [$tracking->acceptance_status, 'accepted', null];
                    }
                    break;

                case 'reject':
                    if ($tracking->acceptance_status !== 'rejected') {
                        $cambios = ['acceptance_status' => 'rejected', 'acceptance_status_date' => $fecha, 'rejection_reason' => mb_substr($motivo, 0, 255)];
                        $evento = [$tracking->acceptance_status, 'rejected', mb_substr($motivo, 0, 255)];
                    }
                    break;

                case 'reset_pending':
                    if ($tracking->acceptance_status !== 'pending') {
                        $cambios = ['acceptance_status' => 'pending', 'acceptance_status_date' => null, 'rejection_reason' => null];
                        $evento = [$tracking->acceptance_status, 'pending', null];
                    }
                    break;

                case 'transfer_to_agent':
                    if (!(int) $tracking->transferred_to_agent) {
                        $agente = isset($datos['agent_name']) && trim((string) $datos['agent_name']) !== ''
                            ? mb_substr(trim((string) $datos['agent_name']), 0, 120)
                            : self::AGENTE_POR_DEFECTO;
                        $cambios = ['transferred_to_agent' => 1, 'transferred_at' => $fecha, 'agent_name' => $agente];
                        $evento = [null, null, $agente];
                    }
                    break;

                case 'undo_transfer':
                    if ((int) $tracking->transferred_to_agent) {
                        $cambios = ['transferred_to_agent' => 0, 'transferred_at' => null, 'agent_name' => null];
                        $evento = [null, null, null];
                    }
                    break;

                case 'mark_collected':
                    if (self::tiene_deuda_en_cuenta_corriente($tracking)) {
                        throw new DomainException('El cobro de esta factura se registra en la cuenta corriente del cliente', 422);
                    }
                    if (is_null($tracking->manual_collected_at)) {
                        $cambios = ['manual_collected_at' => $fecha];
                        $evento = [null, null, $fecha];
                    }
                    break;

                case 'unmark_collected':
                    if (!is_null($tracking->manual_collected_at)) {
                        $cambios = ['manual_collected_at' => null];
                        $evento = [null, null, null];
                    }
                    break;

                case 'notes':
                    $notas = isset($datos['notes']) ? trim((string) $datos['notes']) : '';
                    if ($notas !== (string) $tracking->notes) {
                        $cambios = ['notes' => $notas === '' ? null : $notas];
                        $evento = [null, null, null];
                    }
                    break;
            }

            if (!is_null($evento)) {

                $cambios['employee_id'] = $employee_id;

                $tracking->update($cambios);

                FceTrackingEvent::create([
                    'user_id'         => $owner_id,
                    'fce_tracking_id' => $tracking->id,
                    'action'          => $accion,
                    'from_status'     => $evento[0],
                    'to_status'       => $evento[1],
                    'detail'          => $evento[2],
                    'employee_id'     => $employee_id,
                ]);
            }

            return self::fila_con_historial(FceTracking::where('id', $tracking->id)->withAll()->first());
        });
    }

    /**
     * Fecha de la accion: la enviada o hoy.
     *
     * @param string $accion
     * @param array $datos
     * @return string|null  'Y-m-d' (null en las acciones que no llevan fecha).
     */
    protected static function fecha_de_la_accion($accion, $datos)
    {
        if (!in_array($accion, ['accept', 'reject', 'transfer_to_agent', 'mark_collected'], true)) {
            return null;
        }

        if (!isset($datos['date']) || trim((string) $datos['date']) === '') {
            return Carbon::now()->format('Y-m-d');
        }

        return substr(trim((string) $datos['date']), 0, 10);
    }

    /**
     * Valida la fecha de las acciones que la llevan: formato correcto y no posterior a hoy.
     *
     * @param string $accion
     * @param array $datos
     * @param string|null $fecha
     * @return void
     *
     * @throws \DomainException  422.
     */
    protected static function validar_fecha($accion, $datos, $fecha)
    {
        if (is_null($fecha)) {
            return;
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || !checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))) {
            throw new DomainException('La fecha no es válida', 422);
        }

        if ($fecha > Carbon::now()->format('Y-m-d')) {
            throw new DomainException('La fecha no puede ser posterior a hoy', 422);
        }
    }

    /**
     * Todas las filas del dueño, calculadas, en el orden de insercion.
     *
     * @param int $owner_id
     * @param int|null $client_id  Filtro opcional.
     * @return array
     */
    protected static function filas_del_duenio($owner_id, $client_id = null)
    {
        $consulta = FceTracking::where('user_id', $owner_id);

        if (!is_null($client_id)) {
            $consulta->where('client_id', $client_id);
        }

        $trackings = $consulta->orderBy('id')->get();

        return self::armar_filas($trackings);
    }

    /**
     * Una fila con su historial.
     *
     * @param \App\Models\FceTracking $tracking
     * @return array
     */
    protected static function fila_con_historial($tracking)
    {
        $fila = self::armar_filas(collect([$tracking]))[0];

        $fila['events'] = $tracking->events->map(function ($evento) {
            return [
                'id'          => $evento->id,
                'action'      => $evento->action,
                'from_status' => $evento->from_status,
                'to_status'   => $evento->to_status,
                'detail'      => $evento->detail,
                'employee_id' => $evento->employee_id,
                'created_at'  => (string) $evento->created_at,
            ];
        })->values()->all();

        return $fila;
    }

    /**
     * Arma las filas de la API cargando de una sola vez comprobantes, clientes, deudas y notas de credito.
     *
     * @param \Illuminate\Support\Collection $trackings
     * @return array
     */
    protected static function armar_filas($trackings)
    {
        if ($trackings->isEmpty()) {
            return [];
        }

        $hoy = Carbon::now()->format('Y-m-d');

        $ticket_ids = $trackings->pluck('afip_ticket_id')->all();

        // Columnas explicitas: nunca `request` ni `response` (XML de ARCA de varios KB por comprobante).
        $tickets = DB::table('afip_tickets')
            ->whereIn('id', $ticket_ids)
            ->select('id', 'importe_total', 'afip_fecha_emision', 'created_at', 'punto_venta', 'cbte_numero', 'cbte_letra', 'cbte_tipo', 'moneda_id')
            ->get()
            ->keyBy('id');

        $clientes = DB::table('clients')->whereIn('id', $trackings->pluck('client_id')->filter()->unique()->all())->pluck('name', 'id');

        $notas = DB::table('afip_tickets')
            ->whereIn('sale_afip_ticket_id', $ticket_ids)
            ->where('resultado', 'A')
            ->whereNull('deleted_at')
            ->selectRaw('sale_afip_ticket_id, SUM(CAST(importe_total AS DECIMAL(30,2))) as total')
            ->groupBy('sale_afip_ticket_id')
            ->pluck('total', 'sale_afip_ticket_id');

        $ventas_de = self::ventas_con_deuda($trackings->pluck('sale_id')->filter()->unique()->all());

        $deudas = self::deudas_por_venta(collect($ventas_de)->flatten()->unique()->all());

        $filas = [];

        foreach ($trackings as $tracking) {

            $ticket = $tickets->get($tracking->afip_ticket_id);

            if (is_null($ticket)) {
                continue;
            }

            $total = (float) $ticket->importe_total;

            $ids_de_venta = isset($ventas_de[$tracking->sale_id]) ? $ventas_de[$tracking->sale_id] : [];

            $cobro = self::calcular_cobro($tracking, $total, $ids_de_venta, $deudas);

            $anulada = FceTrackingStatusResolver::is_cancelled_by_credit_note($total, isset($notas[$ticket->id]) ? $notas[$ticket->id] : 0);

            $emision = !empty($ticket->afip_fecha_emision) ? substr($ticket->afip_fecha_emision, 0, 10) : Carbon::parse($ticket->created_at)->format('Y-m-d');

            $aceptacion = FceTrackingStatusResolver::effective_acceptance($tracking->acceptance_status, self::dia($tracking->acceptance_deadline), $hoy);

            $base = [
                'payment_due_date'         => self::dia($tracking->payment_due_date),
                'acceptance_deadline'      => self::dia($tracking->acceptance_deadline),
                'acceptance'               => $aceptacion,
                'collection'               => $cobro['collection'],
                'cancelled_by_credit_note' => $anulada,
            ];

            $alertas = FceTrackingStatusResolver::alerts($base, $hoy);

            $filas[] = [
                'id'                         => (int) $tracking->id,
                'afip_ticket_id'             => (int) $tracking->afip_ticket_id,
                'sale_id'                    => is_null($tracking->sale_id) ? null : (int) $tracking->sale_id,
                'client_id'                  => is_null($tracking->client_id) ? null : (int) $tracking->client_id,
                'client_name'                => isset($clientes[$tracking->client_id]) ? $clientes[$tracking->client_id] : null,
                'number'                     => str_pad((string) $ticket->punto_venta, 4, '0', STR_PAD_LEFT).'-'.str_pad((string) $ticket->cbte_numero, 8, '0', STR_PAD_LEFT),
                'punto_venta'                => (int) $ticket->punto_venta,
                'cbte_numero'                => (int) $ticket->cbte_numero,
                'cbte_letra'                 => $ticket->cbte_letra,
                'cbte_tipo'                  => (int) $ticket->cbte_tipo,
                'issue_date'                 => $emision,
                'total'                      => $total,
                'currency'                   => $ticket->moneda_id,
                'payment_due_date'           => $base['payment_due_date'],
                'payment_due_date_estimated' => (bool) $tracking->payment_due_date_estimated,
                'acceptance_deadline'        => $base['acceptance_deadline'],
                'acceptance'                 => $aceptacion,
                'acceptance_status_date'     => self::dia($tracking->acceptance_status_date),
                'rejection_reason'           => $tracking->rejection_reason,
                'transferred_to_agent'       => (bool) $tracking->transferred_to_agent,
                'transferred_at'             => self::dia($tracking->transferred_at),
                'agent_name'                 => $tracking->agent_name,
                'collection'                 => $cobro['collection'],
                'collected_amount'           => $cobro['collected'],
                'pending_amount'             => $cobro['pending'],
                'manual_collected_at'        => self::dia($tracking->manual_collected_at),
                'overdue'                    => in_array('overdue', $alertas, true),
                'days_to_due'                => is_null($base['payment_due_date']) ? null : FceTrackingStatusResolver::days_to_due($base['payment_due_date'], $hoy),
                'cancelled_by_credit_note'   => $anulada,
                'alerts'                     => $alertas,
                'notes'                      => $tracking->notes,
            ];
        }

        return $filas;
    }

    /**
     * Para cada venta de los seguimientos, las ventas cuyas deudas cuentan: ella misma o, si es una venta
     * consolidada (contenedora sin deuda propia), las ventas originales que agrupa.
     *
     * @param array $sale_ids
     * @return array  sale_id => [ids de venta con deuda].
     */
    protected static function ventas_con_deuda($sale_ids)
    {
        if (empty($sale_ids)) {
            return [];
        }

        $hijas = DB::table('sales')->whereIn('consolidacion_facturacion_id', $sale_ids)->select('id', 'consolidacion_facturacion_id')->get();

        $por_contenedora = [];

        foreach ($hijas as $hija) {
            $por_contenedora[$hija->consolidacion_facturacion_id][] = (int) $hija->id;
        }

        $resultado = [];

        foreach ($sale_ids as $sale_id) {
            $resultado[$sale_id] = isset($por_contenedora[$sale_id]) ? $por_contenedora[$sale_id] : [(int) $sale_id];
        }

        return $resultado;
    }

    /**
     * Deudas de cuenta corriente (movimientos con debe) agrupadas por venta.
     *
     * @param array $sale_ids
     * @return array  sale_id => [['debe' => x, 'status' => s, 'pagandose' => y], ...].
     */
    protected static function deudas_por_venta($sale_ids)
    {
        if (empty($sale_ids)) {
            return [];
        }

        $movimientos = DB::table('current_acounts')
            ->whereIn('sale_id', $sale_ids)
            ->where('debe', '>', 0)
            ->whereIn('status', ['sin_pagar', 'pagandose', 'pagado'])
            ->select('sale_id', 'debe', 'status', 'pagandose')
            ->get();

        $resultado = [];

        foreach ($movimientos as $movimiento) {
            $resultado[$movimiento->sale_id][] = $movimiento;
        }

        return $resultado;
    }

    /**
     * Estado de cobro de una factura a partir de las deudas de su venta.
     *
     * @param \App\Models\FceTracking $tracking
     * @param float $total  Importe de la factura.
     * @param array $ids_de_venta  Ventas cuyas deudas cuentan.
     * @param array $deudas  Deudas por venta.
     * @return array  collection (collected|partial|uncollected|no_account), collected, pending.
     */
    protected static function calcular_cobro($tracking, $total, $ids_de_venta, $deudas)
    {
        $debe = 0.0;
        $cobrado = 0.0;
        $hay_deuda = false;

        foreach ($ids_de_venta as $sale_id) {

            if (!isset($deudas[$sale_id])) {
                continue;
            }

            foreach ($deudas[$sale_id] as $movimiento) {

                $hay_deuda = true;
                $debe += (float) $movimiento->debe;

                if ($movimiento->status === 'pagado') {
                    $cobrado += (float) $movimiento->debe;
                } elseif ($movimiento->status === 'pagandose') {
                    $cobrado += (float) $movimiento->pagandose;
                }
            }
        }

        if (!$hay_deuda) {

            if (!is_null($tracking->manual_collected_at)) {
                return ['collection' => 'collected', 'collected' => round($total, 2), 'pending' => 0.0];
            }

            return ['collection' => 'no_account', 'collected' => 0.0, 'pending' => round($total, 2)];
        }

        $pendiente = max(0.0, round($debe - $cobrado, 2));

        if ($pendiente <= 0.01) {
            return ['collection' => 'collected', 'collected' => round($cobrado, 2), 'pending' => 0.0];
        }

        return [
            'collection' => $cobrado > 0 ? 'partial' : 'uncollected',
            'collected'  => round($cobrado, 2),
            'pending'    => $pendiente,
        ];
    }

    /**
     * ¿La venta de la factura tiene deuda en cuenta corriente? (entonces el cobro no se marca a mano).
     *
     * @param \App\Models\FceTracking $tracking
     * @return bool
     */
    protected static function tiene_deuda_en_cuenta_corriente($tracking)
    {
        if (is_null($tracking->sale_id)) {
            return false;
        }

        $ids = self::ventas_con_deuda([$tracking->sale_id])[$tracking->sale_id];

        return DB::table('current_acounts')
            ->whereIn('sale_id', $ids)
            ->where('debe', '>', 0)
            ->whereIn('status', ['sin_pagar', 'pagandose', 'pagado'])
            ->exists();
    }

    /**
     * Los primeros 10 caracteres de una fecha (o null).
     *
     * @param mixed $valor
     * @return string|null
     */
    protected static function dia($valor)
    {
        return empty($valor) ? null : substr((string) $valor, 0, 10);
    }
}
