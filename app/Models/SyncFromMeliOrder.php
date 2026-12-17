<?php

namespace App\Models;

use App\Services\MercadoLibre\ErrorHandler;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SyncFromMeliOrder extends Model
{
    protected $guarded = [];

    /** El diagnóstico interno se conserva para soporte y no se serializa a la interfaz. */
    protected $hidden = ['error_message_crudo'];

    /** Expone las indicaciones preparadas por ComercioCity, también en registros históricos. */
    public function getErrorMessageAttribute($value): ?string
    {
        return ErrorHandler::mensaje_del_historial($value, $this->attributes['error_message_crudo'] ?? null);
    }


    function scopeWithAll($q) {
        $q->with('meli_orders');
    }

    function meli_orders() {
        return $this->belongsToMany(MeliOrder::class)->using(MercadoLibreSyncPivot::class)->withPivot('status', 'error_code');
    }
}
