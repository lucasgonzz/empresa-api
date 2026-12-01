<?php

namespace App\Jobs;

use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Models\VehicleCompatibilityImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Ejecuta una importación persistida y permite reintentar desde su último avance confirmado. */
class ImportVehicleCompatibility implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $timeout = 1800;

    /** Identificador persistido de la importación. */
    private $import_id;

    /** @param int $import_id Identificador de una carga de la API de compatibilidades. */
    public function __construct(int $import_id)
    {
        $this->import_id = $import_id;
    }

    /** Se ejecuta en el worker de la instalación que guardó el archivo. */
    public function handle(): void
    {
        $key = 'vehicle-compatibility-import:' . hash('sha256', DB::connection()->getDatabaseName()) . ':' . $this->import_id;
        $lock = Cache::lock($key, $this->timeout + 60);
        if (!$lock->get()) {
            // El trabajo original ya tiene el archivo y el punto de avance.
            return;
        }

        try {
            $import = VehicleCompatibilityImport::find($this->import_id);
            if ($import === null) {
                return;
            }
            if (in_array($import->status, ['completed', 'failed'], true)) {
                VehicleCompatibilityHelper::remove_import_file($import);
                return;
            }
            VehicleCompatibilityHelper::run_import($import);
        } finally {
            $lock->release();
        }
    }

    /** Registra el fallo final de worker y retira el archivo privado si quedaron intentos agotados. */
    public function failed(Throwable $error): void
    {
        $import = VehicleCompatibilityImport::find($this->import_id);
        if ($import !== null && !in_array($import->status, ['completed', 'failed'], true)) {
            VehicleCompatibilityHelper::finish_import($import, 'failed', 'No pudimos completar la importación. Volvé a subir la planilla.');
        }
    }
}
