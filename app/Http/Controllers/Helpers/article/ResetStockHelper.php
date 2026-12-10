<?php

namespace App\Http\Controllers\Helpers\article;

use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Article;
use Carbon\Carbon;

/**
 * Pone en 0 el stock de UN artículo, dejando un movimiento "Reseteo de stock" por cada pieza que tenía
 * (variantes, depósitos o el global).
 *
 * Misión stock-compras-y-reset-filtrados: ahora lo usan también el reseteo de los artículos filtrados
 * (en un job, sin sesión) y la selección manual. Por eso:
 *  - recibe el dueño y el usuario que lo pidió (en un job no hay sesión);
 *  - controla la tenencia: un id que no existe o que es de otro dueño no se toca;
 *  - el `$data` de cada movimiento se arma de cero en cada vuelta (antes una variante sin depósitos heredaba el
 *    `from_address_id` de la variante anterior).
 */
class ResetStockHelper {

    /**
     * Id del artículo que se resetea.
     *
     * @var int
     */
    protected $article_id;

    /**
     * Artículo que se resetea.
     *
     * @var \App\Models\Article
     */
    protected $article;

    /**
     * Motor de movimientos de stock.
     *
     * @var \App\Http\Controllers\Stock\StockMovementController
     */
    protected $ct;

    /**
     * Dueño bajo cuyo nombre se crean los movimientos (null = el de la sesión).
     *
     * @var \App\Models\User|null
     */
    protected $owner = null;

    /**
     * Usuario que pidió el reseteo (null = el de la sesión).
     *
     * @var int|null
     */
    protected $auth_user_id = null;

    /**
     * Pone el stock del artículo en 0.
     *
     * @param int $article_id Id del artículo.
     * @param \App\Models\User|null $owner Dueño del artículo; null toma el de la sesión.
     * @param int|null $auth_user_id Usuario que lo pidió (para el movimiento); null toma el de la sesión.
     * @return bool true si reseteó; false si el artículo no existe o es de otro dueño (no se toca nada).
     */
    function reset_stock($article_id, $owner = null, $auth_user_id = null) {

        $this->article_id = $article_id;

        $this->owner = $owner;

        $this->auth_user_id = $auth_user_id;

        // Dueño de la sesión o el que se indicó: sólo se resetean artículos propios.
        $owner_id = !is_null($owner) ? $owner->id : UserHelper::userId();

        $this->article = Article::where('id', $article_id)->where('user_id', $owner_id)->first();

        if (is_null($this->article)) {
            return false;
        }

        $this->ct = new StockMovementController();

        if (count($this->article->article_variants) >= 1) {

            $this->reset_variants();

        } else if (count($this->article->addresses) >= 1) {

            $this->reset_addresses();

        } else {

            $this->reset_global_stock();
        }

        return true;
    }

    /**
     * Crea el movimiento de reseteo con el dueño y el usuario del pedido.
     *
     * @param array $data Datos del movimiento (model_id, amount, concepto...).
     * @return void
     */
    protected function crear_movimiento($data) {

        $this->ct->crear($data, false, $this->owner, $this->auth_user_id);
    }

    /**
     * Artículo sin variantes ni depósitos: lleva el stock global a 0.
     *
     * @return void
     */
    function reset_global_stock() {

        if (!is_null($this->article->stock)) {
            $new_stock = 0 - $this->article->stock;
        } else {
            $new_stock = 0;
        }

        $data = [];
        $data['model_id'] = $this->article_id;
        $data['amount'] = $new_stock;
        $data['concepto_stock_movement_name'] = 'Reseteo de stock';
        $this->crear_movimiento($data);
    }

    /**
     * Artículo con depósitos: un movimiento por depósito que lo lleva a 0.
     *
     * @return void
     */
    function reset_addresses() {

        foreach ($this->article->addresses as $address) {
                
            if (!is_null($address->pivot->amount)) {

                $new_stock = 0 - $address->pivot->amount;
            } else {

                $new_stock = 0;
            }

            // Se arma de cero en cada vuelta: nada se hereda del depósito anterior.
            $data = [];
            $data['model_id'] = $this->article_id;
            $data['amount'] = $new_stock;
            $data['from_address_id'] = $address->id;
            $data['concepto_stock_movement_name'] = 'Reseteo de stock';
            $this->crear_movimiento($data);
        }
    }

    /**
     * Artículo con variantes: por cada variante, un movimiento por depósito (si reparte) o uno global.
     *
     * @return void
     */
    function reset_variants() {

        foreach ($this->article->article_variants as $variant) {
                
            if (count($variant->addresses) >= 1) {

                foreach ($variant->addresses as $address) {
                    
                    if (!is_null($address->pivot->amount)) {

                        $new_stock = 0 - $address->pivot->amount;
                    } else {

                        $new_stock = 0;
                    }

                    // De cero en cada vuelta: una variante sin depósitos no puede heredar el `from_address_id`.
                    $data = [];
                    $data['model_id'] = $this->article_id;
                    $data['article_variant_id'] = $variant->id;
                    $data['amount'] = $new_stock;
                    $data['from_address_id'] = $address->id;
                    $data['concepto_stock_movement_name'] = 'Reseteo de stock';

                    $this->crear_movimiento($data);
                }

            } else {

                if (!is_null($variant->stock)) {
                    $new_stock = 0 - $variant->stock;
                } else {
                    $new_stock = 0;
                }

                $data = [];
                $data['model_id'] = $this->article_id;
                $data['article_variant_id'] = $variant->id;
                $data['amount'] = $new_stock;
                $data['concepto_stock_movement_name'] = 'Reseteo de stock';

                $this->crear_movimiento($data);

            }
        }
    }
}
