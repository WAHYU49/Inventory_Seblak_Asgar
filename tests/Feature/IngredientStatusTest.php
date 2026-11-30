<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\Recipe;
use App\Models\RecipeDetail;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class IngredientStatusTest extends TestCase
{
    use DatabaseTransactions;

    public function test_active_ingredient_can_be_deactivated_without_changing_stock_or_movements(): void
    {
        $this->actingAs(User::factory()->create());
        $ingredient = $this->createIngredient('Bahan Aktif', 'Bumbu', 4);
        $movement = $this->createMovement($ingredient);

        $this->delete(route('ingredients.destroy', $ingredient))
            ->assertRedirect(route('ingredients.index'))
            ->assertSessionHas('success', 'Bahan baku berhasil dinonaktifkan.');

        $this->assertFalse($ingredient->fresh()->is_active);
        $this->assertSame(4.0, (float) $ingredient->fresh()->current_stock);
        $this->assertDatabaseHas('stock_movements', [
            'id' => $movement->id,
            'ingredient_id' => $ingredient->id,
            'quantity' => '2.000',
        ]);
    }

    public function test_status_filter_combines_with_name_and_category_and_all_shows_both_statuses(): void
    {
        $this->actingAs(User::factory()->create());
        $search = 'Status-'.Str::random(8);
        $inactive = $this->createIngredient($search.' Nonaktif', 'Bumbu', 3, false);
        $this->createIngredient($search.' Aktif', 'Bumbu', 3);
        $this->createIngredient($search.' Kategori Lain', 'Topping', 3, false);

        $this->get(route('ingredients.index', [
            'search' => $search,
            'category' => 'Bumbu',
            'status' => 'inactive',
        ]))
            ->assertOk()
            ->assertSee($inactive->name)
            ->assertSee('Aktifkan Kembali')
            ->assertSee('name="status"', false)
            ->assertDontSee($search.' Aktif')
            ->assertDontSee($search.' Kategori Lain');

        $this->get(route('ingredients.index', [
            'search' => $search,
            'category' => 'Bumbu',
        ]))
            ->assertOk()
            ->assertSee($search.' Nonaktif')
            ->assertSee($search.' Aktif')
            ->assertDontSee($search.' Kategori Lain');
    }

    public function test_reactivation_changes_only_status_and_preserves_related_history(): void
    {
        $this->actingAs(User::factory()->create());
        $ingredient = $this->createIngredient('Bahan Nonaktif', 'Bumbu', 4, false);

        $purchase = Purchase::create([
            'purchase_number' => 'PB-STATUS-TEST',
            'purchase_date' => '2026-11-20',
            'total_amount' => 20,
        ]);
        $purchaseDetail = PurchaseDetail::create([
            'purchase_id' => $purchase->id,
            'ingredient_id' => $ingredient->id,
            'quantity' => 2,
            'unit_price' => 10,
            'subtotal' => 20,
        ]);

        $category = Category::create(['name' => 'Menu Status Uji']);
        $product = Product::create([
            'category_id' => $category->id,
            'code' => 'PR-STATUS-TEST',
            'name' => 'Produk Status Uji',
            'selling_price' => 15,
        ]);
        $recipe = Recipe::create([
            'product_id' => $product->id,
            'name' => 'Resep Status Uji',
        ]);
        $recipeDetail = RecipeDetail::create([
            'recipe_id' => $recipe->id,
            'ingredient_id' => $ingredient->id,
            'quantity' => 1,
        ]);

        $sale = Sale::create([
            'sale_number' => 'PJ-STATUS-TEST',
            'sale_date' => '2026-11-20',
            'total_amount' => 15,
        ]);
        $saleDetail = SaleDetail::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 15,
            'subtotal' => 15,
        ]);
        $movement = $this->createMovement($ingredient);

        $this->patch(route('ingredients.activate', $ingredient))
            ->assertRedirect(route('ingredients.index'))
            ->assertSessionHas('success', 'Bahan baku berhasil diaktifkan kembali.');

        $ingredient->refresh();
        $this->assertTrue($ingredient->is_active);
        $this->assertSame(4.0, (float) $ingredient->current_stock);
        $this->assertSame(25.0, (float) $ingredient->purchase_price);

        $this->assertDatabaseHas('purchase_details', $purchaseDetail->getAttributes());
        $this->assertDatabaseHas('recipe_details', $recipeDetail->getAttributes());
        $this->assertDatabaseHas('sale_details', $saleDetail->getAttributes());
        $this->assertDatabaseHas('stock_movements', $movement->getAttributes());
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('recipes', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_already_active_ingredient_is_not_updated_by_reactivation(): void
    {
        $this->actingAs(User::factory()->create());
        $ingredient = $this->createIngredient('Bahan Sudah Aktif', 'Bumbu', 4);
        $originalUpdatedAt = $ingredient->updated_at->toDateTimeString();

        $this->patch(route('ingredients.activate', $ingredient))
            ->assertRedirect(route('ingredients.index'))
            ->assertSessionHas('success', 'Bahan baku sudah aktif.');

        $this->assertTrue($ingredient->fresh()->is_active);
        $this->assertSame($originalUpdatedAt, $ingredient->fresh()->updated_at->toDateTimeString());
    }

    public function test_reactivated_ingredient_is_available_for_new_purchases_and_recipes(): void
    {
        $this->actingAs(User::factory()->create());
        $ingredient = $this->createIngredient('Bahan Kembali Aktif', 'Bumbu', 4, false);
        $category = Category::create(['name' => 'Menu Baru Uji']);
        $product = Product::create([
            'category_id' => $category->id,
            'code' => 'PR-NEW-STATUS-TEST',
            'name' => 'Produk Baru Uji',
            'selling_price' => 15,
        ]);

        $this->patch(route('ingredients.activate', $ingredient))
            ->assertRedirect(route('ingredients.index'));

        $this->getJson(route('ingredients.autocomplete', [
            'q' => 'Bahan Kembali',
            'active_only' => true,
        ]))
            ->assertOk()
            ->assertJsonPath('data.0.id', $ingredient->id);
        $this->get(route('recipes.create'))
            ->assertOk()
            ->assertSee($ingredient->name);

        $this->post(route('recipes.store'), [
            'product_id' => $product->id,
            'name' => 'Resep Bahan Aktif',
            'details' => [
                ['ingredient_id' => $ingredient->id, 'quantity' => 1],
            ],
        ])->assertRedirect(route('recipes.index'));

        $this->post(route('purchases.store'), [
            'idempotency_key' => (string) Str::uuid(),
            'purchase_date' => '2026-11-20',
            'details' => [
                ['ingredient_id' => $ingredient->id, 'quantity' => 1],
            ],
        ])->assertRedirect(route('purchases.index'));

        $this->assertDatabaseHas('recipe_details', [
            'recipe_id' => Recipe::where('product_id', $product->id)->value('id'),
            'ingredient_id' => $ingredient->id,
        ]);
        $this->assertSame(5.0, (float) $ingredient->fresh()->current_stock);
    }

    public function test_reactivation_endpoint_requires_authentication(): void
    {
        $ingredient = $this->createIngredient('Bahan Dilindungi', 'Bumbu', 0, false);

        $this->patch(route('ingredients.activate', $ingredient))
            ->assertRedirect(route('login'));

        $this->assertFalse($ingredient->fresh()->is_active);
    }

    private function createIngredient(
        string $name,
        ?string $category,
        float $stock,
        bool $active = true
    ): Ingredient {
        return Ingredient::create([
            'code' => 'BB-'.Str::upper(Str::random(12)),
            'name' => $name,
            'category' => $category,
            'unit' => 'gram',
            'current_stock' => $stock,
            'minimum_stock' => 1,
            'purchase_price' => 25,
            'is_active' => $active,
        ]);
    }

    private function createMovement(Ingredient $ingredient): StockMovement
    {
        return StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'type' => 'purchase',
            'quantity' => 2,
            'stock_before' => 2,
            'stock_after' => 4,
        ]);
    }
}
