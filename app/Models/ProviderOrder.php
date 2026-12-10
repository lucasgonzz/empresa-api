<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderOrder extends Model
{
    protected $guarded = [];

    protected $appends = ['iva_breakdown'];

    // Prompt 513: `precios_incluyen_iva` se guarda como tinyint; se castea a bool para que el
    // front reciba/consuma siempre true/false y no 0/1.
    protected $casts = [
        'precios_incluyen_iva' => 'boolean',
    ];

    public function toArray()
    {
        // Al reabrir/editar una compra no reenviar el código del último proveedor de cada artículo.
        // Se proyecta sólo la respuesta de la compra; el campo escalar del catálogo no se modifica.
        if ($this->relationLoaded('articles')) {
            $this->loadMissing('articles.providers');
        }
        $datos = parent::toArray();
        if ($this->relationLoaded('articles') && isset($datos['articles'])) {
            foreach ($this->articles as $indice => $article) {
                $datos['articles'][$indice]['provider_code'] = \App\Services\Compras\CodigosDeProveedor::codigo_para($article, $this->provider_id);
            }
        }
        return $datos;
    }

    function scopeWithAll($query) {
        $query->with('articles.addresses', 'articles.images', 'articles.providers', 'provider', 'provider_order_afip_tickets.provider_order_afip_ticket_ivas', 'provider_order_status', 'provider_order_extra_costs', 'provider_order_discounts');

        /*
         * Cuántos escaneos de factura tuvo la compra (misión historial-escaneos-compra). Es un
         * count por SQL y no la relación cargada: el listado solo necesita saber SI hay
         * historial para mostrar el botón, no traer los resultados de cada escaneo (que pesan
         * decenas de KB). El detalle se pide recién al abrir el historial.
         * Llega como `provider_order_scans_count`.
         */
        if (self::tabla_de_escaneos_existe()) {
            $query->withCount('provider_order_scans');
        }
    }

    /**
     * ¿Existe la tabla `provider_order_scans` en la base de este cliente?
     *
     * 🔴 Sin esta guarda, un cliente al que le falta esa migración (hay bases con huecos en la
     * tabla `migrations`, ver el gap histórico de clientes migrados) dejaría con error 500 TODO
     * el módulo de compras —el listado, el show, el PDF—, cuando antes solo fallaba el endpoint
     * propio del escaneo. El contador es un extra de presentación: si la tabla no está, la
     * compra viaja sin él y el botón de historial simplemente no aparece.
     *
     * Se memoriza por proceso: es una consulta al information_schema y el listado la llamaría
     * en cada request.
     *
     * @return bool
     */
    protected static function tabla_de_escaneos_existe() {
        static $existe = null;

        if (is_null($existe)) {
            $existe = \Illuminate\Support\Facades\Schema::hasTable('provider_order_scans');
        }

        return $existe;
    }

    /**
     * Los escaneos de factura que tuvo la compra, en cualquier estado (misión
     * historial-escaneos-compra). Solo lectura desde acá: quien los crea y los gestiona es
     * ProviderOrderScanController.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    function provider_order_scans() {
        return $this->hasMany(ProviderOrderScan::class);
    }

    function provider_order_discounts() {
        return $this->hasMany(ProviderOrderDiscount::class);
    }

    function provider_order_afip_tickets() {
        return $this->hasMany('App\Models\ProviderOrderAfipTicket');
    }

    function current_acount() {
        return $this->hasOne('App\Models\CurrentAcount');
    }

    function provider() {
        return $this->belongsTo('App\Models\Provider');
    }

    function provider_order_status() {
        return $this->belongsTo('App\Models\ProviderOrderStatus');
    }

    function articles() {
        return $this->belongsToMany('App\Models\Article')->withTrashed()->withPivot('amount', 'cost', 'notes', 'received', 'iva_id', 'received_cost', 'update_cost', 'update_cost_explicit', 'overwrite_negative_stock', 'cost_in_dollars', 'add_to_articles', 'update_provider', 'update_provider_explicit', 'address_id', 'price', 'discount', 'lot_code', 'lot_expiration_date');
    }

    function provider_order_extra_costs() {
        return $this->hasMany(ProviderOrderExtraCost::class);
    }

    public function getIvaBreakdownAttribute()
    {
        // Usamos tu método existente
        $breakdown = $this->get_iva_breakdown(); // [iva_id => ['neto'=>x, 'iva'=>y]]

        if (empty($breakdown)) {
            return [];
        }

        // Traemos las alícuotas para poder devolver algo útil al front
        $iva_ids = array_keys($breakdown);

        // Ajustá el namespace/modelo si tu Iva está en otro path
        $ivas = \App\Models\Iva::whereIn('id', $iva_ids)->get()->keyBy('id');

        $result = [];

        foreach ($breakdown as $iva_id => $values) {
            $iva = $ivas->get($iva_id);

            $result[] = [
                'iva_id'       => (int) $iva_id,
                'percentage'   => $iva ? (float) ($iva->percentage ?? 0) : null, // ajustá si tu campo no se llama percentage
                'neto'         => round((float) $values['neto'], 2),
                'iva_importe'  => round((float) $values['iva'], 2),
            ];
        }

        // opcional: ordenar por porcentaje
        usort($result, function ($a, $b) {
            return ($a['percentage'] ?? 0) <=> ($b['percentage'] ?? 0);
        });

        return $result;
    }

    function get_iva_breakdown()
    {
        // devuelve: [iva_id => ['neto' => xx, 'iva' => yy]]
        $result = [];

        $this->loadMissing('provider_order_afip_tickets.provider_order_afip_ticket_ivas');

        foreach ($this->provider_order_afip_tickets as $ticket) {
            foreach ($ticket->provider_order_afip_ticket_ivas as $line) {
                $iva_id = $line->iva_id;

                if (!isset($result[$iva_id])) {
                    $result[$iva_id] = ['neto' => 0, 'iva' => 0];
                }

                $result[$iva_id]['neto'] += (float)$line->neto;
                $result[$iva_id]['iva']  += (float)$line->iva_importe;
            }
        }

        return $result;
    }

    /**
     * El texto que identifica esta compra en un movimiento de cuenta corriente del proveedor.
     * Si el proveedor le puso su propio numero al comprobante de esta compra, va entre parentesis.
     */
    function detalle_current_acount() {
        $detalle = 'Compra N°'.$this->num;
        if (!empty($this->numero_comprobante)) {
            $detalle .= ' ('.$this->numero_comprobante.')';
        }
        return $detalle;
    }
}
