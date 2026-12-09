<?php

namespace Tests\Feature\Vender;

use App\Models\Article;
use App\Models\User;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t221-m59, ronda 2: el artículo elegido para el descuento del medio de pago en
 * Personalizado puede haber sido borrado (soft delete) después de guardarse. El formulario del perfil
 * manda el modelo completo con ese id ya guardado: si no cambió, no se valida de nuevo y no bloquea
 * el guardado de otros campos. El 422 queda sólo para un id NUEVO ajeno o inexistente.
 */
class DescuentoPagoEnPersonalizadoArticuloBorradoTest extends EmpresaTestCase
{
    /** Columna de `users` con el id del artículo elegido por el dueño. */
    private const COLUMN = 'custom_price_payment_discount_article_id';

    /** Mensaje exacto del rechazo por artículo ajeno. */
    private const FOREIGN_ARTICLE_MESSAGE = 'El artículo elegido para el descuento por medio de pago no es de este negocio.';

    /**
     * Crea el artículo Varios de un negocio.
     *
     * @param User $owner Dueño del artículo.
     * @return Article
     */
    private function create_varios_article(User $owner): Article
    {
        return Article::create([
            'name' => 'Varios',
            'user_id' => $owner->id,
            'final_price' => 100,
            'status' => 'active',
        ]);
    }

    /**
     * Deja guardado el Varios del dueño y lo borra (soft delete).
     *
     * @param User $owner Dueño del negocio.
     * @return Article El artículo borrado.
     */
    private function save_and_delete_varios(User $owner): Article
    {
        $varios = $this->create_varios_article($owner);
        $owner->{self::COLUMN} = $varios->id;
        $owner->save();
        $varios->delete();

        return $varios;
    }

    /**
     * (1) Con el artículo guardado ya borrado, un PUT del perfil completo que sólo cambia el nombre
     * se guarda (200) y conserva el valor tal cual.
     */
    public function test_unchanged_deleted_article_does_not_block_profile(): void
    {
        $owner = auth()->user();
        $varios = $this->save_and_delete_varios($owner);

        $profile = array_replace($owner->fresh()->toArray(), ['name' => 'Nombre nuevo borrado']);
        $this->putJson('api/user/'.$owner->id, $profile)->assertOk();

        $this->assertSame('Nombre nuevo borrado', $owner->fresh()->name);
        $this->assertSame($varios->id, $owner->fresh()->{self::COLUMN});
    }

    /**
     * (2) Un id NUEVO de otro negocio sigue dando 422 con el mensaje exacto, sin guardar nada,
     * aunque el valor guardado sea un artículo borrado.
     */
    public function test_new_foreign_article_still_rejected(): void
    {
        $owner = auth()->user();
        $varios = $this->save_and_delete_varios($owner);
        $foreign = $this->create_varios_article(User::factory()->create());
        $name_before = $owner->fresh()->name;

        $profile = array_replace($owner->fresh()->toArray(), [
            'name' => 'No debe guardarse',
            self::COLUMN => $foreign->id,
        ]);
        $this->putJson('api/user/'.$owner->id, $profile)
            ->assertStatus(422)
            ->assertJsonPath('message', self::FOREIGN_ARTICLE_MESSAGE);

        $this->assertSame($name_before, $owner->fresh()->name);
        $this->assertSame($varios->id, $owner->fresh()->{self::COLUMN});
    }

    /**
     * (3) Mandar null limpia la opción aunque el valor guardado sea un artículo borrado.
     */
    public function test_null_clears_option_even_if_saved_article_is_deleted(): void
    {
        $owner = auth()->user();
        $this->save_and_delete_varios($owner);

        $profile = array_replace($owner->fresh()->toArray(), [self::COLUMN => null]);
        $this->putJson('api/user/'.$owner->id, $profile)
            ->assertOk()
            ->assertJsonPath('model.'.self::COLUMN, null);

        $this->assertNull($owner->fresh()->{self::COLUMN});
    }
}
