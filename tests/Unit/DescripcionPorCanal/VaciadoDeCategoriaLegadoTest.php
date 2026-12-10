<?php

namespace Tests\Unit\DescripcionPorCanal;

use App\Http\Controllers\Helpers\ArticleChannelDescriptionHelper;
use App\Models\Article;
use Illuminate\Http\Request;
use Tests\TestCase;

class VaciadoDeCategoriaLegadoTest extends TestCase
{
    private function aplicar($general_description)
    {
        $article = new Article();
        $article->setRawAttributes([
            'general_description'        => null,
            'general_description_source' => null,
            'descripcion'                => 'plano viejo',
        ]);

        ArticleChannelDescriptionHelper::apply_request($article, new Request(['general_description' => $general_description]));

        return $article;
    }

    public function test_marcador_vacio_en_legado_pasa_a_manual_y_limpia_el_plano()
    {
        $article = $this->aplicar('<p><br></p>');

        $this->assertSame(ArticleChannelDescriptionHelper::SOURCE_MANUAL, $article->general_description_source);
        $this->assertNull($article->general_description);
        $this->assertEmpty($article->descripcion);
    }

    public function test_null_o_vacio_en_legado_no_toca_nada()
    {
        foreach ([null, ''] as $valor) {
            $article = $this->aplicar($valor);

            $this->assertNull($article->general_description_source);
            $this->assertSame('plano viejo', $article->descripcion);
        }
    }
}
