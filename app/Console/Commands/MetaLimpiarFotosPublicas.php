<?php

namespace App\Console\Commands;

use App\Services\Meta\MetaFotoPublicaService;
use Illuminate\Console\Command;

/**
 * Borra las copias públicas de fotos que se hicieron para publicar en Meta (misión meta-fotos-del-chat, 15/12/2026).
 *
 * Al confirmar una publicación (o un anuncio) con la foto del chat, o con la foto de un artículo, se deja una copia JPEG en
 * `storage/app/public/meta/` para que Meta la pueda bajar. Esas copias no se necesitan después: este comando, diario, borra
 * SÓLO los `meta/*.jpg` de más de 100 días (una publicación programada puede esperar hasta 90). No toca ninguna otra carpeta,
 * ninguna otra extensión ni las fotos de los artículos. Toda la lógica vive en `MetaFotoPublicaService::limpiar()`.
 */
class MetaLimpiarFotosPublicas extends Command
{
    protected $signature = 'meta:limpiar-fotos-publicas';

    protected $description = 'Borra las copias públicas de fotos para Meta (meta/*.jpg) de más de 100 días.';

    /**
     * @param  \App\Services\Meta\MetaFotoPublicaService  $servicio
     * @return int
     */
    public function handle(MetaFotoPublicaService $servicio)
    {
        $borradas = $servicio->limpiar();

        $this->info('Copias públicas de fotos para Meta borradas: ' . $borradas . '.');

        return 0;
    }
}
