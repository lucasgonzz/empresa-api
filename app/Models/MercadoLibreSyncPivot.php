<?php

namespace App\Models;

use App\Services\MercadoLibre\ErrorHandler;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** Proyecta el detalle por fila sin entregar diagnósticos históricos de Mercado Libre. */
class MercadoLibreSyncPivot extends Pivot
{
    /** Conserva la llave que consume el listado de sincronizaciones. */
    public function getErrorCodeAttribute($value): ?string
    {
        return ErrorHandler::mensaje_del_historial($value);
    }
}
