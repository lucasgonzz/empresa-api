<?php

namespace App\Http\Controllers\Helpers\client;

use App\Http\Controllers\Helpers\AjustesDeClienteEsquemaHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\Client;
use App\Models\Discount;
use App\Models\Surchage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AjustesDeVentaDelClienteHelper
{
    /** Clave compartida con Vender y la tienda. El catálogo no la asigna a ningún dueño. */
    public const EXTENSION = 'descuentos_recargos_por_cliente';

    /** Preferencias del cliente que Vender puede aplicar al seleccionarlo. */
    private const PREFERENCES = [
        'discounts_in_services',
        'surchages_in_services',
        'discounts_in_article_prices',
        'surchages_in_article_prices',
    ];

    /**
     * Guarda solo los campos enviados. Conserva la selección y las opciones si un cliente de API
     * anterior hace una edición parcial o si el comercio tiene la extensión deshabilitada.
     */
    public static function sync(Client $client, Request $request): void
    {
        $fields = array_merge(['discounts', 'surchages'], self::PREFERENCES);
        if (!$request->hasAny($fields) || !UserHelper::hasExtencion(self::EXTENSION)) {
            return;
        }

        if (!AjustesDeClienteEsquemaHelper::hay_tablas_de_cliente()) {
            return;
        }

        DB::transaction(function () use ($client, $request) {
            // Serializa cambios de opciones y vínculos de la misma ficha.
            $locked_client = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();

            if ($request->has('discounts')) {
                $locked_client->discounts()->sync(self::ids_del_comercio(Discount::class, $request->input('discounts'), $client->user_id));
            }

            if ($request->has('surchages')) {
                $locked_client->surchages()->sync(self::ids_del_comercio(Surchage::class, $request->input('surchages'), $client->user_id));
            }

            // Las cuatro columnas llegan juntas. Si todavía se está migrando, la ficha sigue operativa.
            if ($request->hasAny(self::PREFERENCES) && Schema::hasColumns('clients', self::PREFERENCES)) {
                foreach (self::PREFERENCES as $field) {
                    if ($request->has($field)) {
                        $locked_client->{$field} = $request->boolean($field);
                    }
                }

            }

            // Guarda las opciones y actualiza la marca que usa la sincronización offline de clientes.
            $locked_client->touch();
        }, 3);
    }

    /**
     * Acepta ids o modelos del formulario. Ignora ajustes inexistentes, borrados o de otro comercio.
     *
     * @return int[]
     */
    private static function ids_del_comercio(string $model, $items, int $owner_id): array
    {
        $ids = [];

        foreach (is_array($items) ? $items : [] as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : $item;
            if (filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
                $ids[] = (int) $id;
            }
        }

        if (!$ids) {
            return [];
        }

        return $model::where('user_id', $owner_id)->whereIn('id', array_unique($ids))->pluck('id')->all();
    }
}
