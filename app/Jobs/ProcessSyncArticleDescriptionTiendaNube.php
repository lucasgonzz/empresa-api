<?php

namespace App\Jobs;

use App\Services\TiendaNube\TiendaNubeProductDescriptionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use App\Services\TiendaNube\TiendaNubeSyncArticleService;

class ProcessSyncArticleDescriptionTiendaNube implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $article;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($article)
    {
        $this->article = $article;
    }

    /**
     * Ejecuta el job: actualiza la descripción del producto en Tienda Nube.
     *
     * Si Tienda Nube rechaza la descripción o no responde (RuntimeException del servicio, que ya dejó
     * el log), NO se relanza: así el usuario no ve «Server Error» (cola sync) ni el error se pierde en
     * failed_jobs (cola database). Se deja el artículo marcado como pendiente de sincronizar y un
     * SyncToTNArticle pendiente, que el comando de sincronización reintenta y que, si vuelve a fallar,
     * muestra el motivo en el historial. Otros errores (bugs) siguen su camino normal.
     *
     * @return void
     */
    public function handle()
    {

        if (is_null($this->article->tiendanube_product_id)) return;

        $service = new TiendaNubeProductDescriptionService($this->article->user_id);

        try {
            $service->update_descriptions($this->article);
        } catch (\RuntimeException $e) {
            // Sin tocar updated_at del artículo (Query Builder, sin observers).
            DB::table('articles')
                ->where('id', $this->article->id)
                ->update([
                    'needs_sync_with_tn' => true,
                    'updated_at'         => DB::raw('`updated_at`'),
                ]);

            // Pendiente reintentable y visible.
            TiendaNubeSyncArticleService::add_article_to_sync($this->article);
        }
    }
}
