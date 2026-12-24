<?php

namespace App\Http\Controllers;

use App\Models\Cabang;
use App\Models\Item;
use App\Models\StockIn;
use App\Models\StockInEditRequest;
use App\Models\User;
use App\Services\MraInventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockInController extends Controller
{
    public function __construct(private readonly MraInventoryService $inventory) {}

    public function index(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();
        $query = Item::with('cabang')
            ->whereHas('stockIns');

        if (! $user->isMra()) {
            $query->with('latestStockIn');
        }

        if (! $user->canViewAllData()) {
            $query->where('cabang_id', $user->cabang_id);
        } elseif ($request->filled('cabang_id')) {
            $query->where('cabang_id', $request->cabang_id);
        }

        if ($user->isMra()) {
            $query->whereIn('kode_items', Item::MRA_ISSUABLE_CODES);
            $query->whereHas('stockIns', fn ($stockInQuery) => $stockInQuery->where('recipient_user_id', $user->id));
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($itemQuery) use ($search): void {
                $itemQuery->where('kode_items', 'like', "%{$search}%")
                    ->orWhere('nama_items', 'like', "%{$search}%");
            });
        }

        $items = $query->orderBy('nama_items')->paginate(15)->withQueryString();
        if ($user->isMra()) {
            $latestStockIns = StockIn::query()
                ->whereIn('item_id', $items->getCollection()->modelKeys())
                ->where('recipient_user_id', $user->id)
                ->latest('tanggal')
                ->latest('id')
                ->get()
                ->unique('item_id')
                ->keyBy('item_id');
            $items->getCollection()->each(
                function (Item $item) use ($latestStockIns, $user): void {
                    $item->setRelation('latestStockIn', $latestStockIns->get($item->id));
                    $item->setAttribute('stok_items', $this->inventory->quantity($item, $user));
                },
            );
        }

        $cabangs = $user->canViewAllData()
            ? Cabang::orderBy('nama_cabang')->get()
            : collect([$user->cabang])->filter();

        return view('stockin.index', compact('items', 'cabangs'));
    }

    public function create()
    {
        /** @var User $user */
        $user = Auth::user();
        $itemsQuery = $user->isAdminHo()
            ? Item::query()
            : Item::where('cabang_id', $user->cabang_id);
        if ($user->isMra()) {
            $itemsQuery->whereIn('kode_items', Item::MRA_ISSUABLE_CODES);
        }
        $items = $itemsQuery->orderBy('nama_items')->get();
        $recipientUsers = User::query()
            ->whereIn('role', ['staff_cabang', 'mra'])
            ->when($user->isMra(), fn ($query) => $query->whereKey($user->id))
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'cabang_id']);

        return view('stockin.create', compact('items', 'recipientUsers'));
    }

    public function show(StockIn $stockIn)
    {
        $this->authorizeCabang($stockIn);
        /** @var User $user */
        $user = Auth::user();

        if ($user->isMra() && (int) $stockIn->recipient_user_id !== (int) $user->getKey()) {
            abort(403, 'MRA hanya dapat melihat transaksi barang masuk sendiri.');
        }

        $stockIn->load([
            'item.stockIns' => fn ($query) => $query
                ->with(['cabang', 'user', 'recipient'])
                ->when($user->isMra(), fn ($query) => $query->where('recipient_user_id', $user->id))
                ->latest('tanggal')
                ->latest('id'),
            'cabang',
            'user',
            'recipient',
        ]);

        return view('stockin.show', compact('stockIn'));
    }

    public function edit(StockIn $stockIn)
    {
        $this->authorizeCabang($stockIn);
        /** @var User $user */
        $user = Auth::user();
        $itemsQuery = $user->isAdminHo()
            ? Item::query()
            : Item::where('cabang_id', $user->cabang_id);
        if ($user->isMra()) {
            $itemsQuery->whereIn('kode_items', Item::MRA_ISSUABLE_CODES);
        }
        $items = $itemsQuery->orderBy('nama_items')->get();
        $recipientUsers = User::query()
            ->whereIn('role', ['staff_cabang', 'mra'])
            ->when($user->isMra(), fn ($query) => $query->whereKey($user->id))
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'cabang_id']);

        $stockIn->load(['item', 'cabang']);
        $recipient = $stockIn->recipient_user_id ? User::find($stockIn->recipient_user_id) : null;
        $currentStock = $this->inventory->quantity($stockIn->item, $recipient);

        return view('stockin.edit', compact('stockIn', 'items', 'recipientUsers', 'currentStock'));
    }

    public function store(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        $data = $request->validate([
            'item_id' => 'required|exists:items,id',
            'recipient_user_id' => 'nullable|exists:users,id',
            'jumlah' => 'required|integer|min:1',
            'tanggal' => 'required|date',
            'sumber' => 'nullable|string|max:150',
            'keterangan' => 'nullable|string|max:255',
        ]);

        $item = Item::findOrFail($data['item_id']);

        if (! $user->isAdminHo() && $item->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke item cabang lain.');
        }
        $recipient = $this->resolveRecipient($data['recipient_user_id'] ?? null, $item, $user);

        DB::transaction(function () use ($data, $item, $user, $recipient) {
            StockIn::create([
                'item_id' => $item->id,
                'cabang_id' => $item->cabang_id,
                'jumlah' => $data['jumlah'],
                'tanggal' => $data['tanggal'],
                'sumber' => $data['sumber'] ?? null,
                'keterangan' => $data['keterangan'] ?? null,
                'user_id' => $user->id,
                'recipient_user_id' => $recipient?->id,
            ]);

            $this->inventory->increase($item, $recipient, (int) $data['jumlah']);
        });

        return redirect()->route('stockin.index')->with('success', 'Barang masuk berhasil dicatat & stok bertambah.');
    }

    public function update(Request $request, StockIn $stockIn)
    {
        $this->authorizeCabang($stockIn);
        /** @var User $user */
        $user = Auth::user();

        $data = $request->validate([
            'item_id' => 'required|exists:items,id',
            'recipient_user_id' => 'nullable|exists:users,id',
            'jumlah' => 'required|integer|min:1',
            'tanggal' => 'required|date',
            'sumber' => 'nullable|string|max:150',
            'keterangan' => 'nullable|string|max:255',
        ]);

        $newItem = Item::findOrFail($data['item_id']);
        if (! $user->isAdminHo() && $newItem->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke item cabang lain.');
        }
        $recipient = $this->resolveRecipient($data['recipient_user_id'] ?? null, $newItem, $user);

        if (! $user->isAdminHo()) {
            if (StockInEditRequest::where('stock_in_id', $stockIn->id)->where('status', 'pending')->exists()) {
                return back()->with('error', 'Perubahan barang masuk ini masih menunggu approval administrator.');
            }

            StockInEditRequest::create([
                'stock_in_id' => $stockIn->id,
                'old_item_id' => $stockIn->item_id,
                'new_item_id' => $newItem->id,
                'old_recipient_user_id' => $stockIn->recipient_user_id,
                'new_recipient_user_id' => $recipient?->id,
                'old_jumlah' => $stockIn->jumlah,
                'new_jumlah' => $data['jumlah'],
                'old_tanggal' => $stockIn->tanggal,
                'new_tanggal' => $data['tanggal'],
                'old_sumber' => $stockIn->sumber,
                'new_sumber' => $data['sumber'] ?? null,
                'old_keterangan' => $stockIn->keterangan,
                'new_keterangan' => $data['keterangan'] ?? null,
                'requested_by' => $user->id,
                'status' => 'pending',
            ]);

            return redirect()->route('stockin.index')->with('success', 'Perubahan barang masuk diajukan dan menunggu approval administrator.');
        }

        DB::transaction(function () use ($data, $stockIn, $recipient) {
            $oldItem = Item::whereKey($stockIn->item_id)->lockForUpdate()->firstOrFail();
            $newItem = Item::whereKey($data['item_id'])->lockForUpdate()->firstOrFail();
            $oldRecipient = $stockIn->recipient_user_id ? User::find($stockIn->recipient_user_id) : null;

            if ($oldItem->is($newItem) && (int) $stockIn->recipient_user_id === (int) $recipient?->id) {
                $quantityDifference = (int) $data['jumlah'] - (int) $stockIn->jumlah;
                if ($quantityDifference > 0) {
                    $this->inventory->increase($oldItem, $recipient, $quantityDifference);
                } elseif ($quantityDifference < 0) {
                    $this->inventory->decrease($oldItem, $recipient, abs($quantityDifference));
                }
            } else {
                $this->inventory->decrease($oldItem, $oldRecipient, (int) $stockIn->jumlah, 'item_id');
                $this->inventory->increase($newItem, $recipient, (int) $data['jumlah']);
            }

            $stockIn->update([
                'item_id' => $newItem->id,
                'cabang_id' => $newItem->cabang_id,
                'jumlah' => $data['jumlah'],
                'tanggal' => $data['tanggal'],
                'sumber' => $data['sumber'] ?? null,
                'keterangan' => $data['keterangan'] ?? null,
                'recipient_user_id' => $recipient?->id,
            ]);
        });

        return redirect()->route('stockin.index')->with('success', 'Barang masuk berhasil diperbarui.');
    }

    public function destroy(StockIn $stockIn)
    {
        $this->authorizeCabang($stockIn);

        $deleted = DB::transaction(function () use ($stockIn): bool {
            $item = Item::whereKey($stockIn->item_id)->lockForUpdate()->firstOrFail();
            $recipient = $stockIn->recipient_user_id ? User::find($stockIn->recipient_user_id) : null;
            if ($this->inventory->quantity($item, $recipient) < $stockIn->jumlah) {
                return false;
            }

            $this->inventory->decrease($item, $recipient, (int) $stockIn->jumlah);
            $stockIn->delete();

            return true;
        });

        if (! $deleted) {
            return back()->with('error', 'Barang masuk tidak dapat dihapus karena stoknya sudah terpakai.');
        }

        return redirect()->route('stockin.index')->with('success', 'Barang masuk berhasil dihapus.');
    }

    private function authorizeCabang(StockIn $stockIn): void
    {
        /** @var User $user */
        $user = Auth::user();
        if (! $user->canViewAllData() && $stockIn->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke barang masuk cabang lain.');
        }

        if ($user->isMra()) {
            $stockIn->loadMissing('item');
            if (
                (int) $stockIn->recipient_user_id !== (int) $user->getKey()
                || ! in_array($stockIn->item?->kode_items, Item::MRA_ISSUABLE_CODES, true)
            ) {
                abort(403, 'MRA hanya dapat melihat transaksi untuk item yang diizinkan.');
            }
        }
    }

    private function resolveRecipient(?int $recipientUserId, Item $item, User $user): ?User
    {
        $hasMraAtBranch = User::query()
            ->where('role', 'mra')
            ->where('cabang_id', $item->cabang_id)
            ->exists();
        $recipient = $recipientUserId ? User::findOrFail($recipientUserId) : null;

        if ($hasMraAtBranch && ! $recipient) {
            throw ValidationException::withMessages([
                'recipient_user_id' => 'Pilih user tujuan untuk cabang yang memiliki MRA.',
            ]);
        }

        if ($recipient && (
            (int) $recipient->cabang_id !== (int) $item->cabang_id
            || ! in_array($recipient->role, ['staff_cabang', 'mra'], true)
            || ($recipient->isMra() && ! in_array($item->kode_items, Item::MRA_ISSUABLE_CODES, true))
            || ($user->isMra() && (int) $recipient->id !== (int) $user->id)
        )) {
            throw ValidationException::withMessages([
                'recipient_user_id' => 'User tujuan tidak sesuai dengan cabang atau item yang dipilih.',
            ]);
        }

        return $recipient;
    }
}
