<?php

namespace Tests\Feature;

use App\Models\Cabang;
use App\Models\Item;
use App\Models\MraItemStock;
use App\Models\StockIn;
use App\Models\StockInEditRequest;
use App\Models\StockOut;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovalControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_approval_only_decrements_stock_once(): void
    {
        $cabang = Cabang::create([
            'kode_cabang' => 'C01',
            'nama_cabang' => 'Cabang C01',
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'username' => 'admin-approval',
            'password' => 'password',
            'role' => 'admin_ho',
        ]);
        $item = Item::create([
            'kode_items' => 'ITEM-APPROVAL',
            'nama_items' => 'Test Item',
            'kategori' => 'jacket',
            'harga_items' => 100000,
            'stok_items' => 2,
            'harga_jual' => 120000,
            'cabang_id' => $cabang->id,
        ]);
        $stockOut = StockOut::create([
            'item_id' => $item->id,
            'cabang_id' => $cabang->id,
            'jumlah' => 2,
            'jenis' => 'request',
            'status' => 'pending',
            'tanggal' => now()->toDateString(),
            'user_id' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->post(route('approval.approve', $stockOut))
            ->assertRedirect(route('approval.index'))
            ->assertSessionHas('success');

        $this->post(route('approval.approve', $stockOut))
            ->assertRedirect(route('approval.index'))
            ->assertSessionHas('error');

        $this->assertSame('approved', $stockOut->fresh()->status);
        $this->assertSame(0, $item->fresh()->stok_items);
    }

    public function test_approving_stock_in_edit_updates_the_assigned_mra_balance(): void
    {
        $cabang = Cabang::create([
            'kode_cabang' => 'MRA1',
            'nama_cabang' => 'Cabang MRA',
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'username' => 'admin-stockin-approval',
            'password' => 'password',
            'role' => 'admin_ho',
        ]);
        $mra = User::create([
            'name' => 'MRA User',
            'username' => 'mra-stockin-approval',
            'password' => 'password',
            'role' => 'mra',
            'cabang_id' => $cabang->id,
        ]);
        $item = Item::create([
            'kode_items' => 'KD-TAG-26',
            'nama_items' => 'Tag Item',
            'kategori' => 'jacket',
            'harga_items' => 100000,
            'stok_items' => 20,
            'harga_jual' => 120000,
            'cabang_id' => $cabang->id,
        ]);
        $stockIn = StockIn::create([
            'item_id' => $item->id,
            'cabang_id' => $cabang->id,
            'jumlah' => 5,
            'tanggal' => now()->toDateString(),
            'user_id' => $admin->id,
            'recipient_user_id' => $mra->id,
        ]);
        MraItemStock::create(['item_id' => $item->id, 'user_id' => $mra->id, 'quantity' => 5]);
        $editRequest = StockInEditRequest::create([
            'stock_in_id' => $stockIn->id,
            'old_item_id' => $item->id,
            'new_item_id' => $item->id,
            'old_recipient_user_id' => $mra->id,
            'new_recipient_user_id' => $mra->id,
            'old_jumlah' => 5,
            'new_jumlah' => 3,
            'old_tanggal' => now()->toDateString(),
            'new_tanggal' => now()->toDateString(),
            'requested_by' => $mra->id,
            'status' => 'pending',
        ]);

        $this->actingAs($admin)->post(route('approval.stockin.edit.approve', $editRequest))
            ->assertRedirect(route('approval.index'))
            ->assertSessionHas('success');

        $this->assertSame(3, $stockIn->fresh()->jumlah);
        $this->assertSame(3, MraItemStock::where('item_id', $item->id)
            ->where('user_id', $mra->id)
            ->value('quantity'));
        $this->assertSame(20, $item->fresh()->stok_items);
    }

    public function test_approving_an_mra_stock_out_deducts_only_its_assigned_balance(): void
    {
        $cabang = Cabang::create([
            'kode_cabang' => 'MRA2',
            'nama_cabang' => 'Cabang MRA',
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'username' => 'admin-mra-stockout',
            'password' => 'password',
            'role' => 'admin_ho',
        ]);
        $mra = User::create([
            'name' => 'MRA User',
            'username' => 'mra-stockout',
            'password' => 'password',
            'role' => 'mra',
            'cabang_id' => $cabang->id,
        ]);
        $item = Item::create([
            'kode_items' => 'KD-TAG-26',
            'nama_items' => 'Tag Item',
            'kategori' => 'jacket',
            'harga_items' => 100000,
            'stok_items' => 20,
            'harga_jual' => 120000,
            'cabang_id' => $cabang->id,
        ]);
        MraItemStock::create(['item_id' => $item->id, 'user_id' => $mra->id, 'quantity' => 5]);
        $stockOut = StockOut::create([
            'item_id' => $item->id,
            'cabang_id' => $cabang->id,
            'jumlah' => 3,
            'jenis' => 'request',
            'status' => 'pending',
            'tanggal' => now()->toDateString(),
            'user_id' => $mra->id,
        ]);

        $this->actingAs($admin)->post(route('approval.approve', $stockOut))
            ->assertRedirect(route('approval.index'))
            ->assertSessionHas('success');

        $this->assertSame(20, $item->fresh()->stok_items);
        $this->assertSame(2, MraItemStock::where('item_id', $item->id)
            ->where('user_id', $mra->id)
            ->value('quantity'));
    }
}
