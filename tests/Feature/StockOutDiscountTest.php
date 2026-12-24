<?php

namespace Tests\Feature;

use App\Exports\HistoryExport;
use App\Exports\ItemsExport;
use App\Exports\StockItemsExport;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Cabang;
use App\Models\Item;
use App\Models\MraItemStock;
use App\Models\StockIn;
use App\Models\StockOut;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StockOutDiscountTest extends TestCase
{
    use RefreshDatabase;

    public function test_retail_non_ktp_sale_stores_zero_discount_without_nik(): void
    {
        [$user, $item] = $this->createSaleContext();
        $payload = $this->salePayload($item, 'retail_non_ktp');
        unset($payload['nomor_telepon'], $payload['alamat_customer']);

        $this->actingAs($user)->post(route('stockout.store'), $payload)
            ->assertRedirect(route('stockout.index'));

        $stockOut = StockOut::firstOrFail();

        $this->assertSame(0.0, (float) $stockOut->discount);
        $this->assertNull($stockOut->nik_ktp);
        $this->assertNull($stockOut->nomor_telepon);
        $this->assertNull($stockOut->alamat_customer);
        $this->assertSame('approved', $stockOut->status);
        $this->assertSame(240000.0, (float) $stockOut->total);
        $this->assertSame(120000.0, (float) $stockOut->harga_jual);
        $this->assertSame(8, $item->fresh()->stok_items);
        $this->assertSame('Retail - Non KTP', $stockOut->discountLabel());
        $this->assertFalse($stockOut->requiresNikKtp());
    }

    public function test_retail_ktp_sale_still_requires_nik(): void
    {
        [$user, $item] = $this->createSaleContext();

        $this->actingAs($user)->post(route('stockout.store'), $this->salePayload($item, 'retail'))
            ->assertSessionHasErrors('nik_ktp');

        $this->assertDatabaseMissing('stock_outs', ['item_id' => $item->id]);
        $this->assertSame(10, $item->fresh()->stok_items);
    }

    public function test_member_sale_still_requires_jabatan_and_waits_for_approval(): void
    {
        [$user, $item] = $this->createSaleContext();
        $payload = $this->salePayload($item, 'member');
        $payload['nik_ktp'] = '1234567890123456';

        $this->actingAs($user)->post(route('stockout.store'), $payload)
            ->assertSessionHasErrors('jabatan');

        $payload['jabatan'] = 'Sales Manager';
        $this->actingAs($user)->post(route('stockout.store'), $payload)
            ->assertRedirect(route('stockout.index'));

        $stockOut = StockOut::firstOrFail();

        $this->assertSame(15.0, (float) $stockOut->discount);
        $this->assertSame('1234567890123456', $stockOut->nik_ktp);
        $this->assertSame('Sales Manager', $stockOut->jabatan);
        $this->assertSame('pending', $stockOut->status);
        $this->assertTrue($stockOut->butuhApproval());

        $this->actingAs($user)->get(route('stockout.edit', $stockOut))
            ->assertOk()
            ->assertSee('name="nik_ktp"', false)
            ->assertSee('name="jabatan"', false);

        $this->actingAs($user)->put(route('stockout.update', $stockOut), [
            'item_id' => [$item->id],
            'jumlah' => [2],
            'nik_ktp' => '1234567890123456',
            'jabatan' => 'Sales Manager',
        ])->assertRedirect(route('stockout.index'));

        $this->assertSame('1234567890123456', $stockOut->fresh()->nik_ktp);
    }

    public function test_member_sale_requires_a_valid_nik(): void
    {
        [$user, $item] = $this->createSaleContext();
        $payload = $this->salePayload($item, 'member');
        $payload['jabatan'] = 'Sales Manager';

        $this->actingAs($user)->post(route('stockout.store'), $payload)
            ->assertSessionHasErrors('nik_ktp');

        $payload['nik_ktp'] = '1234';
        $this->actingAs($user)->post(route('stockout.store'), $payload)
            ->assertSessionHasErrors('nik_ktp');

        $this->assertDatabaseMissing('stock_outs', ['item_id' => $item->id]);
        $this->assertSame(10, $item->fresh()->stok_items);
    }

    public function test_foto_id_card_column_is_removed(): void
    {
        $this->assertFalse(Schema::hasColumn('stock_outs', 'foto_id_card'));
    }

    public function test_member_detail_shows_nik_and_jabatan_without_photo_upload_row(): void
    {
        [$user, $item] = $this->createSaleContext();
        $stockOut = StockOut::create([
            'item_id' => $item->id,
            'cabang_id' => $item->cabang_id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'jenis_pembayaran' => 'transfer',
            'nama_customer' => 'Customer Test',
            'nik_ktp' => '1234567890123456',
            'jabatan' => 'Sales Manager',
            'harga_jual' => 120000,
            'discount' => 15,
            'total' => 102000,
            'status' => 'pending',
            'tanggal' => now()->toDateString(),
            'user_id' => $user->id,
        ]);

        $this->actingAs($user)->get(route('stockout.show', $stockOut))
            ->assertOk()
            ->assertSee('NIK KTP')
            ->assertSee('1234567890123456')
            ->assertSee('Jabatan')
            ->assertSee('Sales Manager')
            ->assertDontSee('Foto ID Card');
    }

    public function test_create_form_lists_all_three_discount_options(): void
    {
        [$user] = $this->createSaleContext();

        $this->actingAs($user)->get(route('stockout.create'))
            ->assertOk()
            ->assertSee('TAG Member')
            ->assertSee('Retail - KTP')
            ->assertSee('Retail - Non KTP')
            ->assertSee('1x Foldable Umbrella')
            ->assertSee('1x Racing Cap')
            ->assertSee('1x T-Shirt')
            ->assertSee('1x Tumbler')
            ->assertSee('1x Jacket')
            ->assertSee('1x Mechanic')
            ->assertSee('1x Kalender Dinding')
            ->assertSee('1x Kalender Meja')
            ->assertSee('name="jabatan"', false)
            ->assertSee('name="nik_ktp"', false)
            ->assertDontSee('name="id_card"', false)
            ->assertSee('data-harga-jual="120000.00"', false)
            ->assertSee("'Discount ' + discount + '%'", false)
            ->assertSee("discountInput.value === 'retail_non_ktp'", false)
            ->assertSee("const dpp = jenisSelect.value === 'DO' ? subtotal : total;", false)
            ->assertSee('Math.round(dpp * 0.11)', false)
            ->assertSee('id="previewDiscountRow"', false);
    }

    public function test_mra_create_form_only_lists_allowed_items_from_its_branch(): void
    {
        [$mra, $branch] = $this->createMraContext();
        $calendarWall = $this->createItemForBranch($branch, 'KD-TAG-26');
        $calendarDesk = $this->createItemForBranch($branch, 'KM-TAG-26');
        $otherItem = $this->createItemForBranch($branch, 'OTHER-001');
        $otherBranch = $this->createBranch('MRA2');
        $sameCodeAtOtherBranch = $this->createItemForBranch($otherBranch, 'KD-TAG-26');

        $this->actingAs($mra)->get(route('stockout.create'))
            ->assertOk()
            ->assertSee('data-item-id="'.$calendarWall->id.'"', false)
            ->assertSee('data-item-id="'.$calendarDesk->id.'"', false)
            ->assertDontSee('data-item-id="'.$otherItem->id.'"', false)
            ->assertDontSee('data-item-id="'.$sameCodeAtOtherBranch->id.'"', false);
    }

    public function test_mra_item_stockin_and_dashboard_lists_only_its_two_calendar_items(): void
    {
        [$mra, $branch] = $this->createMraContext();
        $calendarWall = $this->createItemForBranch($branch, 'KD-TAG-26');
        $calendarDesk = $this->createItemForBranch($branch, 'KM-TAG-26');
        $otherItem = $this->createItemForBranch($branch, 'OTHER-001');

        foreach ([$calendarWall, $calendarDesk, $otherItem] as $item) {
            StockIn::create([
                'item_id' => $item->id,
                'cabang_id' => $branch->id,
                'jumlah' => 1,
                'tanggal' => now()->toDateString(),
                'user_id' => $mra->id,
                'recipient_user_id' => $mra->id,
            ]);
        }

        $this->actingAs($mra)->get(route('items.index'))
            ->assertOk()
            ->assertSee('KD-TAG-26')
            ->assertSee('KM-TAG-26')
            ->assertDontSee('OTHER-001');

        $this->get(route('stockin.index'))
            ->assertOk()
            ->assertSee('KD-TAG-26')
            ->assertSee('KM-TAG-26')
            ->assertDontSee('OTHER-001');

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('KD-TAG-26')
            ->assertSee('KM-TAG-26')
            ->assertDontSee('OTHER-001');

        $this->assertSame(
            ['KD-TAG-26', 'KM-TAG-26'],
            (new ItemsExport)->collection()->pluck('kode_items')->all(),
        );
        $this->assertSame(
            ['KD-TAG-26', 'KM-TAG-26'],
            (new StockItemsExport)->collection()->pluck('kode_items')->all(),
        );
    }

    public function test_mra_item_views_and_exports_use_its_own_balance_instead_of_branch_stock(): void
    {
        [$mra, $branch] = $this->createMraContext();
        $otherMra = User::create([
            'name' => 'Another MRA',
            'username' => 'mra-'.uniqid(),
            'password' => 'password',
            'role' => 'mra',
            'cabang_id' => $branch->id,
        ]);
        $item = $this->createItemForBranch($branch, 'KD-TAG-26');
        $item->update(['stok_items' => 30]);
        MraItemStock::create(['item_id' => $item->id, 'user_id' => $mra->id, 'quantity' => 5]);
        MraItemStock::create(['item_id' => $item->id, 'user_id' => $otherMra->id, 'quantity' => 8]);

        $this->actingAs($mra)->get(route('items.index'))
            ->assertOk()
            ->assertViewHas('items', fn ($items): bool => $items->count() === 1
                && $items->first()->stok_items === 5);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('totalStok', 5)
            ->assertViewHas('stockItems', fn ($stockItems): bool => $stockItems->total() === 1
                && $stockItems->getCollection()->first()['total_stok'] === 5);

        $itemsExport = new ItemsExport;
        $this->assertSame(5, $itemsExport->map($itemsExport->collection()->first())[4]);
        $stockItemsExport = new StockItemsExport;
        $this->assertSame(5, $stockItemsExport->map($stockItemsExport->collection()->first())[4]);
    }

    public function test_mra_history_and_stockout_index_only_show_its_own_allowed_transactions(): void
    {
        [$mra, $branch] = $this->createMraContext();
        $calendarWall = $this->createItemForBranch($branch, 'KD-TAG-26');
        $otherItem = $this->createItemForBranch($branch, 'OTHER-001');
        $crc = User::create([
            'name' => 'CRC User',
            'username' => 'crc-'.uniqid(),
            'password' => 'password',
            'role' => 'staff_cabang',
            'cabang_id' => $branch->id,
        ]);
        $mraTransaction = StockOut::create([
            'item_id' => $calendarWall->id,
            'cabang_id' => $branch->id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'nama_customer' => 'MRA Own Transaction',
            'status' => 'approved',
            'tanggal' => now()->toDateString(),
            'user_id' => $mra->id,
        ]);
        $crcTransaction = StockOut::create([
            'item_id' => $calendarWall->id,
            'cabang_id' => $branch->id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'nama_customer' => 'CRC Other Transaction',
            'status' => 'approved',
            'tanggal' => now()->toDateString(),
            'user_id' => $crc->id,
        ]);
        StockOut::create([
            'item_id' => $otherItem->id,
            'cabang_id' => $branch->id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'nama_customer' => 'MRA Disallowed Item Transaction',
            'status' => 'approved',
            'tanggal' => now()->toDateString(),
            'user_id' => $mra->id,
        ]);

        $this->actingAs($mra);
        $this->assertSame(
            [$mraTransaction->id],
            (new HistoryExport(['tipe' => 'out']))->collection()->pluck('id')->all(),
        );

        $this->actingAs($mra)->get(route('stockout.index'))
            ->assertOk()
            ->assertSee('MRA Own Transaction')
            ->assertDontSee('CRC Other Transaction')
            ->assertDontSee('MRA Disallowed Item Transaction');

        $historyResponse = $this->get(route('history.index', ['tipe' => 'out']));
        $historyResponse
            ->assertOk()
            ->assertSee('of 1 results');

        $this->get(route('history.show', ['type' => 'out', 'id' => $crcTransaction->id]))
            ->assertForbidden();

        $this->get(route('stockout.show', $crcTransaction))
            ->assertForbidden();

        $this->get(route('history.show', ['type' => 'out', 'id' => $mraTransaction->id]))
            ->assertOk();
    }

    public function test_mra_stockin_detail_only_shows_its_own_records_for_allowed_items(): void
    {
        [$mra, $branch] = $this->createMraContext();
        $calendarWall = $this->createItemForBranch($branch, 'KD-TAG-26');
        $crc = User::create([
            'name' => 'CRC User',
            'username' => 'crc-'.uniqid(),
            'password' => 'password',
            'role' => 'staff_cabang',
            'cabang_id' => $branch->id,
        ]);
        $ownStockIn = StockIn::create([
            'item_id' => $calendarWall->id,
            'cabang_id' => $branch->id,
            'jumlah' => 1,
            'tanggal' => now()->toDateString(),
            'sumber' => 'MRA source',
            'user_id' => $mra->id,
            'recipient_user_id' => $mra->id,
        ]);
        $crcStockIn = StockIn::create([
            'item_id' => $calendarWall->id,
            'cabang_id' => $branch->id,
            'jumlah' => 2,
            'tanggal' => now()->toDateString(),
            'sumber' => 'CRC source',
            'user_id' => $crc->id,
        ]);

        $this->actingAs($mra)->get(route('stockin.index'))
            ->assertOk()
            ->assertSee(route('stockin.show', $ownStockIn), false)
            ->assertDontSee(route('stockin.show', $crcStockIn), false);

        $this->get(route('stockin.show', $crcStockIn))
            ->assertForbidden();

        $this->get(route('stockin.show', $ownStockIn))
            ->assertOk()
            ->assertSee('MRA source')
            ->assertDontSee('CRC source');
    }

    public function test_stock_in_can_assign_new_stock_to_the_mra_inventory(): void
    {
        [$mra, $branch] = $this->createMraContext();
        $admin = User::create([
            'name' => 'Administrator',
            'username' => 'admin-stockin-'.uniqid(),
            'password' => 'password',
            'role' => 'admin_ho',
        ]);
        $item = $this->createItemForBranch($branch, 'KD-TAG-26');

        $this->actingAs($admin)->post(route('stockin.store'), [
            'item_id' => $item->id,
            'recipient_user_id' => $mra->id,
            'jumlah' => 6,
            'tanggal' => now()->toDateString(),
            'sumber' => 'Transfer masuk',
        ])->assertRedirect(route('stockin.index'));

        $stockIn = StockIn::firstOrFail();
        $this->assertSame($mra->id, $stockIn->recipient_user_id);
        $this->assertSame(10, $item->fresh()->stok_items);
        $this->assertSame(6, MraItemStock::where('item_id', $item->id)
            ->where('user_id', $mra->id)
            ->value('quantity'));

        $this->actingAs($mra)->get(route('stockin.index'))
            ->assertOk()
            ->assertSee(route('stockin.show', $stockIn), false);
    }

    public function test_mra_cannot_issue_an_item_with_an_unlisted_code(): void
    {
        [$mra, $branch] = $this->createMraContext();
        $allowedItem = $this->createItemForBranch($branch, 'KD-TAG-26');
        $unlistedItem = $this->createItemForBranch($branch, 'OTHER-001');
        $this->withoutMiddleware(VerifyCsrfToken::class);

        $this->actingAs($mra)->post(route('stockout.store'), $this->salePayload($unlistedItem, 'retail_non_ktp'))
            ->assertSessionHasErrors('item_id');

        $this->assertDatabaseMissing('stock_outs', ['item_id' => $unlistedItem->id]);
        $this->assertSame(10, $unlistedItem->fresh()->stok_items);
        MraItemStock::create(['item_id' => $allowedItem->id, 'user_id' => $mra->id, 'quantity' => 10]);

        $this->post(route('stockout.store'), $this->salePayload($allowedItem, 'retail_non_ktp'))
            ->assertRedirect(route('stockout.index'));

        $this->assertDatabaseHas('stock_outs', [
            'item_id' => $allowedItem->id,
            'user_id' => $mra->id,
        ]);
        $this->assertSame(10, $allowedItem->fresh()->stok_items);
        $this->assertSame(8, MraItemStock::where('item_id', $allowedItem->id)
            ->where('user_id', $mra->id)
            ->value('quantity'));
    }

    public function test_mra_cannot_update_a_stockout_to_an_item_with_an_unlisted_code(): void
    {
        [$mra, $branch] = $this->createMraContext();
        $allowedItem = $this->createItemForBranch($branch, 'KD-TAG-26');
        $unlistedItem = $this->createItemForBranch($branch, 'OTHER-001');
        $stockOut = StockOut::create([
            'item_id' => $allowedItem->id,
            'cabang_id' => $branch->id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'status' => 'pending',
            'tanggal' => now()->toDateString(),
            'user_id' => $mra->id,
        ]);
        $this->withoutMiddleware(VerifyCsrfToken::class);

        $this->actingAs($mra)->put(route('stockout.update', $stockOut), [
            'item_id' => [$unlistedItem->id],
            'jumlah' => [1],
        ])->assertSessionHasErrors('item_id');

        $this->assertSame($allowedItem->id, $stockOut->fresh()->item_id);
    }

    public function test_each_new_bundle_option_is_accepted_for_do_stock_outs(): void
    {
        [$user, $item] = $this->createSaleContext();
        $bundleOptions = ['paket_d', 'paket_e', 'paket_f', 'paket_g', 'paket_h', 'paket_i', 'paket_j', 'paket_k'];
        $this->withoutMiddleware(VerifyCsrfToken::class);

        foreach ($bundleOptions as $bundleOption) {
            $this->actingAs($user)->post(route('stockout.store'), [
                'item_id' => [$item->id],
                'jumlah' => [1],
                'jenis' => 'DO',
                'nomor_spk' => 'SPK-BUNDLE',
                'paket_bundling' => $bundleOption,
                'tanggal' => now()->toDateString(),
            ])->assertRedirect(route('stockout.index'));

            $this->assertDatabaseHas('stock_outs', [
                'item_id' => $item->id,
                'paket_bundling' => $bundleOption,
            ]);
        }

        $this->assertSame(2, $item->fresh()->stok_items);

        $stockOut = StockOut::where('paket_bundling', 'paket_i')->firstOrFail();
        $this->actingAs($user)->get(route('stockout.show', $stockOut))
            ->assertOk()
            ->assertSee('1x Mechanic');

        foreach ([
            'paket_j' => '1x Kalender Dinding',
            'paket_k' => '1x Kalender Meja',
        ] as $bundleOption => $bundleLabel) {
            $stockOut = StockOut::where('paket_bundling', $bundleOption)->firstOrFail();
            $this->get(route('stockout.show', $stockOut))
                ->assertOk()
                ->assertSee($bundleLabel);
        }
    }

    public function test_create_form_makes_customer_contact_fields_readonly_for_retail_non_ktp(): void
    {
        [$user] = $this->createSaleContext();

        $response = $this->actingAs($user)
            ->withSession(['_old_input' => ['jenis' => 'penjualan', 'discount' => 'retail_non_ktp']])
            ->get(route('stockout.create'))
            ->assertOk();

        $content = $response->getContent();

        $this->assertSame(1, preg_match('/id="nikKtp"[^>]*readonly/', $content));
        $this->assertSame(1, preg_match('/id="nomorTelepon"[^>]*readonly/', $content));
        $this->assertSame(1, preg_match('/id="alamatCustomer"[^>]*readonly/', $content));
        $this->assertSame(1, preg_match('/id="nikKtpRequiredIndicator"[^>]*hidden/', $content));
        $this->assertSame(1, preg_match('/id="nomorTeleponRequiredIndicator"[^>]*hidden/', $content));
        $this->assertSame(1, preg_match('/id="alamatCustomerRequiredIndicator"[^>]*hidden/', $content));
        $this->assertStringContainsString('input.readOnly = isReadonlyContact;', $content);
    }

    public function test_edit_form_disables_nik_for_retail_non_ktp_sale(): void
    {
        [$user, $item] = $this->createSaleContext();
        $stockOut = StockOut::create([
            'item_id' => $item->id,
            'cabang_id' => $item->cabang_id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'jenis_pembayaran' => 'transfer',
            'nama_customer' => 'Customer Test',
            'nomor_telepon' => '081234567890',
            'alamat_customer' => 'Alamat Test',
            'harga_jual' => 100000,
            'discount' => 0,
            'total' => 100000,
            'status' => 'approved',
            'tanggal' => now()->toDateString(),
            'user_id' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($user)->get(route('stockout.edit', $stockOut))
            ->assertOk()
            ->assertSee('Retail - Non KTP')
            ->assertSee('value="120.000"', false)
            ->assertSee('class="price-input" value="120000.00"', false)
            ->assertSee('id="nikKtp" class="form-control" value="" minlength="16" maxlength="16" inputmode="numeric" pattern="[0-9]{16}" readonly', false)
            ->assertSee('id="nomorTelepon"', false)
            ->assertSee('id="alamatCustomer"', false);
    }

    public function test_edit_recalculates_sale_price_and_total_from_item_harga_jual(): void
    {
        [$user, $item] = $this->createSaleContext();
        $item->decrement('stok_items', 1);
        $stockOut = StockOut::create([
            'item_id' => $item->id,
            'cabang_id' => $item->cabang_id,
            'jumlah' => 1,
            'jenis' => 'penjualan',
            'jenis_pembayaran' => 'transfer',
            'nama_customer' => 'Customer Test',
            'nik_ktp' => null,
            'nomor_telepon' => '081234567890',
            'alamat_customer' => 'Alamat Test',
            'harga_jual' => 100000,
            'discount' => 0,
            'total' => 100000,
            'status' => 'approved',
            'tanggal' => now()->toDateString(),
            'user_id' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($user)->put(route('stockout.update', $stockOut), [
            'item_id' => [$item->id],
            'jumlah' => [2],
        ])->assertRedirect(route('stockout.index'));

        $this->assertSame(120000.0, (float) $stockOut->fresh()->harga_jual);
        $this->assertSame(240000.0, (float) $stockOut->fresh()->total);
        $this->assertSame(8, $item->fresh()->stok_items);
    }

    public function test_show_uses_database_sale_price_and_recalculates_discounted_line_total(): void
    {
        [$user, $item] = $this->createSaleContext();
        $item->update(['harga_jual' => 200000]);
        $stockOut = StockOut::create([
            'item_id' => $item->id,
            'cabang_id' => $item->cabang_id,
            'jumlah' => 2,
            'jenis' => 'penjualan',
            'jenis_pembayaran' => 'transfer',
            'nama_customer' => 'Customer Test',
            'nomor_telepon' => '081234567890',
            'alamat_customer' => 'Alamat Test',
            'harga_jual' => 189000,
            'discount' => 10,
            'total' => 340200,
            'status' => 'approved',
            'tanggal' => now()->toDateString(),
            'user_id' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('stockout.show', $stockOut));

        $response->assertOk()
            ->assertSee('<th>Harga Jual</th>', false)
            ->assertSee('Rp 200.000')
            ->assertSee('Rp 400.000')
            ->assertSee('Rp 40.000');

        $this->assertSame(1, substr_count($response->getContent(), '<th>Diskon</th>'));
        $this->assertMatchesRegularExpression('/<td>Rp 200\\.000<\/td>\s*<td>2\s*<\/td>\s*<td>Rp 400\\.000<\/td>/', $response->getContent());
        $response->assertSee('<th>PPN 11%</th>', false)
            ->assertSee('Rp 39.600')
            ->assertSee('Rp 399.600');
    }

    public function test_do_detail_calculates_line_total_summary_and_tax_from_item_sale_price(): void
    {
        [$user, $item] = $this->createSaleContext();
        $stockOut = StockOut::create([
            'item_id' => $item->id,
            'cabang_id' => $item->cabang_id,
            'jumlah' => 2,
            'jenis' => 'DO',
            'nomor_spk' => 'SPK-42',
            'harga_jual' => null,
            'total' => 200000,
            'status' => 'pending',
            'tanggal' => now()->toDateString(),
            'user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('stockout.show', $stockOut));

        $response->assertOk();

        $content = $response->getContent();
        $this->assertMatchesRegularExpression('/<td>Rp 120\\.000<\/td>\s*<td>2\s*<\/td>\s*<td>Rp 240\\.000<\/td>/', $content);
        $this->assertMatchesRegularExpression('/<td>Rp 240\\.000<\/td>\s*<td>-<\/td>\s*<td>Rp 26\\.400<\/td>\s*<td class="stockout-detail-grand-total">Rp 266\\.400<\/td>/', $content);
    }

    /** @return array{0: User, 1: Item} */
    private function createSaleContext(): array
    {
        $cabang = Cabang::create([
            'kode_cabang' => 'C01',
            'nama_cabang' => 'Cabang C01',
        ]);
        $user = User::create([
            'name' => 'Administrator',
            'username' => 'admin-'.uniqid(),
            'password' => 'password',
            'role' => 'admin_ho',
            'cabang_id' => null,
        ]);
        $item = Item::create([
            'kode_items' => 'ITEM-'.uniqid(),
            'nama_items' => 'Test Item',
            'kategori' => 'jacket',
            'harga_items' => 100000,
            'harga_jual' => 120000,
            'stok_items' => 10,
            'cabang_id' => $cabang->id,
        ]);

        return [$user, $item];
    }

    /** @return array<string, mixed> */
    private function salePayload(Item $item, string $discount): array
    {
        return [
            'item_id' => [$item->id],
            'jumlah' => [2],
            'jenis' => 'penjualan',
            'jenis_pembayaran' => 'transfer',
            'nama_customer' => 'Customer Test',
            'nomor_telepon' => '081234567890',
            'alamat_customer' => 'Alamat Test',
            'harga_jual' => [100000],
            'discount' => $discount,
            'tanggal' => now()->toDateString(),
        ];
    }

    /** @return array{0: User, 1: Cabang} */
    private function createMraContext(): array
    {
        $branch = $this->createBranch('MRA1');
        $user = User::create([
            'name' => 'MRA User',
            'username' => 'mra-'.uniqid(),
            'password' => 'password',
            'role' => 'mra',
            'cabang_id' => $branch->id,
        ]);

        return [$user, $branch];
    }

    private function createBranch(string $code): Cabang
    {
        return Cabang::create([
            'kode_cabang' => $code,
            'nama_cabang' => 'Cabang '.$code,
        ]);
    }

    private function createItemForBranch(Cabang $branch, string $code): Item
    {
        return Item::create([
            'kode_items' => $code,
            'nama_items' => 'Item '.$code,
            'kategori' => 'jacket',
            'harga_items' => 100000,
            'harga_jual' => 120000,
            'stok_items' => 10,
            'cabang_id' => $branch->id,
        ]);
    }
}
