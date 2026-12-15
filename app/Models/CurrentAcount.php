<?php

namespace App\Models;

use App\Http\Controllers\Helpers\Devoluciones\VarianteEnNotaCreditoEsquemaHelper;
use App\Models\Relations\RenglonesDeVenta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CurrentAcount extends Model
{
    protected $guarded = [];

    // protected $appends = ['moneda_id'];

    /**
     * `to_pay_ids`: ids de los débitos a los que se dirigió un pago a VARIOS movimientos (misión
     * pago-cc-multiples-movimientos, 22/10/2026). Se guarda como JSON en una columna text; null si el
     * pago no fue a varios movimientos.
     *
     * @var array
     */
    protected $casts = [
        'to_pay_ids' => 'array',
    ];

    /**
     * Baja en cascada de los certificados de retención del cobro (misión
     * compras-factura-manual-alicuotas, 17/9/2026, parte C).
     *
     * 🔴 VA ACÁ Y NO EN CurrentAcountController::delete(). Un certificado de
     * `retenciones_sufridas` es el papel de una retención que se practicó AL COBRAR: si el cobro
     * se borra, la retención no existió. Dejándolo en el controller, cualquier otro camino que
     * borre un `CurrentAcount` (los comandos de integridad, la limpieza de pagos provisorios, un
     * borrado en cascada de una venta) dejaría el certificado huérfano — y un certificado huérfano
     * no se ve en ninguna pantalla pero SÍ lo suma la Posición Fiscal, o sea que le baja el IVA a
     * pagar del período por un cobro que ya no está.
     *
     * ⚠️ Un `CurrentAcount::where(...)->delete()` por query builder NO dispara este evento. Hoy no
     * hay ninguno en el código que borre cobros así; si mañana aparece, tiene que limpiar los
     * certificados a mano.
     *
     * @return void
     */
    protected static function boot()
    {
        parent::boot();

        static::deleting(function ($current_acount) {

            RetencionSufrida::where('current_acount_id', $current_acount->id)->delete();

            // Un movimiento puede ser deuda o fuente de crédito. Dejar uno de los dos lados
            // huérfano rompe el próximo recálculo y vuelve imposible la baja legítima del pago.
            $current_acount->pagado_por()->detach();
            $current_acount->pagando_a()->detach();
            foreach ($current_acount->pagando_las_comisiones as $comision) {
                if ($comision->status === 'active') {
                    $comision->status = 'inactive';
                    $comision->save();
                }
            }
            // El recálculo activa con la fuente vigente o revierte si la venta dejó de estar
            // saldada. La fuente borrada no puede quedar como respaldo de la liquidación nueva.
            $current_acount->pagando_las_comisiones()->detach();

            $con_lista = \Illuminate\Support\Facades\Schema::hasColumn('current_acounts', 'to_pay_ids');
            $dirigidos = static::where('credit_account_id', $current_acount->credit_account_id)
                ->where(function ($query) use ($current_acount, $con_lista) {
                    $query->where('to_pay_id', $current_acount->id);
                    if ($con_lista) {
                        $query->orWhereNotNull('to_pay_ids');
                    }
                })->get();
            foreach ($dirigidos as $dirigido) {
                $ids = $dirigido->to_pay_ids;
                $cambios = [];
                if ((int) $dirigido->to_pay_id === (int) $current_acount->id) {
                    $cambios['to_pay_id'] = null;
                }
                if (is_array($ids) && in_array((int) $current_acount->id, array_map('intval', $ids), true)) {
                    $restantes = array_values(array_filter($ids, function ($id) use ($current_acount) {
                        return (int) $id !== (int) $current_acount->id;
                    }));
                    $cambios['to_pay_ids'] = count($restantes) >= 2 ? $restantes : null;
                    if (count($restantes) === 1) {
                        $cambios['to_pay_id'] = $restantes[0];
                    }
                }
                if (count($cambios)) {
                    $dirigido->update($cambios);
                }
            }
        });
    }

    /**
     * Los certificados de retención que se cargaron en este cobro.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function retenciones_sufridas() {
        return $this->hasMany(RetencionSufrida::class);
    }

    function user() {
        return $this->belongsTo(User::class);
    }

    // Accesor para obtener el moneda_id desde la relación credit_account
    public function getMonedaIdAttribute()
    {
        if (!is_null($this->attributes['moneda_id'])) {
            return $this->attributes['moneda_id'];
        } 
        return $this->credit_account ? $this->credit_account->moneda_id : null;
    }

    function credit_account() {
        return $this->belongsTo(CreditAccount::class);
    }

    function cheques() {
        return $this->hasMany(Cheque::class);
    }

    function surchages() {
        return $this->belongsToMany(Surchage::class)->withPivot('percentage');
    }

    function discounts() {
        return $this->belongsToMany(Discount::class)->withPivot('percentage');
    }

    /**
     * Cliente tercero que hizo el pago (misión pago-terceros-cc). Con borrados: si el tercero se elimina, el cobro sigue diciendo quién pagó.
     * No confundir con pagado_por(), que es la imputación de pagos a débitos.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function third_party_client() {
        return $this->belongsTo(Client::class, 'third_party_client_id')->withTrashed();
    }

    public function pagado_por() {
        return $this->belongsToMany('App\Models\CurrentAcount', 'pagado_por', 'debe_id', 'haber_id')->withPivot('pagado', 'total_pago', 'a_cubrir', 'fondos_iniciales', 'nuevos_fondos', 'remantente')->orderBy('created_at', 'ASC');
    }

    public function pagando_a() {
        return $this->belongsToMany('App\Models\CurrentAcount', 'pagado_por', 'haber_id', 'debe_id')->withPivot('pagado', 'total_pago', 'a_cubrir', 'fondos_iniciales', 'nuevos_fondos', 'remantente')->orderBy('created_at', 'ASC');
        
    }

    public function pagando_las_comisiones() {
        return $this->belongsToMany('App\Models\SellerCommission');
    }

    public function sale() {
        return $this->belongsTo('App\Models\Sale')->withTrashed();
    }

    public function afip_ticket() {
        return $this->hasOne(AfipTicket::class, 'nota_credito_id');
    }

    public function to_pay() {
        return $this->belongsTo(CurrentAcount::class, 'to_pay_id');
    }

    protected function newBelongsToMany(Builder $query, Model $parent, $table, $foreignPivotKey, $relatedPivotKey,
                                        $parentKey, $relatedKey, $relationName = null)
    {
        if (in_array($table, RenglonesDeVenta::TABLAS, true)) {
            return (new RenglonesDeVenta($query, $parent, $table, $foreignPivotKey, $relatedPivotKey,
                $parentKey, $relatedKey, $relationName))->con_precio_consolidado();
        }

        return parent::newBelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey,
            $parentKey, $relatedKey, $relationName);
    }

    public function articles() {
        /*
            La variante devuelta (misión variantes-mismo-articulo-en-vender, 8/10/2026) entra
            por la guarda de esquema: en la ventana del deploy la columna no existe y nombrarla
            tumba toda lectura de una NC con artículos. Ver VarianteEnNotaCreditoEsquemaHelper.
        */
        return $this->belongsToMany('App\Models\Article')->withTrashed()->withPivot(VarianteEnNotaCreditoEsquemaHelper::columnas_pivot(['amount', 'price', 'discount', 'cost', 'iva_percentage']));
    }

    public function services() {
        return $this->belongsToMany(Service::class)->withPivot('amount', 'price', 'discount');
    }

    public function budget() {
        return $this->belongsTo('App\Models\Budget');
    }

    public function order_production() {
        return $this->belongsTo('App\Models\OrderProduction');
    }

    public function provider_order() {
        return $this->belongsTo('App\Models\ProviderOrder');
    }

    public function checks() {
        return $this->hasMany('App\Models\Check');
    }

    public function current_acount_payment_methods() {
        return $this->belongsToMany('App\Models\CurrentAcountPaymentMethod')->withPivot('amount', 'bank', 'num', 'fecha_emision', 'fecha_pago', 'cobrado_at', 'check_status_id', 'credit_card_id', 'credit_card_payment_plan_id', 'amount_cotizado', 'cotizacion', 'moneda_id', 'caja_id');
    }

    public function client() {
        return $this->belongsTo('App\Models\Client');
    }

    public function provider() {
        return $this->belongsTo('App\Models\Provider');
    }

    public function seller() {
        return $this->belongsTo('App\Models\Seller');
    }

    public function nota_credito_descriptions() {
        return $this->hasMany(NotaCreditoDescription::class);
    }

    /**
     * Relaciones que necesita la pantalla "Notas de crédito" de Comprobantes para dibujar cada fila.
     *
     * Las comparten `NotaCreditoController@index` (el listado "Por fecha") y el buscador general
     * cuando se lo llama con el nombre `nota_credito` (el modo "Historico" y la paginación), para
     * que las dos formas de ver la pantalla devuelvan filas con la misma forma. Va como scope y no
     * como `withAll()` a propósito: `withAll()` es el nombre que usa el buscador general para
     * "cargá todo lo del modelo", y las cuentas corrientes comunes no lo definen.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeConRelacionesDeNotaCredito($query) {
        return $query->with(
            'afip_ticket.afip_errors',
            'afip_ticket.afip_observations',
            'sale',
            'articles',
            'discounts',
            'surchages',
            'nota_credito_descriptions',
            'client',
            'provider',
            'sale.afip_tickets'
        );
    }

    /**
     * Pagos de clientes: los movimientos `pago_from_client` que son de un cliente (no de un
     * proveedor), con las relaciones que dibuja la pantalla "Pagos de clientes" de Comprobantes.
     *
     * Lo comparten `PagoDeClienteController@index` (el listado "Por fecha") y el buscador general
     * cuando se lo llama con el nombre `pago_de_cliente` (Historico, buscador y paginado), igual
     * que `scopeConRelacionesDeNotaCredito` con las notas de crédito.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopePagosDeClientes($query) {
        return $query->where($this->getTable().'.status', 'pago_from_client')
                     ->whereNotNull($this->getTable().'.client_id')
                     ->whereNull($this->getTable().'.provider_id')
                     // 'client' agregado (grupo 332, 4/8/2026): el front lee la relacion embebida en
                     // vez de buscar en el store, que no descarga el catalogo completo de clientes.
                     ->with('current_acount_payment_methods', 'client');
    }
}
