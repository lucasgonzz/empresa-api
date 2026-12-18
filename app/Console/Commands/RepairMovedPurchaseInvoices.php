<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\providerOrder\MovedPurchaseInvoiceRepairHelper;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Revisa `audit_logs` y devuelve a su compra las facturas de compra que el formulario reubicó sin
 * querer (misión soporte-t243-m79, ticket 243, Ferretotal).
 *
 * Por defecto SOLO SIMULA (cero escrituras). Para escribir exige `--aplicar`, `--negocio`, `--huella`
 * (la que imprimió la simulación revisada) y `--respaldo` (JSON absoluto que todavía no existe). Toda
 * la lógica vive en `MovedPurchaseInvoiceRepairHelper`: esto es solo la cáscara (opciones, salida y
 * código de salida). Operación manual: no se agenda ni corre sola en un upgrade.
 *
 * Código compatible con PHP 7.4 (producción).
 */
class RepairMovedPurchaseInvoices extends Command
{
    protected $signature = 'soporte:reparar-facturas-de-compra-movidas
        {--negocio= : id del dueño (users.owner_id IS NULL). Sin él recorre todos los dueños (solo simulación)}
        {--desde= : AAAA-MM-DD, primer día del movimiento a revisar (audit_logs.created_at)}
        {--hasta= : AAAA-MM-DD, último día, inclusive}
        {--facturas= : ids de provider_order_afip_tickets separados por coma}
        {--aplicar : escribe. Exige --negocio, --huella y --respaldo}
        {--huella= : SHA-256 que imprimió la simulación revisada}
        {--respaldo= : ruta ABSOLUTA del JSON (al aplicar no debe existir; al revertir debe existir)}
        {--revertir : deshace lo aplicado según --respaldo (sin --aplicar solo simula la reversión)}';

    protected $description = 'Simula y repara las facturas de compra reubicadas por el model_id obsoleto del formulario, con respaldo, huella y reversión';

    /**
     * Punto de entrada: valida las opciones, simula y, si corresponde, aplica o revierte.
     *
     * @return int  0 si salió bien, 1 si una guarda o un error frenó el comando.
     */
    public function handle()
    {
        try {

            $this->use_console_request();

            if ($this->option('revertir')) {
                return $this->handle_revert();
            }

            return $this->handle_repair();

        } catch (RuntimeException $e) {

            $this->error($e->getMessage());

            return 1;

        } catch (\Throwable $e) {

            $this->error('Falló y se deshizo todo lo que estaba en curso: ' . $e->getMessage());

            return 1;
        }
    }

    /**
     * Deja un request sin ruta resuelta como request actual del proceso.
     *
     * La auditoría (`AuditContext::fuente()`) marca `source=http` si el request en curso ya tiene una
     * ruta resuelta. En un `artisan` real eso nunca pasa, pero si el comando se invoca dentro de un
     * proceso que ya atendió un request (un test, `Artisan::call` desde un controlador), la
     * reparación quedaría auditada como una edición de pantalla y se confundiría con el defecto que
     * repara. Con un request nuevo, sin ruta, las filas que escribe quedan `source=console`.
     *
     * @return void
     */
    protected function use_console_request()
    {
        app()->instance('request', Request::create('artisan', 'GET'));
    }

    /**
     * Simulación y reparación.
     *
     * @return int
     */
    protected function handle_repair()
    {
        $apply       = (bool) $this->option('aplicar');
        $owner_id    = $this->option('negocio');
        $huella      = (string) $this->option('huella');
        $backup_path = (string) $this->option('respaldo');

        // Fechas del rango: se validan antes de leer o escribir nada.
        $from = $this->date_option('desde');
        $to   = $this->date_option('hasta');

        if (!is_null($from) && !is_null($to) && strcmp($from, $to) > 0) {
            throw new RuntimeException('--desde (' . $from . ') no puede ser posterior a --hasta (' . $to . '). No se modificó nada.');
        }

        // Guardas de --aplicar: todas antes de leer o escribir nada.
        if ($apply) {

            if ($owner_id === null || $owner_id === '') {
                throw new RuntimeException('--aplicar exige --negocio=<id del dueño>. No se modificó nada.');
            }

            $this->assert_owner($owner_id);

            if (!preg_match('/^[a-f0-9]{64}$/D', $huella)) {
                throw new RuntimeException('--aplicar exige --huella con el SHA-256 que imprimió la simulación revisada. Primero simulá. No se modificó nada.');
            }

            $this->assert_backup_path_for_write($backup_path);

        } elseif ($owner_id !== null && $owner_id !== '') {

            $this->assert_owner($owner_id);
        }

        $ticket_ids = $this->ticket_ids();

        // Informes por dueño.
        $reports = [];

        if ($owner_id !== null && $owner_id !== '') {

            $reports[] = MovedPurchaseInvoiceRepairHelper::simulate((int) $owner_id, $from, $to, $ticket_ids);

        } else {

            // Solo dueños (owner_id IS NULL), de a 200, sin recorrer empleados.
            User::query()->whereNull('owner_id')->chunkById(200, function ($owners) use (&$reports, $from, $to, $ticket_ids) {
                foreach ($owners as $owner) {
                    $reports[] = MovedPurchaseInvoiceRepairHelper::simulate((int) $owner->id, $from, $to, $ticket_ids);
                }
            });
        }

        $total_reparable = 0;
        $total_ambiguous = 0;
        $all_reparable   = [];

        foreach ($reports as $report) {

            $this->print_report($report);

            $total_reparable += $report['counts']['REPARABLE'];
            $total_ambiguous += $report['counts']['AMBIGUO'];

            foreach (MovedPurchaseInvoiceRepairHelper::reparable_cases($report['cases']) as $case) {
                $all_reparable[] = $case;
            }
        }

        $current_huella = MovedPurchaseInvoiceRepairHelper::fingerprint($all_reparable);

        if (!$apply) {

            $this->line('RESUMEN dueños=' . count($reports) . ' reparables=' . $total_reparable . ' ambiguas=' . $total_ambiguous . ' huella=' . $current_huella);
            $this->line('Simulación: no se escribió nada. Para aplicar: --aplicar --negocio=<dueño> --huella=<la de arriba> --respaldo=<ruta absoluta nueva>.');

            return 0;
        }

        // Aplicar: las reparables del dueño, ya reclasificadas con los mismos filtros.
        if ($total_reparable === 0) {

            $this->info('Nada para reparar: ninguna factura reparable con estos filtros. No se escribió nada.');

            return 0;
        }

        if (!hash_equals($current_huella, $huella)) {
            throw new RuntimeException('La simulación cambió desde que la revisaste: volvé a simular y revisar antes de aplicar. No se modificó nada.');
        }

        // Respaldo ANTES de escribir; si falla, no se toca nada.
        $backup = MovedPurchaseInvoiceRepairHelper::build_backup((int) $owner_id, $current_huella, $all_reparable);

        MovedPurchaseInvoiceRepairHelper::write_backup($backup_path, $backup);

        $this->line('Respaldo escrito en ' . $backup_path);

        try {

            $result = MovedPurchaseInvoiceRepairHelper::apply_cases($all_reparable);

        } catch (\Throwable $e) {

            // Decisión: si la transacción falló y ninguna factura se movió, el respaldo no
            // corresponde a nada aplicado: se borra para no dejar un archivo que parezca una
            // reparación hecha. Si alguna se movió (no debería: es una sola transacción) se conserva.
            if (MovedPurchaseInvoiceRepairHelper::nothing_was_applied($all_reparable)) {

                @unlink($backup_path);

                throw new RuntimeException('Falló al aplicar y se deshizo todo: ' . $e->getMessage() . ' No se aplicó ningún cambio y se borró el respaldo ' . $backup_path . '.');
            }

            throw new RuntimeException('Falló al aplicar: ' . $e->getMessage() . ' Revisá las facturas: el respaldo ' . $backup_path . ' se conserva para poder revertir.');
        }

        $this->print_before_after($result);

        $this->info('Reparadas ' . count($all_reparable) . ' facturas. Para deshacer: --revertir --aplicar --respaldo=' . $backup_path);

        return 0;
    }

    /**
     * Reversión de un respaldo (simula, o escribe con --aplicar).
     *
     * @return int
     */
    protected function handle_revert()
    {
        $apply       = (bool) $this->option('aplicar');
        $backup_path = (string) $this->option('respaldo');
        $owner_id    = $this->option('negocio');

        if ($backup_path === '' || strpos($backup_path, '/') !== 0) {
            throw new RuntimeException('--revertir exige --respaldo con la ruta ABSOLUTA del JSON que escribió la reparación. No se modificó nada.');
        }

        if (!is_file($backup_path)) {
            throw new RuntimeException('El --respaldo ' . $backup_path . ' no existe. No se modificó nada.');
        }

        if ($owner_id !== null && $owner_id !== '') {
            $this->assert_owner($owner_id);
        }

        $backup = MovedPurchaseInvoiceRepairHelper::read_backup(
            $backup_path,
            ($owner_id !== null && $owner_id !== '') ? (int) $owner_id : null
        );

        $this->assert_owner($backup['negocio']);

        $plan = MovedPurchaseInvoiceRepairHelper::revert_plan($backup);

        foreach ($plan as $item) {

            if ($item['accion'] === 'revertir') {
                $this->line('REVERTIR factura=' . $item['factura_id'] . ': vuelve de la compra ' . $item['origen'] . ' a la compra ' . $item['destino']);
            } elseif ($item['accion'] === 'ya_revertido') {
                $this->line('factura=' . $item['factura_id'] . ': ya revertido (está en la compra ' . $item['destino'] . ')');
            } else {
                $this->line('factura=' . $item['factura_id'] . ': no se toca (' . $item['motivo'] . '; está en ' . (is_null($item['actual']) ? 'ninguna compra o no existe' : 'la compra ' . $item['actual']) . ')');
            }
        }

        if (!$apply) {

            $this->line('Simulación de la reversión: no se escribió nada. Para deshacer: agregá --aplicar.');

            return 0;
        }

        $result = MovedPurchaseInvoiceRepairHelper::apply_revert($plan);

        if (count($result) === 0) {

            $this->info('Nada para revertir: ya revertido o sin facturas en el origen. No se escribió nada.');

            return 0;
        }

        $this->print_before_after($result);

        $this->info('Reversión aplicada.');

        return 0;
    }

    /**
     * Valida que el id sea de un dueño (users.owner_id IS NULL), no de un empleado.
     *
     * @param  mixed  $owner_id
     * @return void
     *
     * @throws \RuntimeException
     */
    protected function assert_owner($owner_id)
    {
        $owner = ctype_digit((string) $owner_id) ? User::find((int) $owner_id) : null;

        if (is_null($owner) || !is_null($owner->owner_id)) {
            throw new RuntimeException('--negocio=' . $owner_id . ' no es el id de un dueño de comercio (un empleado tiene dueño). Pasá el id del dueño. No se modificó nada.');
        }
    }

    /**
     * Valida la ruta del respaldo al aplicar: absoluta y que todavía no exista (no se pisa nada).
     *
     * @param  string  $path
     * @return void
     *
     * @throws \RuntimeException
     */
    protected function assert_backup_path_for_write($path)
    {
        if ($path === '' || strpos($path, '/') !== 0) {
            throw new RuntimeException('--aplicar exige --respaldo con una ruta ABSOLUTA (que empiece con /). No se modificó nada.');
        }

        if (file_exists($path)) {
            throw new RuntimeException('El --respaldo ' . $path . ' ya existe: elegí otra ruta, no se pisa un respaldo. No se modificó nada.');
        }

        if (!is_dir(dirname($path)) || !is_writable(dirname($path))) {
            throw new RuntimeException('No se puede escribir en la carpeta de --respaldo (' . dirname($path) . '). No se modificó nada.');
        }
    }

    /**
     * Valor de una opción de fecha (`desde` o `hasta`), validado: formato AAAA-MM-DD y fecha real.
     *
     * @param  string  $name  Nombre de la opción, sin los guiones.
     * @return string|null  La fecha, o null si no se pasó.
     *
     * @throws \RuntimeException Si no es una fecha AAAA-MM-DD válida.
     */
    protected function date_option($name)
    {
        $raw = $this->option($name);

        if ($raw === null || $raw === '') {
            return null;
        }

        $raw = (string) $raw;

        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $raw) ? \DateTime::createFromFormat('!Y-m-d', $raw) : false;

        if ($date === false || $date->format('Y-m-d') !== $raw) {
            throw new RuntimeException('--' . $name . ' tiene que ser una fecha real con formato AAAA-MM-DD (por ejemplo 2026-12-18). Recibí "' . $raw . '". No se modificó nada.');
        }

        return $raw;
    }

    /**
     * Ids de facturas pedidos con --facturas.
     *
     * @return array<int,int>
     *
     * @throws \RuntimeException
     */
    protected function ticket_ids()
    {
        $raw = (string) $this->option('facturas');

        if ($raw === '') {
            return [];
        }

        $ids = [];

        foreach (explode(',', $raw) as $piece) {

            $piece = trim($piece);

            if (!ctype_digit($piece)) {
                throw new RuntimeException('--facturas tiene que ser una lista de ids separados por coma. Recibí "' . $raw . '".');
            }

            $ids[] = (int) $piece;
        }

        return $ids;
    }

    /**
     * Imprime el informe de un dueño: contadores y una línea por factura candidata.
     *
     * @param  array  $report  Informe de `MovedPurchaseInvoiceRepairHelper::simulate`.
     * @return void
     */
    protected function print_report(array $report)
    {
        $counts = $report['counts'];

        $this->line('Dueño ' . $report['owner_id']);
        $this->line('  primer movimiento incorrecto: ' . (is_null($report['first_wrong_movement']) ? 'ninguno' : $report['first_wrong_movement'])
            . ' (la auditoría existe desde el 30/9/2026: lo anterior no se puede reconstruir)');
        $this->line('  filas leídas=' . $report['rows_read']
            . ' vínculos iniciales=' . $report['initial_links']
            . ' reubicaciones=' . $report['relocations']
            . ' facturas candidatas=' . count($report['cases']));
        $this->line('  reparables=' . $counts['REPARABLE']
            . ' ambiguas=' . $counts['AMBIGUO']
            . ' ya en origen=' . $counts['YA_EN_ORIGEN']
            . ' borradas=' . $counts['FACTURA_BORRADA']);

        if (count($counts['motivos']) > 0) {

            $reasons = [];

            foreach ($counts['motivos'] as $reason => $quantity) {
                $reasons[] = $reason . ': ' . $quantity;
            }

            $this->line('  ambiguas por motivo: ' . implode(', ', $reasons));
        }

        foreach ($report['cases'] as $case) {
            $this->line(MovedPurchaseInvoiceRepairHelper::case_line($case));
        }
    }

    /**
     * Imprime el antes y el después de cada compra tocada.
     *
     * @param  array  $result  [id de compra => ['antes' => foto, 'despues' => foto]].
     * @return void
     */
    protected function print_before_after(array $result)
    {
        foreach ($result as $order_id => $item) {

            $this->line('Compra ' . $order_id . ': antes ' . $this->describe_snapshot($item['antes']) . ' | después ' . $this->describe_snapshot($item['despues']));
        }
    }

    /**
     * Texto corto de la foto de una compra y su cuenta corriente.
     *
     * @param  array  $snapshot
     * @return string
     */
    protected function describe_snapshot(array $snapshot)
    {
        $order = $snapshot['compra'];
        $movement = $snapshot['current_acount'];

        return 'total=' . (is_null($order) ? '-' : $order['total'])
            . ' total_iva=' . (is_null($order) || is_null($order['total_iva']) ? '-' : $order['total_iva'])
            . ' debe=' . (is_null($movement) ? '-' : $movement['debe'])
            . ' saldo=' . (is_null($movement) || is_null($movement['saldo']) ? '-' : $movement['saldo']);
    }
}
