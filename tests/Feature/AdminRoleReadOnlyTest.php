<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Cabang;
use App\Models\Item;
use App\Models\StockIn;
use App\Models\StockOut;
use App\Models\TransferBarang;
use App\Models\TransferBarangItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminRoleReadOnlyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_all_branch_data_without_mutation_controls(): void
    {
        $admin = $this->createUser('admin', null);
        $source = $this->createCabang('SRC');
        $destination = $this->createCabang('DST');
        $sourceItem = $this->createItem($source, 'ITEM-SRC');
        $destinationItem = $this->createItem($destination, 'ITEM-DST');
        $stockIn = $this->createStockIn($sourceItem, $source, $admin);
        $this->createStockIn($destinationItem, $destination, $admin);
        $stockOut = StockOut::create([
            'item_id' => $sourceItem->id,
            'cabang_id' => $source->id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'status' => 'approved',
            'tanggal' => '2026-10-30',
            'user_id' => $admin->id,
        ]);
        $transfer = TransferBarang::create([
            'from_cabang_id' => $source->id,
            'to_cabang_id' => $destination->id,
            'created_by' => $admin->id,
            'status' => TransferBarang::STATUS_PROSES,
        ]);
        TransferBarangItem::create([
            'transfer_barang_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'jumlah_dikirim' => 1,
        ]);

        $this->actingAs($admin);

        $this->get(route('dashboard'))->assertOk()
            ->assertDontSee('Approval Items');

        $this->get(route('items.index'))->assertOk()
            ->assertSee($sourceItem->nama_items)
            ->assertSee($destinationItem->nama_items)
            ->assertSee($source->nama_cabang)
            ->assertSee($destination->nama_cabang)
            ->assertSee(route('items.export.excel'), false)
            ->assertDontSee(route('items.create'), false)
            ->assertDontSee(route('items.edit', $sourceItem), false);

        $this->get(route('items.show', $destinationItem))->assertOk();

        $this->get(route('stockin.index'))->assertOk()
            ->assertSee($sourceItem->nama_items)
            ->assertSee($destinationItem->nama_items)
            ->assertSee(route('stockin.export.excel'), false)
            ->assertDontSee(route('stockin.create'), false)
            ->assertDontSee(route('stockin.edit', $stockIn), false);
        $this->get(route('stockin.show', $stockIn))->assertOk()
            ->assertDontSee(route('stockin.edit', $stockIn), false);

        $this->get(route('stockout.index'))->assertOk()
            ->assertSee(route('stockout.show', $stockOut), false)
            ->assertDontSee(route('stockout.create'), false)
            ->assertDontSee(route('stockout.edit', $stockOut), false)
            ->assertDontSee('paymentModal-');
        $this->get(route('stockout.show', $stockOut))->assertOk();
        $this->get(route('stockout.invoice', $stockOut))->assertOk();

        $this->get(route('transfers.index'))->assertOk()
            ->assertSee($transfer->fromCabang->nama_cabang)
            ->assertSee($transfer->toCabang->nama_cabang)
            ->assertSee(route('transfers.show', $transfer), false)
            ->assertDontSee(route('transfers.create'), false)
            ->assertDontSee(route('transfers.edit', $transfer), false);
        $this->get(route('transfers.show', $transfer))->assertOk();

        $this->get(route('history.index'))->assertOk()
            ->assertSee(route('history.export.excel'), false);

        $sidebar = $this->get(route('dashboard'))->getContent();
        $this->assertStringNotContainsString('Manajemen User', $sidebar);
        $this->assertStringNotContainsString('Data Cabang', $sidebar);
        $this->assertStringNotContainsString('Approval Items', $sidebar);

        foreach (['items.export.excel', 'stockin.export.excel', 'history.export.excel'] as $routeName) {
            $this->get(route($routeName))->assertOk();
        }
    }

    public function test_admin_cannot_access_mutation_or_administrator_only_routes(): void
    {
        $admin = $this->createUser('admin', null);
        $branch = $this->createCabang('SRC');
        $otherBranch = $this->createCabang('DST');
        $item = $this->createItem($branch, 'ITEM-SRC');
        $stockIn = $this->createStockIn($item, $branch, $admin);
        $stockOut = StockOut::create([
            'item_id' => $item->id,
            'cabang_id' => $branch->id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'status' => 'pending',
            'tanggal' => '2026-10-30',
            'user_id' => $admin->id,
        ]);
        $transfer = TransferBarang::create([
            'from_cabang_id' => $branch->id,
            'to_cabang_id' => $otherBranch->id,
            'created_by' => $admin->id,
            'status' => TransferBarang::STATUS_PROSES,
        ]);

        $this->actingAs($admin);

        foreach ([
            ['items.create'],
            ['items.edit', $item],
            ['items.import.form'],
            ['items.import.template'],
            ['stockin.create'],
            ['stockin.edit', $stockIn],
            ['stockin.import.form'],
            ['stockin.import.template'],
            ['stockout.create'],
            ['stockout.edit', $stockOut],
            ['transfers.create'],
            ['transfers.edit', $transfer],
            ['approval.index'],
            ['approval.show.stockout', $stockOut],
            ['cabang.index'],
            ['cabang.create'],
            ['cabang.show', $branch],
            ['cabang.edit', $branch],
            ['users.index'],
            ['users.create'],
            ['users.show', $admin],
            ['users.edit', $admin],
        ] as $route) {
            $response = $this->get(route($route[0], $route[1] ?? []));
            $this->assertSame(403, $response->status(), 'Admin must be blocked from '.$route[0]);
        }

        $this->withoutMiddleware(VerifyCsrfToken::class);

        foreach ([
            ['POST', route('items.store')],
            ['PUT', route('items.update', $item)],
            ['DELETE', route('items.destroy', $item)],
            ['POST', route('items.import')],
            ['POST', route('stockin.store')],
            ['PUT', route('stockin.update', $stockIn)],
            ['DELETE', route('stockin.destroy', $stockIn)],
            ['POST', route('stockin.import')],
            ['POST', route('stockout.store')],
            ['PUT', route('stockout.update', $stockOut)],
            ['POST', route('stockout.bukti-pembayaran.update', $stockOut)],
            ['POST', route('transfers.store')],
            ['PUT', route('transfers.update', $transfer)],
            ['DELETE', route('transfers.destroy', $transfer)],
            ['POST', route('transfers.receive', $transfer)],
            ['POST', route('users.store')],
            ['PUT', route('users.update', $admin)],
            ['DELETE', route('users.destroy', $admin)],
            ['POST', route('cabang.store')],
            ['PUT', route('cabang.update', $branch)],
            ['DELETE', route('cabang.destroy', $branch)],
            ['POST', route('approval.approve', $stockOut)],
            ['POST', route('approval.reject', $stockOut)],
        ] as [$method, $url]) {
            $response = $this->call($method, $url);
            $this->assertSame(403, $response->status(), 'Admin must be blocked from '.$method.' '.$url);
        }
    }

    public function test_adh_sees_only_branch_data_except_for_the_dashboard_stock_summary(): void
    {
        $source = $this->createCabang('SRC');
        $destination = $this->createCabang('DST');
        $unrelated = $this->createCabang('OTH');
        $adh = $this->createUser('adh', $source->id);
        $sourceItem = $this->createItem($source, 'ITEM-SRC');
        $destinationItem = $this->createItem($destination, 'ITEM-DST');
        $unrelatedItem = $this->createItem($unrelated, 'ITEM-OTH');
        $this->createStockIn($sourceItem, $source, $adh);
        $this->createStockIn($destinationItem, $destination, $adh);
        $stockOut = StockOut::create([
            'item_id' => $sourceItem->id,
            'cabang_id' => $source->id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'status' => 'approved',
            'tanggal' => '2026-10-30',
            'user_id' => $adh->id,
        ]);
        $otherStockOut = StockOut::create([
            'item_id' => $destinationItem->id,
            'cabang_id' => $destination->id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'status' => 'approved',
            'tanggal' => '2026-10-30',
            'user_id' => $adh->id,
        ]);
        $transfer = TransferBarang::create([
            'from_cabang_id' => $source->id,
            'to_cabang_id' => $destination->id,
            'created_by' => $adh->id,
            'status' => TransferBarang::STATUS_PROSES,
        ]);
        $incomingTransfer = TransferBarang::create([
            'from_cabang_id' => $destination->id,
            'to_cabang_id' => $source->id,
            'created_by' => $adh->id,
            'status' => TransferBarang::STATUS_PROSES,
        ]);
        $unrelatedTransfer = TransferBarang::create([
            'from_cabang_id' => $unrelated->id,
            'to_cabang_id' => $destination->id,
            'created_by' => $adh->id,
            'status' => TransferBarang::STATUS_PROSES,
        ]);

        $this->assertTrue($adh->isAdmin());
        $this->assertFalse($adh->canViewAllData());
        $this->actingAs($adh);

        $this->get(route('dashboard'))->assertOk()
            ->assertSee(route('stockin.index'), false)
            ->assertViewHas('totalItems', 1)
            ->assertViewHas('stockItems', fn ($stockItems): bool => $stockItems->total() === 3);
        $this->get(route('items.index'))->assertOk()
            ->assertSee($sourceItem->nama_items)
            ->assertDontSee($destinationItem->nama_items)
            ->assertDontSee($unrelatedItem->nama_items)
            ->assertDontSee(route('items.create'), false);
        $this->get(route('items.show', $destinationItem))->assertForbidden();
        $this->get(route('stockin.index'))->assertOk()
            ->assertSee($sourceItem->nama_items)
            ->assertDontSee($destinationItem->nama_items)
            ->assertDontSee(route('stockin.create'), false);
        $this->get(route('stockout.index'))->assertOk()
            ->assertSee(route('stockout.show', $stockOut), false)
            ->assertDontSee(route('stockout.show', $otherStockOut), false)
            ->assertDontSee(route('stockout.create'), false)
            ->assertDontSee(route('stockout.edit', $stockOut), false)
            ->assertDontSee('paymentModal-');
        $this->get(route('stockout.show', $otherStockOut))->assertForbidden();
        $this->get(route('transfers.index'))->assertOk()
            ->assertSee($transfer->fromCabang->nama_cabang)
            ->assertSee($transfer->toCabang->nama_cabang)
            ->assertSee(route('transfers.show', $incomingTransfer), false)
            ->assertDontSee(route('transfers.show', $unrelatedTransfer), false)
            ->assertDontSee(route('transfers.create'), false);
        $this->get(route('history.index', ['tipe' => 'in']))->assertOk()
            ->assertSee($sourceItem->nama_items)
            ->assertDontSee($destinationItem->nama_items);
        $this->get(route('history.index'))->assertOk();
        $this->get(route('transfers.show', $transfer))->assertOk();
        $this->get(route('transfers.show', $unrelatedTransfer))->assertForbidden();

        foreach (['items.export.excel', 'stockin.export.excel', 'history.export.excel'] as $routeName) {
            $this->get(route($routeName))->assertOk();
        }

        foreach (['items.create', 'stockin.create', 'users.index', 'approval.index'] as $routeName) {
            $this->get(route($routeName))->assertForbidden();
        }
    }

    public function test_administrator_can_create_an_admin_account_without_a_branch(): void
    {
        $administrator = $this->createUser('admin_ho', null);

        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->actingAs($administrator)->post(route('users.store'), [
                'name' => 'Read Only Admin',
                'username' => 'readonly-admin',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'admin',
                'cabang_id' => '',
            ])->assertRedirect(route('users.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', [
            'username' => 'readonly-admin',
            'role' => 'admin',
            'cabang_id' => null,
        ]);
    }

    public function test_administrator_must_assign_a_branch_to_an_adh_account(): void
    {
        $administrator = $this->createUser('admin_ho', null);
        $branch = $this->createCabang('ADH');

        $this->actingAs($administrator)
            ->get(route('users.create'))->assertOk()
            ->assertSee('value="adh"', false)
            ->assertSee('>ADH</option>', false);

        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post(route('users.store'), [
                'name' => 'ADH User',
                'username' => 'adh-user',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'adh',
                'cabang_id' => '',
            ])->assertSessionHasErrors('cabang_id');

        $this->assertDatabaseMissing('users', ['username' => 'adh-user']);

        $this->post(route('users.store'), [
            'name' => 'ADH User',
            'username' => 'adh-user',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'adh',
            'cabang_id' => $branch->id,
        ])->assertRedirect(route('users.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', [
            'username' => 'adh-user',
            'role' => 'adh',
            'cabang_id' => $branch->id,
        ]);

        $adh = User::where('username', 'adh-user')->firstOrFail();
        $this->get(route('users.index'))->assertOk()
            ->assertSee('ADH');
        $this->get(route('users.show', $adh))->assertOk()
            ->assertSee('ADH');

        $this->put(route('users.update', $adh), [
            'name' => $adh->name,
            'username' => $adh->username,
            'role' => 'adh',
            'cabang_id' => $branch->id,
        ])->assertRedirect(route('users.index'))
            ->assertSessionHasNoErrors();
    }

    public function test_administrator_must_assign_a_branch_to_an_mra_account(): void
    {
        $administrator = $this->createUser('admin_ho', null);
        $branch = $this->createCabang('MRA');

        $this->actingAs($administrator)->get(route('users.create'))->assertOk()
            ->assertSee('value="mra"', false)
            ->assertSee('>MRA</option>', false);

        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post(route('users.store'), [
                'name' => 'MRA User',
                'username' => 'mra-user',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'mra',
                'cabang_id' => '',
            ])->assertSessionHasErrors('cabang_id');

        $this->assertDatabaseMissing('users', ['username' => 'mra-user']);

        $this->post(route('users.store'), [
            'name' => 'MRA User',
            'username' => 'mra-user',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'mra',
            'cabang_id' => $branch->id,
        ])->assertRedirect(route('users.index'))
            ->assertSessionHasNoErrors();

        $mra = User::where('username', 'mra-user')->firstOrFail();
        $this->assertSame($branch->id, $mra->cabang_id);
        $this->assertTrue($mra->isMra());
        $this->assertFalse($mra->canViewAllData());

        $this->get(route('users.index'))->assertOk()->assertSee('MRA');
        $this->get(route('users.show', $mra))->assertOk()->assertSee('MRA');
    }

    public function test_admin_role_keeps_the_selected_branch_when_created_and_updated(): void
    {
        $administrator = $this->createUser('admin_ho', null);
        $firstBranch = $this->createCabang('ADM');
        $secondBranch = $this->createCabang('ALT');

        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->actingAs($administrator)->post(route('users.store'), [
                'name' => 'Branch Admin',
                'username' => 'branch-admin',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'admin',
                'cabang_id' => $firstBranch->id,
            ])->assertRedirect(route('users.index'))
            ->assertSessionHasNoErrors();

        $admin = User::where('username', 'branch-admin')->firstOrFail();
        $this->assertSame($firstBranch->id, $admin->cabang_id);

        $this->put(route('users.update', $admin), [
            'name' => $admin->name,
            'username' => $admin->username,
            'role' => 'admin',
            'cabang_id' => $secondBranch->id,
        ])->assertRedirect(route('users.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame($secondBranch->id, $admin->fresh()->cabang_id);
    }

    private function createUser(string $role, ?int $branchId): User
    {
        return User::create([
            'name' => ucfirst($role),
            'username' => $role.'-'.uniqid(),
            'password' => 'password',
            'role' => $role,
            'cabang_id' => $branchId,
        ]);
    }

    private function createCabang(string $suffix): Cabang
    {
        return Cabang::create([
            'kode_cabang' => 'TAG-'.$suffix,
            'nama_cabang' => 'TAG Cabang '.$suffix,
        ]);
    }

    private function createItem(Cabang $branch, string $code): Item
    {
        return Item::create([
            'kode_items' => $code,
            'nama_items' => 'Nama '.$code,
            'kategori' => 'jacket',
            'harga_items' => 100000,
            'stok_items' => 5,
            'harga_jual' => 120000,
            'cabang_id' => $branch->id,
        ]);
    }

    private function createStockIn(Item $item, Cabang $branch, User $user): StockIn
    {
        return StockIn::create([
            'item_id' => $item->id,
            'cabang_id' => $branch->id,
            'jumlah' => 2,
            'tanggal' => '2026-10-30',
            'sumber' => 'Input manual',
            'user_id' => $user->id,
        ]);
    }
}
