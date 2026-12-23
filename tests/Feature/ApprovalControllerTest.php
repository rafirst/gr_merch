<?php

namespace Tests\Feature;

use App\Models\Cabang;
use App\Models\Item;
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
}
