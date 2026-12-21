<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

class ExtencionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        $extencions = [
            [
                'name' => ExtencionCompatibilidadVehiculosSeeder::NAME,
                'slug' => \App\Http\Controllers\Helpers\VehicleCompatibilityHelper::EXTENSION,
            ],
            [
                // 1
                'name' => 'Presupuestos',
                'slug' => 'budgets',
            ],
            [
                // 2
                'name' => 'Produccion',
                'slug' => 'production',
            ],
            [
                // 3
                'name' => 'Combos',
                'slug' => 'combos',
            ],
            [
                // 4
                'name' => 'Esconder ventas',
                'slug' => 'sales.hide',
            ],
            [
                // 5
                'name' => 'Acopios',
                'slug' => 'acopios',
            ],
            [
                // 6
                'name' => 'Online',
                'slug' => 'online',
            ],
            [
                // 7
                'name' => 'Costo real',
                'slug' => 'article.costo_real',
            ],
            [
                // 8
                'name' => 'Escanear Codigos de Barra',
                'slug' => 'bar_code_scanner',
            ],
            [
                // 9
                'name' => 'Usar sistema de administracion',
                'slug' => 'comerciocity_interno',
            ],
            [
                // 10
                'name' => 'Articulos por defecto en VENDER',
                'slug' => 'articles_default_in_vender',
            ],
            [
                // 11
                'name' => 'Mostrar Codigo interno en e-commerce',
                'slug' => 'article_num_in_online',
            ],
            [
                // 12
                'name' => 'Chequear ventas',
                'slug' => 'check_sales',
            ],
            [
                // 13
                'name' => 'Observaciones en ventas',
                'slug' => 'sale.observations',
            ],
            [
                // 14
                'name' => 'Ordenes de Produccion',
                'slug' => 'production.order_production',
            ],
            [
                // 15
                'name' => 'Movimientos de Produccion',
                'slug' => 'production.production_movement',
            ],
            [
                // 16
                'name' => 'Mercado Libre',
                'slug' => 'mercado_libre',
            ],
            [
                // 17
                'name' => 'Pre Improtacion de Articulos',
                'slug' => 'articles_pre_import',
            ],
            [
                // 18
                'name' => 'Guardad cuenta corriente despues de facturar',
                'slug' => 'guardad_cuenta_corriente_despues_de_facturar',
            ],
            [
                // 19
                'name' => 'Codigo proveedor en vender',
                'slug' => 'codigo_proveedor_en_vender',
            ],
            [
                // 20
                'name' => 'Chequear stock de articulos en VENDER',
                'slug' => 'check_article_stock_en_vender',
            ],
            [
                // 21
                'name' => 'Preguntar si se quiere o no guardar una venta en la cuenta corriente',
                'slug' => 'ask_save_current_acount',
            ],
            [
                // 22
                'name' => 'Numero orden de compra para las ventas',
                'slug' => 'numero_orden_de_compra_para_las_ventas',
            ],
            // [
                // 23
                // 'name' => 'Unidades individuales para los articulos',
                // 'slug' => 'unidades_individuales_en_articulos',
            // ],
            [
                // 24
                'name' => 'Mostrar maximo descuento posible para un articulo en VENDER',
                'slug' => 'maximo_descuento_posible_por_articulo_en_vender',
            ],

            // Esta se usa para pack descartables
            [
                // 25
                'name' => 'Articulos con Margenes de ganancia segun lista de precios',
                'slug' => 'articulo_margen_de_ganancia_segun_lista_de_precios',
            ],
            [
                // 26
                'name' => 'Cambiar dinamicamente la Lista de Precios en VENDER',
                'slug' => 'cambiar_price_type_en_vender',
            ],
            [
                // 27
                'name' => 'Articulos con precios en BLANCO',
                'slug' => 'articulos_precios_en_blanco',
            ],
            [
                // 28
                'name' => 'Articulos con propiedades de distribuidoras',
                'slug' => 'articulos_con_propiedades_de_distribuidora',
            ],
            [
                // 29
                'name' => 'Indicar vendedor en VENDER',
                'slug' => 'indicar_vendedor_en_vender',
            ],
            [
                // 30
                'name' => 'Porcentajes de comision por proveedores, en base a ventas en NEGRO o en BLANCO',
                'slug' => 'comision_por_proveedores',
            ],
            [
                // 31
                'name' => 'Movimientos de Depositos masivos',
                'slug' => 'deposit_movements',
            ],
            [
                // 32
                'name' => 'No usar codigos de barra',
                'slug' => 'no_usar_codigos_de_barra',
            ],
            [
                // 33
                'name' => 'Costo en Dolares',
                'slug' => 'costo_en_dolares',
            ],
            [
                // 34
                'name' => 'Variantes de articulos',
                'slug' => 'article_variants',
            ],
            [
                // 35
                'name' => 'Consultora de precios',
                'slug' => 'consultora_de_precios',
            ],
            [
                // 36
                'name' => 'Forzar Total en VENDER',
                'slug' => 'forzar_total',
            ],
            [
                // 37
                'name' => 'Tener que asignar clientes a las ventas',
                'slug' => 'check_guardar_ventas_con_cliente',
            ],
            [
                // 38
                'name' => 'Cajas',
                'slug' => 'cajas',
            ],
            [
                // 39
                'name' => 'Codigos de barra basado en numero interno',
                'slug' => 'codigos_de_barra_basados_en_numero_interno',
            ],
            [
                // 40
                'name' => 'Filtrar clientes por sucursal en vender',
                'slug' => 'filtrar_clientes_por_sucursal_en_vender',
            ],
            [
                // 41
                'name' => 'Lista de precios por categoria',
                'slug' => 'lista_de_precios_por_categoria',
            ],
            [
                // 42
                'name' => 'Lista de precios rango de cantidad vendida',
                'slug' => 'lista_de_precios_por_rango_de_cantidad_vendida',
            ],
            [
                // 43
                'name' => 'Atajo buscar por nombre',
                'slug' => 'atajo_buscar_por_nombre',
            ],
            [
                // 44
                'name' => 'Imagenes',
                'slug' => 'imagenes',
            ],
            [
                // 45
                'name' => 'Codigos de barra en la tabla de vender',
                'slug' => 'bar_codes_in_vender_table',
            ],
            [
                // 46
                'name' => 'Fecha impresion en article tickets',
                'slug' => 'fecha_impresion_en_article_tickets',
            ],
            [
                // 47
                'name' => 'Vinoteca',
                'slug' => 'vinoteca',
            ],
            [
                // 48
                'name' => 'comisiones_por_categoria',
                'slug' => 'comisiones_por_categoria',
            ],
            [
                // 49
                'name' => 'Ventas con fecha de entrega',
                'slug' => 'ventas_con_fecha_de_entrega',
            ],
            [
                // 50
                /*
                    Esta extencion se la aplico a truvari,
                    para que en el detalle de la hoja de ruta le aparezcan los articulos de todas las ventas, y no cada venta

                    Tanda correctivos 24/8 (item 18): tenia el name "Ventas con fecha de
                    entrega", copiado de la extension anterior — dos extensiones distintas
                    con el mismo nombre visible. Para bases existentes esta
                    ExtencionRoadMapDetallePorArticulosNameSeeder.
                */
                'name' => 'Hoja de ruta: detalle por articulos',
                'slug' => 'road_map_detalle_por_articulos_y_no_por_venta',
            ],
            [
                // 51
                // Para maxi ferreteria
                'name' => 'mostrar diferenia de precios en excel para clientes',
                'slug' => 'mostrar_diferenia_de_precios_en_excel_para_clientes',
            ],
            [
                // 52
                // Para maxi ferreteria
                'name' => 'excluir lista de precios de excel',
                'slug' => 'elegir_si_incluir_lista_de_precios_de_excel',
            ],
            [
                // 53
                'name' => 'cambiar price type en vender item por item',
                'slug' => 'cambiar_price_type_en_vender_item_por_item',
            ],
            [
                // 54
                'name' => 'articulos unidades individuales',
                'slug' => 'articulos_unidades_individuales',
            ],
            [
                // 55
                // Setea el codigo de barras con el id del articulo
                'name' => 'Codigos de barra por defecto',
                'slug' => 'codigos_de_barra_por_defecto',
            ],
            [
                // 56
                // Setea el codigo de barras con el id del articulo
                'name' => 'costos_en_nota_credito_pdf',
                'slug' => 'costos_en_nota_credito_pdf',
            ],
            [
                // 57
                // Setea el codigo de barras con el id del articulo
                'name' => 'setear_precio_final_en_listas_de_precio',
                'slug' => 'setear_precio_final_en_listas_de_precio',
            ],
            [
                // 58
                'name' => 'Chequear stock de articulos en VENDER',
                'slug' => 'warn_article_stock_en_vender',
            ],
            [
                // 59
                'name' => 'Cambiar el empleado en VENDER',
                'slug' => 'cambiar_empleado_en_vender',
            ],
            [
                // 60
                'name' => 'Usa tienda nube',
                'slug' => 'usa_tienda_nube',
            ],
            [
                // 61
                'name' => 'articulos_en_exhibicion',
                'slug' => 'articulos_en_exhibicion',
            ],
            [
                // 61
                'name' => 'Autopartes: campos técnicos',
                'slug' => 'autopartes',
            ],
            [
                // 62
                'name' => 'ventas_en_dolares',
                'slug' => 'ventas_en_dolares',
            ],
            [
                // 63
                'name' => 'pagos_provisorios',
                'slug' => 'pagos_provisorios',
            ],
            [
                // 64
                'name' => 'firma_entrega_en_pdf_ventas',
                'slug' => 'firma_entrega_en_pdf_ventas',
            ],
            [
                // 65
                'name' => 'Usa Mercado Libre',
                'slug' => 'usa_mercado_libre',
            ],
            [
                // 66
                'name' => 'Buscar por categoria en vender',
                'slug' => 'buscar_por_categoria_en_vender',
            ],

            [
                'name' => 'Codigos de barra de balanzas',
                'slug' => 'balanza_bar_code',
            ],

            // Para La Martina
            [
                'name' => 'Articulos con rangos de precio segun cantidad vendida',
                'slug' => 'article_price_range',
            ],

            // Para Arfren
            [
                'name' => 'Articulo con multiple proveedores',
                'slug' => 'articulo_multi_proveedor',
            ],
            [
                'name' => 'Resumen caja',
                'slug' => 'resumen_caja',
            ],
            [
                'name' => 'vendedor_en_sale_pdf',
                'slug' => 'vendedor_en_sale_pdf',
            ],
            [
                'name' => 'PLU Balanza codigos de barra',
                'slug' => 'plu_balanza_bar_code',
            ],
            [
                'name' => 'Descripciones en Notas de credito',
                'slug' => 'nota_credito_descriptions',
            ],
            [
                'name' => 'Cerrar ventas (para luego no poder seguir actualizandolas)',
                'slug' => 'cerrar_ventas',
            ],
            [
                'name' => 'Setear Precios de articulos con COSTO + IVA',
                'slug' => 'providers_article_price_from_costo_mas_iva',
            ],
            [
                'name' => 'Modulo de produccion V2',
                'slug' => 'productionV2',
            ],
            [
                'name' => 'Varios precios por articulo en VENDER',
                'slug' => 'varios_precios',
            ],
            [
                'name' => 'Buscar por descripcion en VENDER',
                'slug' => 'search_descripcion_en_vender',
            ],
            [
                'name' => 'Buscar por codigo de barra en VENDER',
                'slug' => 'search_bar_code_en_vender',
            ],
            [
                'name' => 'Ventas con estados',
                'slug' => 'ventas_con_estados',
            ],
            [
                'name' => 'Adjuntar archivos a articulos en las ventas',
                'slug' => 'adjuntar_archivos_en_vantas',
            ],
            [
                'name' => 'Chat de soporte',
                'slug' => 'support_chat',
            ],
            [
                'name' => 'Consolidar ventas en una unica factura',
                'slug' => 'consolidar_ventas_en_factura',
            ],
            [
                'name' => 'Ocultar opciones de aplicar IVA y descontar stock en VENDER',
                'slug' => 'hide_iva_and_discount_stock_in_vender',
            ],
            [
                'name' => 'Enviar mail a clientes',
                'slug' => 'enviar_mail_a_clientes',
            ],
            [
                'name' => 'WhatsApp con IA',
                'slug' => 'whatsapp_ia',
            ],
            [
                'name' => 'Crear artículos desde vender',
                'slug' => 'crear_articulos_desde_vender',
            ],
            [
                /**
                 * El nombre dice "en VENDER" a propósito: en el admin convive con el permiso
                 * homónimo "Personalizar nombre del articulo" y sin esa marca son indistinguibles.
                 */
                'name' => 'Personalizar nombre del articulo en VENDER',
                'slug' => 'personalizar_nombre_en_vender',
            ],
            [
                // Va acá porque UserSetupHelper/DemoSetupHelper corren SOLO este seeder:
                // una extensión que no esté en este array no existe para una instancia nueva.
                'name' => 'Sugerencias inteligentes de stock',
                'slug' => 'sugerencias_inteligentes',
            ],
            [
                // Va acá porque UserSetupHelper/DemoSetupHelper corren SOLO este seeder:
                // una extensión que no esté en este array no existe para una instancia nueva.
                'name' => 'Asistente IA',
                'slug' => 'asistente_ia',
            ],
            [
                // Va acá porque UserSetupHelper/DemoSetupHelper corren SOLO este seeder:
                // una extensión que no esté en este array no existe para una instancia nueva.
                'name' => 'Sugerencias de compra a proveedores',
                'slug' => 'sugerencias_compras',
            ],
            [
                // Va acá porque UserSetupHelper/DemoSetupHelper corren SOLO este seeder:
                // una extensión que no esté en este array no existe para una instancia nueva.
                'name' => 'Seguimiento de compradores en la tienda',
                'slug' => 'tracking_buyers',
            ],
            [
                // Va acá porque UserSetupHelper/DemoSetupHelper corren SOLO este seeder:
                // una extensión que no esté en este array no existe para una instancia nueva.
                'name' => 'Motor de ofertas por cliente',
                'slug' => 'motor_de_ofertas',
            ],
            [
                // Va acá porque UserSetupHelper/DemoSetupHelper corren SOLO este seeder:
                // una extensión que no esté en este array no existe para una instancia nueva.
                // Nació solo en ExtencionPuntosClientesSeeder (misión puntos-clientes-mvp) y por
                // eso ninguna demo ni ningún cliente instalado de cero la tenía: medido el
                // 4/10/2026, la demo listaba 97 extensiones y ninguna era esta. Mismo nombre que
                // el standalone, que sigue siendo el que se corre en las bases que ya existen.
                // Queda APAGADA: ningún setup la incluye en las extensiones que asigna.
                'name' => 'Sistema de puntos para clientes',
                'slug' => 'puntos_clientes',
            ],
            [
                // Misión lotes-formulas-remitos (a1). Va acá por la misma razón que la de arriba:
                // UserSetupHelper/DemoSetupHelper corren SOLO este seeder. Queda APAGADA (no la
                // asigna ningún setup). Para bases existentes: ExtencionLotesVencimientosSeeder.
                'name' => 'Lotes y vencimientos',
                'slug' => 'lotes_vencimientos',
            ],
            [
                // Misión contabilidad-nucleo (b1). Va acá por la misma razón que la de arriba:
                // UserSetupHelper/DemoSetupHelper corren SOLO este seeder. Queda APAGADA (no la
                // asigna ningún setup). Para bases existentes: ExtencionContabilidadSeeder.
                'name' => 'Contabilidad',
                'slug' => 'contabilidad',
            ],
            [
                // Mision formulas-produccion-lotes (a2a). Va aca por la misma razon que la de arriba:
                // UserSetupHelper/DemoSetupHelper corren SOLO este seeder. Queda APAGADA (no la
                // asigna ningun setup). Para bases existentes: ExtencionFormulasProduccionSeeder.
                'name' => 'Fórmulas y producción',
                'slug' => 'formulas_produccion',
            ],
            [
                // Misión remitos-entregas (a3a). Va acá por la misma razón que la de arriba:
                // UserSetupHelper/DemoSetupHelper corren SOLO este seeder. Queda APAGADA (no la
                // asigna ningún setup). Para bases existentes: ExtencionRemitosEntregasSeeder.
                'name' => 'Remitos y entregas',
                'slug' => 'remitos_entregas',
            ],
            [
                // Misión aviso-precio-compras (f1). Va acá por la misma razón que la de arriba:
                // UserSetupHelper/DemoSetupHelper corren SOLO este seeder. Queda APAGADA (no la
                // asigna ningún setup). Para bases existentes: ExtencionAvisoPrecioComprasSeeder.
                'name' => 'Aviso de precio en compras',
                'slug' => 'aviso_precio_compras',
            ],
            [
                // Mision api-datos-tableros (f2): claves de solo lectura para conectar Power BI, Excel y Looker Studio.
                // Va acá por la misma razón que la de arriba: UserSetupHelper/DemoSetupHelper corren SOLO este seeder.
                // Queda APAGADA (la prende el admin por cliente). Para bases existentes: ExtencionApiDatosSeeder.
                'name' => 'Acceso a datos para tableros',
                'slug' => 'api_datos',
            ],
            [
                // Mision fce-mipyme: seguimiento de Facturas de Crédito MiPyME. Queda APAGADA (la prende el admin
                // por cliente). Para bases existentes: ExtencionFceMipymeSeeder.
                'name' => 'Facturas de crédito MiPyME',
                'slug' => 'fce_mipyme',
            ],
            [
                // Mision bienes-de-uso (d2): bienes de uso y amortizaciones. Queda APAGADA (la prende el admin por
                // cliente). Para bases existentes: ExtencionBienesDeUsoSeeder.
                'name' => 'Bienes de uso y amortizaciones',
                'slug' => 'bienes_de_uso',
            ],
            [
                // Mision centros-de-costo (d1): centros de costo y multi-imputacion. Queda APAGADA (la prende el
                // admin por cliente). Para bases existentes: ExtencionCentrosDeCostoSeeder.
                'name' => 'Centros de costo',
                'slug' => 'centros_de_costo',
            ],
            [
                // Mision importaciones-despachos (d3): despachos de importacion con costo puesto. Queda APAGADA (la
                // prende el admin por cliente). Para bases existentes: ExtencionImportacionesSeeder.
                'name' => 'Importaciones',
                'slug' => 'importaciones',
            ],
            [
                // Mision unidades-de-negocio (c1): unidades de negocio / multiempresa. Queda APAGADA (la prende el
                // admin por cliente). Para bases existentes: ExtencionMultiempresaSeeder.
                'name' => 'Unidades de negocio (multiempresa)',
                'slug' => 'multiempresa',
            ],
            [
                // Mision soporte-t250-m82 (ticket 250): la nota de credito de proveedor se aplica a la compra elegida. Queda
                // APAGADA (la prende el dueño o el admin por cliente). Para bases existentes:
                // ExtencionNotaCreditoProveedorACompraSeeder.
                'name' => 'Nota de crédito de proveedor a la compra elegida',
                'slug' => 'nota_credito_proveedor_a_compra',
            ],

        ];
        foreach ($extencions as $extencion) {
            ExtencionEmpresa::create([
                'name' => $extencion['name'],
                'slug' => $extencion['slug'],
            ]);
        }

        $this->call(ExtencionDescuentosRecargosPorClienteSeeder::class);
    }
}
