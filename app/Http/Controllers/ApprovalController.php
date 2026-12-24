<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\StockIn;
use App\Models\StockInEditRequest;
use App\Models\StockOut;
use App\Models\User;
use App\Services\MraInventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

// Hanya Administrator yang bisa akses (dibatasi via route middleware 'role:admin_ho')
class ApprovalController extends Controller
{
    public function __construct(private readonly MraInventoryService $inventory) {}

    public function index()
    {
        $transactionRequests = StockOut::with(['item', 'cabang', 'user'])
            ->where('status', 'pending')
            ->get()
            ->map(fn (StockOut $stockOut): array => [
                'model' => $stockOut,
                'item' => $stockOut->item->nama_items ?? '-',
                'requester' => $stockOut->user->name ?? '-',
                'type' => $stockOut->jenis === 'DO' ? 'DO' : ucfirst($stockOut->jenis),
                'detail_route' => route('approval.show.stockout', $stockOut),
                'approve_route' => route('approval.approve', $stockOut),
                'reject_route' => route('approval.reject', $stockOut),
                'item_label' => ($stockOut->jenis === 'penjualan' ? 'penjualan ' : 'request ').($stockOut->item->nama_items ?? 'transaksi ini'),
            ])
            ->toBase();
        $stockInRequests = StockInEditRequest::with(['oldItem', 'newItem', 'stockIn', 'requester'])
            ->where('status', 'pending')
            ->latest()
            ->get()
            ->map(fn (StockInEditRequest $editRequest): array => [
                'model' => $editRequest,
                'item' => $editRequest->oldItem->nama_items ?? '-',
                'requester' => $editRequest->requester->name ?? '-',
                'type' => 'Edit Stok',
                'detail_route' => route('approval.show.stockin.edit', $editRequest),
                'approve_route' => route('approval.stockin.edit.approve', $editRequest),
                'reject_route' => route('approval.stockin.edit.reject', $editRequest),
                'item_label' => 'edit stok '.($editRequest->oldItem->nama_items ?? 'barang masuk'),
            ])
            ->toBase();
        $approvalRequests = $transactionRequests
            ->merge($stockInRequests)
            ->sortByDesc(fn (array $request): int => $request['model']->created_at?->getTimestamp() ?? 0)
            ->values();

        return view('approval.index', compact('approvalRequests'));
    }

    public function showStockOut(StockOut $stockOut)
    {
        abort_unless($stockOut->status === 'pending', 404);
        $stockOut->load(['item', 'cabang', 'user']);

        return view('approval.show', [
            'approvalType' => $stockOut->jenis === 'penjualan' ? 'penjualan_member' : 'request',
            'stockOut' => $stockOut,
            'editRequest' => null,
        ]);
    }

    public function showStockInEdit(StockInEditRequest $editRequest)
    {
        abort_unless($editRequest->status === 'pending', 404);
        $editRequest->load(['oldItem', 'newItem', 'stockIn', 'requester']);

        return view('approval.show', [
            'approvalType' => 'edit_stok',
            'stockOut' => null,
            'editRequest' => $editRequest,
        ]);
    }

    public function approve(Request $request, StockOut $stockOut)
    {
        $result = DB::transaction(function () use ($stockOut, $request): array {
            $lockedStockOut = StockOut::whereKey($stockOut->id)->lockForUpdate()->firstOrFail();

            if ($lockedStockOut->status !== 'pending') {
                return ['status' => 'processed'];
            }

            $item = Item::whereKey($lockedStockOut->item_id)->lockForUpdate()->firstOrFail();
            $owner = User::find($lockedStockOut->user_id);
            $availableStock = $this->inventory->quantity($item, $owner);

            if ($lockedStockOut->jumlah > $availableStock) {
                return ['status' => 'insufficient', 'stock' => $availableStock];
            }

            $lockedStockOut->update([
                'status' => 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'catatan_approval' => $request->input('catatan_approval'),
            ]);

            $this->inventory->decrease($item, $owner, $lockedStockOut->jumlah);

            return ['status' => 'approved'];
        });

        if ($result['status'] === 'processed') {
            return redirect()->route('approval.index')->with('error', 'Transaksi ini sudah diproses sebelumnya.');
        }

        if ($result['status'] === 'insufficient') {
            return redirect()->route('approval.index')->with('error', 'Stok tidak mencukupi untuk approve transaksi ini. Stok saat ini: '.$result['stock']);
        }

        return redirect()->route('approval.index')->with('success', 'Transaksi berhasil di-approve, stok telah dipotong.');
    }

    public function reject(Request $request, StockOut $stockOut)
    {
        $processed = DB::transaction(function () use ($stockOut, $request): bool {
            $lockedStockOut = StockOut::whereKey($stockOut->id)->lockForUpdate()->firstOrFail();

            if ($lockedStockOut->status !== 'pending') {
                return true;
            }

            $lockedStockOut->update([
                'status' => 'rejected',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'catatan_approval' => $request->input('catatan_approval'),
            ]);

            return false;
        });

        if ($processed) {
            return redirect()->route('approval.index')->with('error', 'Transaksi ini sudah diproses sebelumnya.');
        }

        return redirect()->route('approval.index')->with('success', 'Transaksi berhasil ditolak.');
    }

    public function approveStockInEdit(Request $request, StockInEditRequest $editRequest)
    {
        $processed = DB::transaction(function () use ($editRequest, $request): bool {
            $lockedEditRequest = StockInEditRequest::whereKey($editRequest->id)->lockForUpdate()->firstOrFail();

            if ($lockedEditRequest->status !== 'pending') {
                return true;
            }

            $stockIn = StockIn::whereKey($lockedEditRequest->stock_in_id)->lockForUpdate()->firstOrFail();
            $lockedItems = Item::whereIn('id', [
                $lockedEditRequest->old_item_id,
                $lockedEditRequest->new_item_id,
            ])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $oldItem = $lockedItems->get($lockedEditRequest->old_item_id);
            $newItem = $lockedItems->get($lockedEditRequest->new_item_id);

            if (! $oldItem || ! $newItem) {
                abort(409, 'Item pada request edit stok sudah tidak tersedia.');
            }

            if ($stockIn->item_id !== $lockedEditRequest->old_item_id || $stockIn->jumlah !== $lockedEditRequest->old_jumlah) {
                abort(409, 'Data barang masuk sudah berubah sebelum request ini diproses.');
            }

            if ((int) $stockIn->recipient_user_id !== (int) $lockedEditRequest->old_recipient_user_id) {
                abort(409, 'User tujuan stok berubah sebelum request ini diproses.');
            }

            $oldRecipient = $stockIn->recipient_user_id ? User::find($stockIn->recipient_user_id) : null;
            $newRecipient = $lockedEditRequest->new_recipient_user_id
                ? User::find($lockedEditRequest->new_recipient_user_id)
                : null;
            $hasMraAtNewBranch = User::query()
                ->where('role', 'mra')
                ->where('cabang_id', $newItem->cabang_id)
                ->exists();

            if (
                ($hasMraAtNewBranch && ! $newRecipient)
                || ($newRecipient && (
                    (int) $newRecipient->cabang_id !== (int) $newItem->cabang_id
                    || ! in_array($newRecipient->role, ['staff_cabang', 'mra'], true)
                    || ($newRecipient->isMra() && ! in_array($newItem->kode_items, Item::MRA_ISSUABLE_CODES, true))
                ))
            ) {
                abort(409, 'User tujuan stok atau item sudah tidak valid.');
            }

            if (
                $oldItem->is($newItem)
                && (int) ($oldRecipient?->id ?? 0) === (int) ($newRecipient?->id ?? 0)
            ) {
                $quantityDifference = $lockedEditRequest->new_jumlah - $lockedEditRequest->old_jumlah;
                if (
                    $quantityDifference < 0
                    && $this->inventory->quantity($oldItem, $oldRecipient) < abs($quantityDifference)
                ) {
                    abort(409, 'Stok tidak mencukupi untuk menerapkan perubahan ini.');
                }

                if ($quantityDifference > 0) {
                    $this->inventory->increase($oldItem, $oldRecipient, $quantityDifference);
                } elseif ($quantityDifference < 0) {
                    $this->inventory->decrease($oldItem, $oldRecipient, abs($quantityDifference));
                }
            } else {
                if ($this->inventory->quantity($oldItem, $oldRecipient) < $lockedEditRequest->old_jumlah) {
                    abort(409, 'Stok item sebelumnya sudah terpakai sehingga item tidak dapat dipindahkan.');
                }

                $this->inventory->decrease($oldItem, $oldRecipient, $lockedEditRequest->old_jumlah);
                $this->inventory->increase($newItem, $newRecipient, $lockedEditRequest->new_jumlah);
            }

            $stockIn->update([
                'item_id' => $lockedEditRequest->new_item_id,
                'cabang_id' => $newItem->cabang_id,
                'recipient_user_id' => $newRecipient?->id,
                'jumlah' => $lockedEditRequest->new_jumlah,
                'tanggal' => $lockedEditRequest->new_tanggal,
                'sumber' => $lockedEditRequest->new_sumber,
                'keterangan' => $lockedEditRequest->new_keterangan,
            ]);

            $lockedEditRequest->update([
                'status' => 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'catatan_approval' => $request->input('catatan_approval'),
            ]);

            return false;
        });

        if ($processed) {
            return redirect()->route('approval.index')->with('error', 'Request edit stok ini sudah diproses sebelumnya.');
        }

        return redirect()->route('approval.index')->with('success', 'Edit barang masuk berhasil di-approve dan stok telah disesuaikan.');
    }

    public function rejectStockInEdit(Request $request, StockInEditRequest $editRequest)
    {
        $processed = DB::transaction(function () use ($editRequest, $request): bool {
            $lockedEditRequest = StockInEditRequest::whereKey($editRequest->id)->lockForUpdate()->firstOrFail();

            if ($lockedEditRequest->status !== 'pending') {
                return true;
            }

            $lockedEditRequest->update([
                'status' => 'rejected',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'catatan_approval' => $request->input('catatan_approval'),
            ]);

            return false;
        });

        if ($processed) {
            return redirect()->route('approval.index')->with('error', 'Request edit stok ini sudah diproses sebelumnya.');
        }

        return redirect()->route('approval.index')->with('success', 'Request edit barang masuk berhasil ditolak.');
    }
}
