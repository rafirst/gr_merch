<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Cabang;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_view_items_but_only_sees_read_only_controls(): void
    {
        $cabang = $this->createCabang();
        $staff = $this->createUser('staff_cabang', $cabang->id);
        $item = $this->createItem($cabang);

        $this->actingAs($staff)->get(route('items.index'))
            ->assertOk()
            ->assertSee($item->nama_items)
            ->assertSee(route('items.show', $item))
            ->assertDontSee(route('items.create'))
            ->assertDontSee(route('items.edit', $item))
            ->assertDontSee('items-delete-form')
            ->assertDontSee('fa-edit')
            ->assertDontSee(route('items.import.form'));

        $this->get(route('items.show', $item))->assertOk();
    }

    public function test_staff_cannot_access_item_crud_or_import_endpoints(): void
    {
        $cabang = $this->createCabang();
        $staff = $this->createUser('staff_cabang', $cabang->id);
        $item = $this->createItem($cabang);

        $this->actingAs($staff)->get(route('items.create'))->assertForbidden();
        $this->get(route('items.edit', $item))->assertForbidden();
        $this->post(route('items.store'), [])->assertForbidden();
        $this->put(route('items.update', $item), [])->assertForbidden();
        $this->delete(route('items.destroy', $item))->assertForbidden();
        $this->get(route('items.import.form'))->assertForbidden();
        $this->get(route('items.import.template'))->assertForbidden();
        $this->post(route('items.import'), [])->assertForbidden();

        $this->assertDatabaseHas('items', ['id' => $item->id, 'nama_items' => $item->nama_items]);
    }

    public function test_admin_can_access_item_crud_pages(): void
    {
        $cabang = $this->createCabang();
        $admin = $this->createUser('admin_ho', null);
        $item = $this->createItem($cabang);

        $this->actingAs($admin)->get(route('items.create'))->assertOk();
        $this->get(route('items.edit', $item))->assertOk();
        $this->get(route('items.import.form'))->assertOk();
    }

    public function test_admin_can_create_an_item_with_the_others_category(): void
    {
        $cabang = $this->createCabang();
        $admin = $this->createUser('admin_ho', null);

        $this->actingAs($admin)->get(route('items.create'))
            ->assertOk()
            ->assertSee('value="others"', false)
            ->assertSee('>Others</option>', false);

        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->post(route('items.store'), [
            'kode_items' => 'ITEM-OTHERS',
            'nama_items' => 'Other Merchandise',
            'kategori' => 'others',
            'harga_items' => '50000',
            'harga_jual' => '75000',
            'cabang_id' => $cabang->id,
        ])->assertRedirect(route('items.index'));

        $this->assertDatabaseHas('items', [
            'kode_items' => 'ITEM-OTHERS',
            'kategori' => 'others',
        ]);
    }

    public function test_items_index_shows_stock_instead_of_prices_for_admin_and_staff(): void
    {
        $cabang = $this->createCabang();
        $admin = $this->createUser('admin_ho', null);
        $staff = $this->createUser('staff_cabang', $cabang->id);
        $item = $this->createItem($cabang);
        $item->update(['stok_items' => 37]);

        foreach ([$admin, $staff] as $user) {
            $this->actingAs($user)->get(route('items.index'))
                ->assertOk()
                ->assertSee('<th>Stok</th>', false)
                ->assertSee('<td>37</td>', false)
                ->assertDontSee('Rp 100.000', false);
        }

        $this->actingAs($staff)->get(route('items.show', $item))
            ->assertOk()
            ->assertSee('Rp 100.000', false)
            ->assertSee('Rp 120.000', false);
    }

    private function createCabang(): Cabang
    {
        return Cabang::create([
            'kode_cabang' => 'TAG-01',
            'nama_cabang' => 'TAG Head Office',
        ]);
    }

    private function createUser(string $role, ?int $cabangId): User
    {
        return User::create([
            'name' => ucfirst($role),
            'username' => $role.'-'.uniqid(),
            'password' => 'password',
            'role' => $role,
            'cabang_id' => $cabangId,
        ]);
    }

    private function createItem(Cabang $cabang): Item
    {
        return Item::create([
            'kode_items' => 'ITEM-001',
            'nama_items' => 'Test Item',
            'kategori' => 'jacket',
            'harga_items' => 100000,
            'stok_items' => 0,
            'harga_jual' => 120000,
            'cabang_id' => $cabang->id,
        ]);
    }
}
