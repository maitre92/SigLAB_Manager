<?php

namespace Tests\Feature;

use App\Models\Depense;
use App\Models\User;
use App\Shared\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReliquatsTest extends TestCase
{
    use RefreshDatabase;

    public function test_reliquats_page_shows_receipts_minus_expenses(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::SUPERADMIN->value]));

        Depense::create([
            'titre' => 'Loyer',
            'categorie' => Depense::getCategories()[0],
            'montant' => 25000,
            'date_depense' => now()->startOfMonth(),
        ]);

        $this->get(route('admin.finances.reliquats'))
            ->assertOk()
            ->assertSee('Registre des Reliquats')
            ->assertSee('-25 000 FCFA');
    }

    public function test_expenses_pagination_uses_bootstrap(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::SUPERADMIN->value]));

        foreach (range(1, 25) as $i) {
            Depense::create([
                'titre' => "Dépense {$i}",
                'categorie' => Depense::getCategories()[0],
                'montant' => 100,
                'date_depense' => now(),
            ]);
        }

        $this->get(route('admin.finances.expenses'))
            ->assertOk()
            ->assertSee('page-item', false)
            ->assertDontSee('<svg class="w-5 h-5"', false);
    }
}
