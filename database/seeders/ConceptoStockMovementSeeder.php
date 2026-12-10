<?php

namespace Database\Seeders;

use App\Models\ConceptoStockMovement;
use Illuminate\Database\Seeder;

class ConceptoStockMovementSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        $models = [
            [
                'name'  => 'Ingreso manual',
            ],

            // Reseteo de stock
            [
                'name'  => 'Reseteo de Stock',
            ],

            // Ventas
            [
                'name'  => 'Venta',
            ],
            [
                'name'  => 'Act Venta',
            ],
            [
                'name'  => 'Se elimino de la venta',
            ],
            [
                'name'  => 'Se elimino la venta',
            ],


            // Notas de credito
            [
                'name'  => 'Nota de credito',
            ],


            // Compras
            [
                // id 8
                'name'  => 'Compra a proveedor',
            ],
            [
                'name'  => 'Act Compra a proveedor',
            ],


            // Depositos
            [
                'name'  => 'Creacion de deposito',
            ],
            [
                'name'  => 'Actualizacion de deposito',
            ],
            [
                'name'  => 'Mov entre depositos',
            ],
            [
                'name'  => 'Mov manual entre depositos',
            ],

            // Pedido online
            [
                // id 14
                'name'  => 'Pedido Online',
            ],


            // Excel
            [
                'name'  => 'Importacion de excel',
            ],

            // Produccion
            [
                'name'  => 'Insumo de produccion',
            ],
            [
                'name'  => 'Produccion',
            ],

            // Voy agregando los ultimos aca
            [
                'name'  => 'Eliminacion Compra a proveedor',
            ],
            [
                'name'  => 'Creacion de Promocion',
            ],
            [
                'name'  => 'Eliminacion de Promocion',
            ],
            [
                'name'  => 'Mercado Libre',
            ],
            [
                'name'  => 'Ajuste Insumo de produccion',
            ],
            [
                // Tanda correctivos 2408, ítem 7: rastro del stock que tenía una sucursal
                // al eliminarla (AddressController::destroy). Para bases de producción
                // existentes está ConceptoStockMovementEliminacionDeSucursalSeeder.
                'name'  => 'Eliminacion de sucursal',
            ],
            [
                // Misión devoluciones-compras-y-rediseno (1/10/2026): lo que una devolución de
                // compra (nota de crédito a proveedor) SACA del stock. Lo escribe
                // NotaCreditoProveedorHelper y lo lee ValidarDevolucionCompraHelper para el tope.
                // Para bases de producción existentes está
                // ConceptoStockMovementNotaCreditoProveedorSeeder.
                'name'  => 'Nota de credito proveedor',
            ],
            [
                // Misión lotes-formulas-remitos (a1): lo que saca de un lote vencido o descartado
                // todo su saldo (BajaDeLoteHelper). Para bases de producción existentes está
                // ConceptoStockMovementBajaDeLoteSeeder.
                'name'  => 'Baja de lote',
            ],
            [
                // Misión remitos-entregas (a3a): lo que sale con un remito de una venta por remitos,
                // lo que sale como muestra (sin venta) y lo que vuelve al anular un remito
                // (DeliveryNoteHelper). Para bases de producción existentes está
                // ConceptoStockMovementRemitosSeeder.
                'name'  => 'Remito',
            ],
            [
                'name'  => 'Remito de muestra',
            ],
            [
                'name'  => 'Anulacion de remito',
            ],

            // Transferencias entre unidades (mision transferencias-entre-unidades, c2): el envio saca del origen, la
            // recepcion entra al destino y la devolucion vuelve lo que no se recibio al origen. Para bases de
            // produccion existentes esta ConceptoStockMovementTransferenciasSeeder.
            [
                'name'  => 'Envio a otra unidad',
            ],
            [
                'name'  => 'Recepcion de otra unidad',
            ],
            [
                'name'  => 'Devolucion de envio a otra unidad',
            ],

            // Misión stock-compras-y-reset-filtrados: lo que lleva un stock negativo a lo recibido cuando la compra
            // tiene tildada «Sobrescribir stock de los negativos» (NegativeStockReplacementHelper), y su reverso.
            // Para bases de producción existentes está ConceptoStockMovementReemplazoNegativoSeeder.
            [
                'name'  => 'Reemplazo de stock negativo',
            ],

        ];

        foreach ($models as $model) {
            ConceptoStockMovement::create($model);
        }



    }
}
