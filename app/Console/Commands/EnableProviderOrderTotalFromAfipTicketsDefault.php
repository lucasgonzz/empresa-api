<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\providerOrder\TotalFromAfipTicketsDefaultHelper;
use Illuminate\Console\Command;

/**
 * Le prende a UN negocio la preferencia «Total de las facturas» activado en las compras nuevas
 * (misión total-facturas-por-defecto). Se corre en la actualización del cliente que la pidió, con el
 * id de su dueño. Repetirlo no cambia nada.
 *
 * El argumento es opcional en la firma para poder contestar con un mensaje claro y salir con 1
 * cuando falta, en vez de dejar el error genérico de la consola.
 */
class EnableProviderOrderTotalFromAfipTicketsDefault extends Command
{
    /** @var string */
    protected $signature = 'provider_orders:enable-total-from-afip-tickets-default {user_id? : Id del dueño del negocio}';

    /** @var string */
    protected $description = 'Hace que las compras nuevas de un negocio arranquen con «Total de las facturas» activado';

    /**
     * Valida el argumento y prende la preferencia. Con un argumento inválido no escribe nada.
     *
     * @return int 0 si la preferencia quedó prendida (ahora o de antes), 1 si no se pudo.
     */
    public function handle()
    {
        /** @var mixed $user_id Argumento tal como llegó (texto o null). */
        $user_id = $this->argument('user_id');

        // Sólo dígitos y mayor a cero: 'abc' o '12abc' no pueden terminar eligiendo un negocio.
        if (!ctype_digit((string) $user_id) || (int) $user_id <= 0) {
            $this->error('Falta el id del dueño del negocio (un número entero). Uso: php artisan provider_orders:enable-total-from-afip-tickets-default {user_id}. No se cambió nada.');

            return 1;
        }

        $user_id = (int) $user_id;

        switch (TotalFromAfipTicketsDefaultHelper::enable_for_owner($user_id)) {

            case TotalFromAfipTicketsDefaultHelper::ENABLED:
                $this->info('Listo: las compras nuevas del dueño '.$user_id.' arrancan con «Total de las facturas» activado.');

                return 0;

            case TotalFromAfipTicketsDefaultHelper::ALREADY_ENABLED:
                $this->info('La opción ya estaba activada para el dueño '.$user_id.'. No se cambió nada.');

                return 0;

            case TotalFromAfipTicketsDefaultHelper::NOT_OWNER:
                $this->error('El usuario '.$user_id.' es un empleado: pasá el id del dueño del negocio. No se cambió nada.');

                return 1;

            default:
                $this->error('No existe un usuario con id '.$user_id.'. Pasá el id del dueño del negocio. No se cambió nada.');

                return 1;
        }
    }
}
