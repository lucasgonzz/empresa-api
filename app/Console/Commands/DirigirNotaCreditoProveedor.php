<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\currentAcount\NotaCreditoDestinoReparacionHelper;
use Illuminate\Console\Command;

/**
 * Reparación manual y acotada (misión soporte-t250-m82, ticket 250, Arfren): deja una nota de crédito de proveedor dirigida a la
 * compra correcta cuando, por no tener destino, se imputó a la deuda más vieja.
 *
 * Simula por defecto. Con `--aplicar` exige `--respaldo` (JSON absoluto fuera del código), corrige y verifica; con `--revertir`
 * devuelve la cuenta a como estaba. Toda la lógica vive en `NotaCreditoDestinoReparacionHelper`; el comando sólo interpreta
 * las opciones e imprime. Nunca se agenda en el Kernel ni se corre durante un despliegue: es una escritura en la producción de
 * un cliente y la autoriza Lucas caso por caso.
 *
 * Ejemplo (Arfren): primero `php artisan cuenta_corriente:dirigir_nota_credito --cuenta=343 --nota=2347 --destino=2346` (simula),
 * revisar el diff y recién después agregar `--aplicar --respaldo=/ruta/absoluta/fuera/del/codigo.json`.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class DirigirNotaCreditoProveedor extends Command
{
    protected $signature = 'cuenta_corriente:dirigir_nota_credito
        {--cuenta= : ID obligatorio de la cuenta corriente del proveedor}
        {--nota= : ID obligatorio de la nota de crédito a dirigir}
        {--destino= : ID obligatorio de la deuda (compra) a la que se dirige}
        {--aplicar : Escribir (sin esta opción sólo se simula)}
        {--respaldo= : Archivo JSON absoluto, fuera del código y de la carpeta pública (obligatorio con --aplicar y con --revertir)}
        {--revertir : Simular la reversión desde el respaldo; combinar con --aplicar para ejecutarla}';

    protected $description = 'Dirige una nota de crédito de proveedor a la compra elegida (simula por defecto; con respaldo y reversible), sin tocar importes, fechas ni saldos';

    /**
     * Valida los tres ids y delega en el helper.
     *
     * @return int  0 todo bien, 1 si se rechazó (nada escrito).
     */
    public function handle()
    {
        try {

            $parametros = [];

            foreach (['cuenta', 'nota', 'destino'] as $clave) {

                $valor = (string) $this->option($clave);

                if (!ctype_digit($valor) || (int) $valor < 1) {
                    throw new \RuntimeException('Indicá --'.$clave.' con un ID positivo. No se recorre el resto de las cuentas ni se escribió nada.');
                }

                $parametros[$clave] = (int) $valor;
            }

            $parametros['aplicar'] = (bool) $this->option('aplicar');
            $parametros['revertir'] = (bool) $this->option('revertir');
            $parametros['respaldo'] = $this->option('respaldo');

            return NotaCreditoDestinoReparacionHelper::ejecutar($parametros, $this);

        } catch (\Throwable $e) {

            $this->error($e->getMessage());

            return 1;
        }
    }
}
