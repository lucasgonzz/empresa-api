<?php

namespace App\Http\Controllers\Pdf\CurrentAcount;

use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\CommonLaravel\Helpers\PdfHelper;
use App\Http\Controllers\Helpers\PdfLinkHelper;
use App\Models\User;
use App\Http\Controllers\Helpers\currentAcount\ComprobanteImputadoHelper;
use App\Http\Controllers\Pdf\Afip\AfipPdfHelper;
use fpdf;
require(__DIR__.'/../../CommonLaravel/fpdf/fpdf.php');

class NewPagoPdf extends fpdf {

    function __construct($model, $model_name) {
        parent::__construct();
        $this->SetAutoPageBreak(true, 1);

        $this->current_acount = $model;
        $this->credit_account = $this->current_acount->credit_account;

        $this->model_name = $model_name;

        $titulo = null;
        if ($model_name == 'client') {
            $this->model = $this->current_acount->client;
            $titulo = 'Recibo';
        } else {
            $this->model = $this->current_acount->provider;
            $titulo = 'Orden de Pago';
        }

        // El emisor es siempre el dueño del movimiento (mismos fallbacks que el enlace firmado), con o
        // sin sesión: una sesión de otro comercio que abre un token válido no ve su comercio como emisor.
        $duenios = PdfLinkHelper::duenios_del_recurso('current_acount', $model->id);
        $this->user = is_null($duenios) ? null : User::find($duenios[0]);

        if (is_null($this->user)) {
            abort(404);
        }

        $localidad_cliente = null;

        if ($this->model->location) {
            $localidad_cliente = $this->model->location->name;
        }
        if ($this->model->provincia) {
            $localidad_cliente .= ' - '.$this->model->provincia->name;
        }
        if ($this->model->iva_condition) {
            $categoria_fiscal = $this->model->iva_condition->name;
        } else {
            $categoria_fiscal = 'Consumidor Final';
        }

        $datos = [
            'titulo' => $titulo,
            'condicion_iva' => $this->user->afip_information ? $this->user->afip_information->iva_condition->name : '',
            'empresa_nombre' => $this->user->afip_information ? $this->user->afip_information->razon_social : '',
            'direccion_line' => $this->user->afip_information ? $this->user->afip_information->domicilio_comercial : '',
            // 'localidad' => 'CERRITO',
            'telefono' => $this->user->phone,
            'email' => $this->user->email,
            'nota_factura' => 'DOCUMENTO NO VALIDO COMO FACTURA',
            'tipo' => $titulo,
            'numero' => 'Nº '.$model->num_receipt,
            'fecha' => $model->created_at->format('d/m/Y'),
            'cuit' => $this->user->afip_information ? $this->user->afip_information->cuit : '',
            'señor' => $this->model->name,
            'domicilio_cliente' => $this->model->address,
            'localidad_cliente' => $localidad_cliente,
            'categoria_fiscal' => $categoria_fiscal,
            'cuit_cliente' => $this->model->cuit,
            'observaciones' => $this->current_acount->description,
            // 'generado_por' => 'Generado por www.duxsoftware.com.ar'
        ];

        // Misión pago-terceros-cc: quién hizo el pago (null si lo pagó el titular).
        $datos['pago_de_tercero'] = \App\Http\Controllers\Helpers\currentAcount\ThirdPartyPaymentHelper::receipt_text($model);

        $datos = $this->set_concepto($datos);
        $datos = $this->set_saldo_cta($datos);
        $datos = $this->set_monto($datos);

        $this->pdf($datos);

        $this->Output();
        exit;
    }

    function set_concepto($datos) {
        // El detalle (venta + factura, si tiene) sale del mismo helper que arma la tabla de
        // comprobantes imputados, para que el CONCEPTO y esa tabla no digan dos cosas
        // distintas del mismo comprobante.
        $detalle = ComprobanteImputadoHelper::get_detalle($this->current_acount->to_pay);

        // Pago a VARIOS movimientos (misión pago-cc-multiples-movimientos, 22/10/2026): el concepto
        // nombra a todos, no solo al primero que guarda `to_pay_id`. Los ids que ya no existen en
        // la cuenta (una venta borrada después) se saltean.
        $ids = $this->current_acount->to_pay_ids;

        if (is_array($ids) && count($ids) > 1) {

            $detalles = [];

            foreach (\App\Models\CurrentAcount::whereIn('id', $ids)->orderBy('created_at')->orderBy('id')->get() as $debito) {

                $texto = ComprobanteImputadoHelper::get_detalle($debito);

                if ($texto !== '') {
                    $detalles[] = $texto;
                }
            }

            if (count($detalles)) {
                $detalle = implode(', ', $detalles);
            }
        }

        if ($detalle !== '') {
            $concepto = 'COBRO EN CONCEPTO DE '.$detalle;
        } else {
            $concepto = 'VARIOS';
        }

        $datos['concepto'] = $concepto;

        return $datos;
    }

    function set_saldo_cta($datos) {

        $saldo = $this->credit_account->saldo;

        $datos['saldo_cta'] = Numbers::price($saldo, true, $this->credit_account->moneda_id);

        return $datos;
    }

    function set_monto($datos) {

        $haber = $this->current_acount->haber;

        $datos['monto'] = Numbers::price($haber, true, $this->credit_account->moneda_id);

        return $datos;
    }

    function pdf($datos) {

        // HEADER: título centrado grande
        $this->AddPage();

        // $this->SetFont('Arial','B',18);
        // $this->SetXY(20, 10);
        // $this->Cell(170, 8, $datos['titulo'], 0, 1, 'C');

        $logo_url = 'https://api.freelogodesign.org/assets/thumb/logo/ad95beb06c4e4958a08bf8ca8a278bad_400.png';

        if (config('app.APP_ENV') == 'production') {
            /**
             * En el recibo manda la sucursal DEL CLIENTE, no la de una venta: el recibo
             * es del cliente, no de un comprobante emitido desde un mostrador (tarea 17).
             * Una orden de pago a proveedor no tiene sucursal y sigue saliendo con el
             * logo del negocio, igual que hasta ahora.
             *
             * 🔴 OJO con $this->model->address: en la tabla clients ese nombre es la
             * COLUMNA de domicilio (texto libre), asi que Eloquent devuelve el atributo
             * y NO la relacion Client::address() (que apunta a la sucursal y se llama
             * igual). Por eso la sucursal se pide por la relacion, explicitamente.
             */
            $address = null;
            if ($this->model_name == 'client') {
                $address = $this->model->address()->first();
            }

            $logo_url = AfipPdfHelper::resolve_logo_url($address, $this->user);
        }
        // Logo (si existe) - colocarlo arriba a la derecha
        // Posición aproximada: x=150 mm, y=8 mm, ancho=40 mm (mantiene proporción)
        if ($logo_url) {
            // FPDF necesita un archivo local o URL habilitada. Intentamos usar la URL directa.
            // Si el servidor bloquea allow_url_fopen, podés descargar la imagen al storage y pasar la ruta local.
            try {
                $this->Image($logo_url, 40, 14, 35);
            } catch (\Exception $e) {
                // si falla la carga por URL, se ignora y sigue generando el PDF sin logo
            }
        }

        // Empresa (izquierda, debajo título)
        $this->SetFont('Arial','B',12);
        $this->x = 10;
        $this->y += 39;
        $this->Cell(95, 6, $datos['empresa_nombre'], 0, 1, 'C');

        $this->SetFont('Arial','',10);
        $this->x = 10;

        // $this->Cell(95,5, $datos['direccion_line'], 0, 1, 'C');
        
        $this->MultiCell( 
            95, 
            5, 
            $datos['direccion_line'], 
            0, 
            'C', 
            false
        );

        $this->x = 10;
        $this->Cell(95,5, 'TELEFONO: '.$datos['telefono'], 0, 1, 'C');
        $this->x = 10;
        $this->Cell(95,5, $datos['email'], 0, 1, 'C');





        // Nota pequeña (DOCUMENTO NO VALIDO COMO FACTURA)
        $this->SetFont('Arial','I',9);
        $this->x = 120;
        $this->y = 20;
        // $this->Cell(0,5, $datos['nota_factura'], 0, 1);

        // Right side: tipo, numero, fecha, cuit
        $this->SetFont('Arial','B',20);
        $this->x = 120;
        $this->Cell(75,10, $datos['tipo'], 0, 1, 'R');

        $this->SetFont('Arial','',20);
        $this->x = 120;
        $this->Cell(75,10, $datos['numero'], 0, 1, 'R');

        $this->x = 120;
        $this->Cell(75,10, 'FECHA: '.$datos['fecha'], 0, 1, 'R');

        $this->SetFont('Arial','',10);
        $this->x = 120;
        $this->Cell(75,10, $datos['condicion_iva'], 0, 1, 'R');
        $this->x = 120;
        $this->Cell(75,10, 'C.U.I.T.: '.$datos['cuit'], 0, 1, 'R');


        $this->Line(10, 10, 200, 10);
        $this->Line(200, 10, 200, 75);
        $this->Line(200, 75, 10, 75);
        $this->Line(10, 75, 10, 10);

        $this->Line(105, 10, 105, 75);




        // Datos del cliente 
        $this->datos_cliente($datos);


        // Concepto / Observaciones
        $this->observaciones($datos);


        // DETALLE: cuadro en la parte inferior - "DETALLE DE PAGOS RECIBIDOS"
        $y_detalle = 180;
        $this->SetDrawColor(0,0,0);
        $this->SetLineWidth(0.3);
        // $this->Rect(20, $y_detalle, 170, 35); // contenedor


        $this->pagos_recibidos($datos);


        $this->comprobantes_imputados($datos);

        $this->saldo_actual($datos);

    }

    function datos_cliente($datos) {
        $this->SetFont('Arial','B',10);
        $this->x = 10;
        $this->y = 75;
        $this->Cell(30,6, 'SEÑOR/ES:', 'LBT', 0);
        $this->SetFont('Arial','',10);
        $this->Cell(160,6, $datos['señor'], 'RBT', 1);

        $this->SetFont('Arial','B',10);
        $this->x = 10;
        $this->Cell(30,6, 'DOMICILIO:', 'LBT', 0);
        $this->SetFont('Arial','',10);
        $this->Cell(160,6, $datos['domicilio_cliente'], 'RBT', 1);

        $this->SetFont('Arial','B',10);
        $this->x = 10;
        $this->Cell(30,6, 'LOCALIDAD:', 'LBT', 0);
        $this->SetFont('Arial','',10);
        $this->Cell(160,6, $datos['localidad_cliente'], 'RBT', 1);

        $this->SetFont('Arial','B',10);
        $this->x = 10;
        $this->Cell(45,6, 'CATEGORIA FISCAL:', 'LBT', 0);
        $this->SetFont('Arial','',10);
        $this->Cell(145,6, $datos['categoria_fiscal'].'  C.U.I.T: '.$datos['cuit_cliente'], 'RBT', 1);

        // Pago de un tercero: una fila más con quién pagó. Lo que sigue se posiciona relativo, así que baja solo.
        if (!is_null($datos['pago_de_tercero'])) {
            $this->SetFont('Arial','B',10);
            $this->x = 10;
            $this->Cell(30,6, 'PAGADO POR:', 'LBT', 0);
            $this->SetFont('Arial','',10);
            $this->Cell(160,6, $datos['pago_de_tercero'], 'RBT', 1);
        }
    }

    function observaciones($datos) {

        $this->x = 10;
        $this->SetFont('Arial','B',10);
        $this->Cell(30,6, 'CONCEPTO:', 'LBT', 0);
        $this->SetFont('Arial','',10);
        $this->MultiCell(160,6, $datos['concepto'], 'RBT', 1);
        

        // Observaciones
        $this->x = 10;
        $this->SetFont('Arial','B',10);
        $this->Cell(30,6, 'Observaciones:', 'LBT', 0);
        $this->SetFont('Arial','',10);
        $this->MultiCell(160,6, $datos['observaciones'], 'RBT', 1);
    }

    function saldo_actual($datos) {

        // Saldo y texto de monto
        $this->y += 10;
        $this->x = 10;
        $this->SetFont('Arial','B',12);
        $this->Cell(0,6, 'SALDO DE SU CTA CTE A LA FECHA: '.$datos['saldo_cta'], 0, 1);

        $this->SetFont('Arial','',11);
        $this->x = 10;
        $this->MultiCell(170,6, 'Recibimos la suma de '.$datos['monto'].' en concepto de los items detallados anteriormente', 0, 1);


        $this->SetFillColor(200,200,200);
        $this->x = 10;
        $this->y += 10;
        $this->SetFont('Arial','B',15);
        $this->Cell(190,15, 'SON: '.$datos['monto'], 0, 1, 'R', 1);


        // Firma (línea)
        $this->x = 10;
        $this->Cell(0,15, 'Firma:  .........................................................', 0, 1);
    }

    function pagos_recibidos($datos) {

        $this->x = 10;
        $this->y += 5;
        $this->SetFont('Arial','B',10);
        $this->SetFillColor(200,200,200);
        $this->Cell(190,6, 'DETALLE DE PAGOS RECIBIDOS', 1, 1, 'C', 1);

        $this->SetFont('Arial','',10);

        foreach ($this->current_acount->current_acount_payment_methods as $payment_method) {
            $this->x = 10;

            // 1 es cheque
            if ($payment_method->id != 1) {

                $this->Cell(150,6, $payment_method->name, 1, 0);

                $this->Cell(40,6, Numbers::price($payment_method->pivot->amount, true, $this->credit_account->moneda_id), 1, 1);
            }



        }

        // Cheques
        foreach ($this->current_acount->cheques as $cheque) {
            $cheque_text = "Cheque N° {$cheque->numero}";

            if ($cheque->fecha_pago) {
                $cheque_text .= " | Fecha Pago: ".$cheque->fecha_pago->format('d/m/y');
            }
            
            if ($cheque->banco) {
                $cheque_text .= " | Banco: ".$cheque->banco;
            }

            if ($cheque->es_echeq) {
                $cheque_text .= " | (e-cheq) ";
            }

            $this->x = 10;
            $this->Cell(150,6, $cheque_text, 1, 0);


            $this->Cell(40,6, Numbers::price($cheque->amount, true, $this->credit_account->moneda_id), 1, 1);
        }

        $this->SetFont('Arial','B',10);
        $this->x = 120;
        $this->SetFont('Arial','B',10);
        $this->Cell(40,6, 'TOTAL', 'LTB', 0, 'R');
        $this->Cell(40,6, $datos['monto'], 'RTB', 1, 'R');



    }

    function comprobantes_imputados($datos) {

            
        $this->x = 10;
        $this->y += 5;
        $this->SetFont('Arial','B',10);
        $this->SetFillColor(200,200,200);
        $this->Cell(190,6, 'COMPROBANTES IMPUTADOS', 1, 1, 'C', 1);

        $this->SetFont('Arial','',10);
        $this->Cell(110,6, 'Detalle', 1, 0);
        $this->Cell(40,6, 'Total Comprobante', 1, 0, 'R');
        $this->Cell(40,6, 'Imputado', 1, 1, 'R');

        $index = 0;

        foreach ($this->current_acount->pagando_a as $pagando_a) {

            $index++;
            
            if ($index > 10) {
                continue;
            }    
            $cbte_imputado = ComprobanteImputadoHelper::get_detalle($pagando_a);

            $this->Cell(110,6, $cbte_imputado, 1, 0);
            $this->Cell(40,6, Numbers::price($pagando_a->debe, true), 1, 0, 'R');
            $this->Cell(40,6, Numbers::price($pagando_a->pivot->pagado, true), 1, 1, 'R');
        }

        // TOTAL abajo a la derecha
        $this->SetFont('Arial','B',10);
        $this->x = 120;
        $this->Cell(40,6, 'TOTAL', 'LTB', 0, 'R');
        $this->Cell(40,6, $datos['monto'], 'RTB', 1, 'R');
    }

}