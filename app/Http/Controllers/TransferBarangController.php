<?php

namespace App\Http\Controllers;

use App\Models\Cabang;
use App\Models\Item;
use App\Models\TransferBarang;
use App\Models\TransferBarangItem;
use App\Models\User;
use App\Services\MraInventoryService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class TransferBarangController extends Controller
{
    public function __construct(private readonly MraInventoryService $inventory) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();

        if ($user->canViewAllData() || $user->role === 'adh') {
            $query = TransferBarang::with(['fromCabang', 'toCabang', 'destinationUser', 'creator', 'items.sourceItem']);

            if (! $user->canViewAllData()) {
                $query->where(function ($branchQuery) use ($user): void {
                    $branchQuery->where('from_cabang_id', $user->cabang_id)
                        ->orWhere('to_cabang_id', $user->cabang_id);
                });
            }

            if (in_array($request->input('status'), [
                TransferBarang::STATUS_DITERIMA,
                TransferBarang::STATUS_PROSES,
                TransferBarang::STATUS_BATAL,
            ], true)) {
                $query->where('status', (string) $request->input('status'));
            }
            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $query->whereHas('items.sourceItem', function ($itemQuery) use ($search): void {
                    $itemQuery->where(function ($detailsQuery) use ($search): void {
                        $detailsQuery->where('nama_items', 'like', "%{$search}%")
                            ->orWhere('kode_items', 'like', "%{$search}%");
                    });
                });
            }

            $transfers = $query->latest()->paginate(15)->withQueryString();

            return view('transfers.index', compact('transfers'));
        }

        $status = $request->query('status');
        if ($status === null && $request->query('tab') !== null) {
            $status = $request->query('tab') === 'received'
                ? TransferBarang::STATUS_DITERIMA
                : TransferBarang::STATUS_PROSES;
        }

        $query = TransferBarang::with(['fromCabang', 'creator', 'destinationUser', 'items.sourceItem'])
            ->where('to_cabang_id', $user->cabang_id)
            ->whereIn('status', [TransferBarang::STATUS_PROSES, TransferBarang::STATUS_DITERIMA]);
        if ($user->isMra()) {
            $query->where('to_user_id', $user->id);
        } elseif ($user->isStaffCabang()) {
            $query->where(function ($recipientQuery) use ($user): void {
                $recipientQuery->where('to_user_id', $user->id)
                    ->orWhereNull('to_user_id');
            });
        }

        if (in_array($status, [TransferBarang::STATUS_PROSES, TransferBarang::STATUS_DITERIMA], true)) {
            $query->where('status', $status);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($searchQuery) use ($search): void {
                if (ctype_digit($search)) {
                    $searchQuery->whereKey((int) $search);
                } elseif (preg_match('/^TRF-?0*(\d+)$/i', $search, $matches) === 1) {
                    $searchQuery->whereKey((int) $matches[1]);
                }

                $searchQuery->orWhereHas('fromCabang', function ($branchQuery) use ($search): void {
                    $branchQuery->where('nama_cabang', 'like', "%{$search}%");
                })->orWhereHas('items.sourceItem', function ($itemQuery) use ($search): void {
                    $itemQuery->where('nama_items', 'like', "%{$search}%")
                        ->orWhere('kode_items', 'like', "%{$search}%");
                });
            });
        }

        $transfers = $query->latest()->paginate(15)->withQueryString();

        return view('transfers.index', compact('transfers', 'status'));
    }

    public function show(TransferBarang $transferBarang): View
    {
        /** @var User $user */
        $user = Auth::user();
        $this->authorizeTransferAccess($user, $transferBarang);

        $transferBarang->load(['fromCabang', 'toCabang', 'creator', 'receiver', 'destinationUser', 'items.sourceItem', 'items.targetItem']);

        return view('transfers.show', ['transfer' => $transferBarang]);
    }

    public function proof(TransferBarang $transferBarang, int $proofIndex): StreamedResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $this->authorizeTransferAccess($user, $transferBarang);

        $proofPath = $transferBarang->bukti_foto[$proofIndex] ?? null;
        abort_unless(
            is_string($proofPath)
                && $proofPath === 'transfer-proofs/'.basename($proofPath),
            404
        );

        $disk = Storage::disk('private');
        if (! $disk->exists($proofPath)) {
            $disk = Storage::disk('public');
        }

        abort_unless($disk->exists($proofPath), 404);

        $contentType = match (strtolower(pathinfo($proofPath, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => abort(404),
        };

        $stream = $disk->readStream($proofPath);
        if (! is_resource($stream)) {
            throw new RuntimeException('Bukti foto transfer gagal dibuka.');
        }

        $response = response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $contentType,
            'Content-Length' => $disk->size($proofPath),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $filename = basename($proofPath);
        $response->headers->set(
            'Content-Disposition',
            $response->headers->makeDisposition('inline', $filename),
        );

        return $response;
    }

    public function edit(TransferBarang $transferBarang): View
    {
        abort_unless($transferBarang->status === TransferBarang::STATUS_PROSES, 404);

        $transferBarang->load(['items.sourceItem']);
        $cabangs = Cabang::orderBy('nama_cabang')->get();
        $items = Item::with('cabang')->orderBy('nama_items')->get();
        $recipientUsers = User::query()
            ->whereIn('role', ['staff_cabang', 'mra'])
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'cabang_id']);
        $stockAdjustments = $transferBarang->items
            ->groupBy('source_item_id')
            ->map(fn (Collection $lines): int => (int) $lines->sum('jumlah_dikirim'));
        $itemStockSummaries = $this->buildItemStockSummaries($items, $cabangs, $stockAdjustments);

        return view('transfers.edit', [
            'transfer' => $transferBarang,
            'cabangs' => $cabangs,
            'items' => $items,
            'recipientUsers' => $recipientUsers,
            'stockAdjustments' => $stockAdjustments,
            'itemStockSummaries' => $itemStockSummaries,
        ]);
    }

    public function create(): View
    {
        $cabangs = Cabang::orderBy('nama_cabang')->get();
        $items = Item::with('cabang')->orderBy('nama_items')->get();
        $recipientUsers = User::query()
            ->whereIn('role', ['staff_cabang', 'mra'])
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'cabang_id']);
        $stockAdjustments = collect();
        $itemStockSummaries = $this->buildItemStockSummaries($items, $cabangs, $stockAdjustments);

        return view('transfers.create', compact('cabangs', 'items', 'recipientUsers', 'itemStockSummaries', 'stockAdjustments'));
    }

    private function buildItemStockSummaries(Collection $items, Collection $cabangs, Collection $stockAdjustments): Collection
    {
        return $items->groupBy('kode_items')->map(function ($branchItems) use ($cabangs, $stockAdjustments): array {
            $sample = $branchItems->first();

            return [
                'code' => (string) $sample->kode_items,
                'name' => $sample->nama_items,
                'branches' => $cabangs->map(function (Cabang $cabang) use ($branchItems, $stockAdjustments): array {
                    $branchItem = $branchItems->firstWhere('cabang_id', $cabang->id);

                    return [
                        'name' => $cabang->nama_cabang,
                        'stock' => (int) ($branchItem->stok_items ?? 0) + (int) $stockAdjustments->get($branchItem->id ?? null, 0),
                    ];
                })->all(),
            ];
        })->values();
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $data = $request->validate([
            'from_cabang_id' => 'required|exists:cabangs,id',
            'to_cabang_id' => 'required|exists:cabangs,id',
            'to_user_id' => 'nullable|exists:users,id',
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'required|integer|distinct|exists:items,id',
            'items.*.jumlah_dikirim' => 'required|integer|min:1',
            'bukti_foto' => 'nullable|array|max:5',
            'bukti_foto.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);
        $recipient = $this->resolveDestinationUser(
            isset($data['to_user_id']) ? (int) $data['to_user_id'] : null,
            (int) $data['to_cabang_id'],
        );

        $proofPhotoPaths = $this->storeProofPhotos($data['bukti_foto'] ?? []);

        try {
            DB::transaction(function () use ($data, $user, $recipient, $proofPhotoPaths): void {
                $itemIds = collect($data['items'])->pluck('item_id')->sort()->values();
                $sourceItems = Item::whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                foreach ($data['items'] as $index => $row) {
                    $sourceItem = $sourceItems->get($row['item_id']);
                    if (! $sourceItem || (int) $sourceItem->cabang_id !== (int) $data['from_cabang_id']) {
                        throw ValidationException::withMessages([
                            "items.{$index}.item_id" => 'Item harus berasal dari cabang asal yang dipilih.',
                        ]);
                    }
                    if ($sourceItem->stok_items < $row['jumlah_dikirim']) {
                        throw ValidationException::withMessages([
                            "items.{$index}.jumlah_dikirim" => "Stok {$sourceItem->nama_items} tidak mencukupi. Stok tersedia: {$sourceItem->stok_items}.",
                        ]);
                    }
                    $this->authorizeDestinationItem($recipient, $sourceItem);
                }

                $transfer = TransferBarang::create([
                    'from_cabang_id' => $data['from_cabang_id'],
                    'to_cabang_id' => $data['to_cabang_id'],
                    'to_user_id' => $recipient?->id,
                    'created_by' => $user->id,
                    'status' => TransferBarang::STATUS_PROSES,
                    'sent_at' => now(),
                    'bukti_foto' => $proofPhotoPaths,
                ]);

                foreach ($data['items'] as $row) {
                    $sourceItem = $sourceItems->get($row['item_id']);
                    $sourceItem->decrement('stok_items', $row['jumlah_dikirim']);

                    $transfer->items()->create([
                        'source_item_id' => $sourceItem->id,
                        'jumlah_dikirim' => $row['jumlah_dikirim'],
                    ]);
                }
            });
        } catch (Throwable $exception) {
            $this->deleteProofPhotos($proofPhotoPaths);
            throw $exception;
        }

        return redirect()->route('transfers.index')->with('success', 'Transfer berhasil dibuat dan stok cabang asal telah dikurangi.');
    }

    public function update(Request $request, TransferBarang $transferBarang): RedirectResponse
    {
        $data = $request->validate([
            'from_cabang_id' => 'required|exists:cabangs,id',
            'to_cabang_id' => 'required|exists:cabangs,id',
            'to_user_id' => 'nullable|exists:users,id',
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'required|integer|distinct|exists:items,id',
            'items.*.jumlah_dikirim' => 'required|integer|min:1',
            'bukti_foto' => 'nullable|array|max:5',
            'bukti_foto.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120',
            'hapus_bukti_foto' => 'nullable|array',
            'hapus_bukti_foto.*' => 'nullable|string|max:255',
        ]);
        $recipient = $this->resolveDestinationUser(
            isset($data['to_user_id']) ? (int) $data['to_user_id'] : null,
            (int) $data['to_cabang_id'],
        );

        $proofPhotoPaths = $this->storeProofPhotos($data['bukti_foto'] ?? []);
        $proofPhotosToDelete = [];

        try {
            DB::transaction(function () use ($data, $transferBarang, $recipient, $proofPhotoPaths, &$proofPhotosToDelete): void {
                $transfer = TransferBarang::whereKey($transferBarang->id)->lockForUpdate()->firstOrFail();
                if ($transfer->status !== TransferBarang::STATUS_PROSES) {
                    throw ValidationException::withMessages(['transfer' => 'Hanya transfer berstatus proses yang dapat diubah.']);
                }

                $existingProofPhotos = $transfer->bukti_foto ?? [];
                $proofPhotosToDelete = array_values(array_intersect(
                    $data['hapus_bukti_foto'] ?? [],
                    $existingProofPhotos
                ));
                $remainingProofPhotos = array_values(array_diff($existingProofPhotos, $proofPhotosToDelete));
                if (count($remainingProofPhotos) + count($proofPhotoPaths) > 5) {
                    throw ValidationException::withMessages([
                        'bukti_foto' => 'Maksimal 5 foto bukti transfer dapat disimpan.',
                    ]);
                }

                $lines = TransferBarangItem::where('transfer_barang_id', $transfer->id)->get();
                $itemIds = $lines->pluck('source_item_id')
                    ->merge(collect($data['items'])->pluck('item_id'))
                    ->unique()
                    ->sort()
                    ->values();
                $lockedItems = Item::whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                foreach ($lines as $line) {
                    $lockedItems->get($line->source_item_id)->increment('stok_items', $line->jumlah_dikirim);
                }

                foreach ($data['items'] as $index => $row) {
                    $item = $lockedItems->get($row['item_id']);
                    if (! $item || (int) $item->cabang_id !== (int) $data['from_cabang_id']) {
                        throw ValidationException::withMessages([
                            "items.{$index}.item_id" => 'Item harus berasal dari cabang asal yang dipilih.',
                        ]);
                    }
                    if ($item->stok_items < $row['jumlah_dikirim']) {
                        throw ValidationException::withMessages([
                            "items.{$index}.jumlah_dikirim" => "Stok {$item->nama_items} tidak mencukupi. Stok tersedia: {$item->stok_items}.",
                        ]);
                    }
                    $this->authorizeDestinationItem($recipient, $item);
                }

                $transfer->update([
                    'from_cabang_id' => $data['from_cabang_id'],
                    'to_cabang_id' => $data['to_cabang_id'],
                    'to_user_id' => $recipient?->id,
                    'bukti_foto' => array_merge($remainingProofPhotos, $proofPhotoPaths),
                ]);
                $transfer->items()->delete();

                foreach ($data['items'] as $row) {
                    $item = $lockedItems->get($row['item_id']);
                    $item->decrement('stok_items', $row['jumlah_dikirim']);
                    $transfer->items()->create([
                        'source_item_id' => $item->id,
                        'jumlah_dikirim' => $row['jumlah_dikirim'],
                    ]);
                }
            });
        } catch (Throwable $exception) {
            $this->deleteProofPhotos($proofPhotoPaths);
            throw $exception;
        }

        $this->deleteProofPhotos($proofPhotosToDelete);

        return redirect()->route('transfers.index')->with('success', 'Transfer berhasil diperbarui.');
    }

    /** @param array<int, UploadedFile> $photos */
    private function storeProofPhotos(array $photos): array
    {
        $paths = [];
        foreach ($photos as $photo) {
            $path = $photo->store('transfer-proofs', 'private');
            if (! is_string($path)) {
                $this->deleteProofPhotos($paths);
                throw new RuntimeException('Foto bukti transfer gagal disimpan.');
            }

            $paths[] = $path;
        }

        return $paths;
    }

    /** @param array<int, string> $paths */
    private function deleteProofPhotos(array $paths): void
    {
        Storage::disk('private')->delete($paths);
        Storage::disk('public')->delete($paths);
    }

    private function authorizeTransferAccess(User $user, TransferBarang $transferBarang): void
    {
        $isDestinationBranchUser = $user->cabang_id !== null
            && (int) $transferBarang->to_cabang_id === (int) $user->cabang_id;
        $isAssignedRecipient = $transferBarang->to_user_id === null
            || (int) $transferBarang->to_user_id === (int) $user->id
            || $user->role === 'adh';

        abort_unless(
            $user->canViewAllData()
                || ($isDestinationBranchUser && $isAssignedRecipient)
                || ($user->role === 'adh' && (int) $transferBarang->from_cabang_id === (int) $user->cabang_id),
            403,
            'Anda tidak memiliki akses ke transfer cabang lain.'
        );
    }

    private function resolveDestinationUser(?int $recipientUserId, int $destinationBranchId): ?User
    {
        $hasMraAtDestination = User::query()
            ->where('role', 'mra')
            ->where('cabang_id', $destinationBranchId)
            ->exists();

        if (! $hasMraAtDestination) {
            if ($recipientUserId !== null) {
                throw ValidationException::withMessages([
                    'to_user_id' => 'User Tujuan hanya dapat dipilih jika cabang tujuan memiliki MRA.',
                ]);
            }

            return null;
        }

        if ($recipientUserId === null) {
            throw ValidationException::withMessages([
                'to_user_id' => 'Pilih User Tujuan untuk cabang yang memiliki MRA.',
            ]);
        }

        $recipient = User::findOrFail($recipientUserId);
        if (
            (int) $recipient->cabang_id !== $destinationBranchId
            || ! in_array($recipient->role, ['staff_cabang', 'mra'], true)
        ) {
            throw ValidationException::withMessages([
                'to_user_id' => 'User Tujuan harus merupakan CRC atau MRA pada cabang tujuan.',
            ]);
        }

        return $recipient;
    }

    private function authorizeDestinationItem(?User $recipient, Item $item): void
    {
        if ($recipient?->isMra() && ! in_array($item->kode_items, Item::MRA_ISSUABLE_CODES, true)) {
            throw ValidationException::withMessages([
                'items' => 'MRA hanya dapat menerima item berkode KD-TAG-26 atau KM-TAG-26.',
            ]);
        }
    }

    public function destroy(TransferBarang $transferBarang): RedirectResponse
    {
        DB::transaction(function () use ($transferBarang): void {
            $transfer = TransferBarang::whereKey($transferBarang->id)->lockForUpdate()->firstOrFail();
            if ($transfer->status === TransferBarang::STATUS_BATAL) {
                return;
            }

            $lines = TransferBarangItem::where('transfer_barang_id', $transfer->id)->get();
            $itemIds = $lines->pluck('source_item_id')
                ->merge($lines->pluck('target_item_id')->filter())
                ->unique()
                ->sort()
                ->values();
            $lockedItems = Item::whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            if ($transfer->status === TransferBarang::STATUS_DITERIMA) {
                $recipient = $transfer->to_user_id ? User::find($transfer->to_user_id) : null;
                foreach ($lines as $line) {
                    if ($line->jumlah_diterima > 0) {
                        $targetItem = $lockedItems->get($line->target_item_id);
                        if (
                            ! $targetItem
                            || $this->inventory->quantity($targetItem, $recipient) < $line->jumlah_diterima
                        ) {
                            throw ValidationException::withMessages([
                                'transfer' => 'Transfer tidak dapat dibatalkan karena stok yang diterima sudah terpakai.',
                            ]);
                        }
                    }
                }
            }

            $recipient = $transfer->to_user_id ? User::find($transfer->to_user_id) : null;
            foreach ($lines as $line) {
                $lockedItems->get($line->source_item_id)->increment('stok_items', $line->jumlah_dikirim);
                if ($transfer->status === TransferBarang::STATUS_DITERIMA && $line->jumlah_diterima > 0) {
                    $this->inventory->decrease(
                        $lockedItems->get($line->target_item_id),
                        $recipient,
                        (int) $line->jumlah_diterima,
                        'transfer',
                    );
                }
            }

            $transfer->update(['status' => TransferBarang::STATUS_BATAL]);
        });

        return redirect()->route('transfers.index')->with('success', 'Transfer dibatalkan dan stok telah disesuaikan.');
    }

    public function receive(Request $request, TransferBarang $transferBarang): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        abort_unless(
            ! $user->isAdminHo()
                && (int) $transferBarang->to_cabang_id === (int) $user->cabang_id
                && ($transferBarang->to_user_id === null || (int) $transferBarang->to_user_id === (int) $user->id),
            403,
        );

        $data = $request->validate([
            'items' => 'required|array',
            'items.*.jumlah_diterima' => 'required|integer|min:0',
            'items.*.catatan_selisih' => 'nullable|string|max:1000',
        ]);

        DB::transaction(function () use ($data, $transferBarang, $user): void {
            $transfer = TransferBarang::whereKey($transferBarang->id)->lockForUpdate()->firstOrFail();
            if ($transfer->status !== TransferBarang::STATUS_PROSES) {
                throw ValidationException::withMessages(['transfer' => 'Transfer ini sudah pernah diproses.']);
            }

            $lines = TransferBarangItem::with('sourceItem')->where('transfer_barang_id', $transfer->id)->lockForUpdate()->get();
            if (count($data['items']) !== $lines->count()) {
                throw ValidationException::withMessages(['items' => 'Detail penerimaan transfer tidak lengkap.']);
            }

            $recipient = $transfer->to_user_id ? User::findOrFail($transfer->to_user_id) : null;
            foreach ($lines as $line) {
                $receivedValue = $data['items'][$line->id]['jumlah_diterima'] ?? null;
                $note = trim($data['items'][$line->id]['catatan_selisih'] ?? '');

                if ($receivedValue === null || (int) $receivedValue > (int) $line->jumlah_dikirim) {
                    throw ValidationException::withMessages([
                        "items.{$line->id}.jumlah_diterima" => 'Qty diterima wajib diisi dan tidak boleh melebihi qty yang dikirim.',
                    ]);
                }
                $received = (int) $receivedValue;
                if ($received !== (int) $line->jumlah_dikirim && $note === '') {
                    throw ValidationException::withMessages([
                        "items.{$line->id}.catatan_selisih" => 'Catatan wajib diisi jika qty diterima berbeda dari qty yang dikirim.',
                    ]);
                }

                $sourceItem = $line->sourceItem;
                $targetItem = Item::firstOrCreate(
                    ['kode_items' => $sourceItem->kode_items, 'cabang_id' => $transfer->to_cabang_id],
                    [
                        'nama_items' => $sourceItem->nama_items,
                        'kategori' => $sourceItem->kategori,
                        'harga_items' => $sourceItem->harga_items,
                        'stok_items' => 0,
                        'harga_jual' => $sourceItem->harga_jual,
                        'foto' => $sourceItem->foto,
                    ]
                );

                if ($received > 0) {
                    $this->inventory->increase($targetItem, $recipient, $received);
                }
                $line->update([
                    'target_item_id' => $targetItem->id,
                    'jumlah_diterima' => $received,
                    'catatan_selisih' => $note ?: null,
                ]);
            }

            $transfer->update([
                'status' => TransferBarang::STATUS_DITERIMA,
                'received_by' => $user->id,
                'received_at' => now(),
            ]);
        });

        return redirect()->route('transfers.index', ['tab' => 'received'])->with(
            'success',
            $user->isMra()
                ? 'Transfer berhasil diterima dan stok MRA Anda telah diperbarui.'
                : 'Transfer berhasil diterima dan stok cabang Anda telah diperbarui.',
        );
    }
}
