<?php

namespace App\Http\Controllers\Helpers\data_api;

use App\Http\Controllers\Helpers\data_api\datasets\BalancesDataset;
use App\Http\Controllers\Helpers\data_api\datasets\BaseDataset;
use App\Http\Controllers\Helpers\data_api\datasets\CurrentAccountsDataset;
use App\Http\Controllers\Helpers\data_api\datasets\JournalEntriesDataset;
use App\Http\Controllers\Helpers\data_api\datasets\LotsDataset;
use App\Http\Controllers\Helpers\data_api\datasets\ProductionDataset;
use App\Http\Controllers\Helpers\data_api\datasets\PurchaseLinesDataset;
use App\Http\Controllers\Helpers\data_api\datasets\PurchasesDataset;
use App\Http\Controllers\Helpers\data_api\datasets\SaleLinesDataset;
use App\Http\Controllers\Helpers\data_api\datasets\SalesDataset;
use App\Http\Controllers\Helpers\data_api\datasets\StockDataset;
use App\Http\Controllers\Helpers\data_api\datasets\TreasuryDataset;

/**
 * Registro de los datasets de la API de datos (slug => clase).
 *
 * Es una LISTA CERRADA: un dataset nuevo se suma aca a conciencia y NO entra solo a las claves que ya existen (los
 * alcances de cada clave son slugs explicitos, sin comodin).
 */
class DataApiDatasetCatalog
{
    /**
     * Los datasets del contrato v1, en el orden en que se muestran.
     *
     * @var array<string, string>
     */
    const CLASES = [
        'ventas'             => SalesDataset::class,
        'ventas_renglones'   => SaleLinesDataset::class,
        'compras'            => PurchasesDataset::class,
        'compras_renglones'  => PurchaseLinesDataset::class,
        'stock'              => StockDataset::class,
        'lotes'              => LotsDataset::class,
        'cuentas_corrientes' => CurrentAccountsDataset::class,
        'saldos'             => BalancesDataset::class,
        'tesoreria'          => TreasuryDataset::class,
        'asientos'           => JournalEntriesDataset::class,
        'produccion'         => ProductionDataset::class,
    ];

    /**
     * Los slugs de todos los datasets.
     *
     * @return array
     */
    public static function slugs()
    {
        return array_keys(self::CLASES);
    }

    /**
     * ¿Existe el dataset?
     *
     * @param mixed $slug
     * @return bool
     */
    public static function exists($slug)
    {
        return is_string($slug) && isset(self::CLASES[$slug]);
    }

    /**
     * Instancia del dataset.
     *
     * @param string $slug
     * @return BaseDataset
     */
    public static function make($slug)
    {
        $clase = self::CLASES[$slug];

        return new $clase();
    }

    /**
     * Los slugs de los datasets que el dueño puede usar (tiene la extension que requieren).
     *
     * @param int $owner_id
     * @return array
     */
    public static function available_slugs($owner_id)
    {
        $disponibles = [];

        foreach (self::slugs() as $slug) {
            if (self::make($slug)->available_for($owner_id)) {
                $disponibles[] = $slug;
            }
        }

        return $disponibles;
    }
}
