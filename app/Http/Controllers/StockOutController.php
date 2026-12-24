<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\StockOut;
use App\Models\User;
use App\Services\MraInventoryService;
use Dompdf\Dompdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockOutController extends Controller
{
    public function __construct(private readonly MraInventoryService $inventory) {}

    public function index(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();
        $query = StockOut::with(['item', 'cabang', 'user', 'approver']);

        if (! $user->canViewAllData()) {
            $query->where('cabang_id', $user->cabang_id)
                ->where('user_id', $user->id);
        }

        if ($user->isMra()) {
            $query->whereHas('item', fn ($itemQuery) => $itemQuery->whereIn('kode_items', Item::MRA_ISSUABLE_CODES));
        }

        if ($request->filled('jenis')) {
            $query->where('jenis', $request->jenis);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($searchQuery) use ($search): void {
                $searchQuery->where('nama_customer', 'like', "%{$search}%")
                    ->orWhere('nomor_spk', 'like', "%{$search}%")
                    ->orWhere('nomor_im', 'like', "%{$search}%")
                    ->orWhereHas('item', function ($itemQuery) use ($search): void {
                        $itemQuery->where('nama_items', 'like', "%{$search}%")
                            ->orWhere('kode_items', 'like', "%{$search}%");
                    });

                $invoiceSearch = trim($search);
                if (preg_match('/^#?\d+$/', $invoiceSearch) === 1) {
                    $invoiceSearch = ltrim(ltrim($invoiceSearch, '#'), '0');
                    $invoiceSearch = $invoiceSearch === '' ? '0' : $invoiceSearch;

                    $searchQuery->orWhereRaw(
                        'CAST(CASE WHEN stock_outs.batch_id IS NULL THEN stock_outs.id ELSE (SELECT MIN(invoice_rows.id) FROM stock_outs AS invoice_rows WHERE invoice_rows.batch_id = stock_outs.batch_id) END AS CHAR) LIKE ?',
                        ["%{$invoiceSearch}%"]
                    );
                }
            });
        }

        $groupedStockOuts = $query->latest('tanggal')->get()
            ->groupBy(fn (StockOut $stockOut): string => $stockOut->batch_id ?: 'single-'.$stockOut->id)
            ->map(function ($group): StockOut {
                $stockOut = $group->first();
                $stockOut->setAttribute('item_count', $group->count());

                return $stockOut;
            })
            ->values();
        $batchIds = $groupedStockOuts
            ->pluck('batch_id')
            ->filter(fn ($batchId): bool => $batchId !== null)
            ->unique()
            ->values();
        $invoiceIdsByBatch = $batchIds->isNotEmpty()
            ? StockOut::query()
                ->whereIn('batch_id', $batchIds)
                ->selectRaw('batch_id, MIN(id) as invoice_id')
                ->groupBy('batch_id')
                ->pluck('invoice_id', 'batch_id')
            : collect();

        $groupedStockOuts->each(function (StockOut $stockOut) use ($invoiceIdsByBatch): void {
            $invoiceId = $stockOut->batch_id === null
                ? $stockOut->getKey()
                : ($invoiceIdsByBatch->get($stockOut->batch_id) ?? $stockOut->getKey());
            $stockOut->setAttribute('invoice_id', (int) $invoiceId);
        });

        $page = LengthAwarePaginator::resolveCurrentPage();
        $stockOuts = new LengthAwarePaginator(
            $groupedStockOuts->forPage($page, 15)->values(),
            $groupedStockOuts->count(),
            15,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => request()->query()]
        );

        return view('stockout.index', compact('stockOuts'));
    }

    public function create()
    {
        /** @var User $user */
        $user = Auth::user();
        $itemsQuery = Item::orderBy('nama_items');
        if (! $user->isAdminHo()) {
            $itemsQuery->where('cabang_id', $user->cabang_id);
        }
        if ($user->isMra()) {
            $itemsQuery->whereIn('kode_items', Item::MRA_ISSUABLE_CODES);
        }
        $items = $itemsQuery->get();
        $this->setAvailableStock($items, $user);

        return view('stockout.create', compact('items'));
    }

    public function show(StockOut $stockOut)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeStockOutAccess($user, $stockOut);

        if (! $user->canViewAllData() && $stockOut->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi cabang lain.');
        }

        $stockOut->load(['item', 'cabang', 'user', 'approver']);
        $stockOuts = $stockOut->batch_id
            ? StockOut::with(['item', 'cabang', 'user', 'approver'])
                ->where('batch_id', $stockOut->batch_id)
                ->when(! $user->canViewAllData(), fn ($query) => $query->where('cabang_id', $user->cabang_id))
                ->when(! $user->canViewAllData(), fn ($query) => $query->where('user_id', $user->id))
                ->get()
            : collect([$stockOut]);

        return view('stockout.show', compact('stockOut', 'stockOuts'));
    }

    public function edit(StockOut $stockOut)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeStockOutAccess($user, $stockOut);

        if (! $user->canViewAllData() && $stockOut->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi cabang lain.');
        }

        $stockOut->load(['item', 'cabang', 'user', 'approver']);
        $stockOuts = $stockOut->batch_id
            ? StockOut::with(['item', 'cabang', 'user', 'approver'])
                ->where('batch_id', $stockOut->batch_id)
                ->when(! $user->canViewAllData(), fn ($query) => $query->where('cabang_id', $user->cabang_id))
                ->when(! $user->canViewAllData(), fn ($query) => $query->where('user_id', $user->id))
                ->orderBy('id')
                ->get()
            : collect([$stockOut]);
        $this->authorizeMraBatchItems($user, $stockOuts);

        if ($stockOuts->contains(fn (StockOut $row): bool => $row->status === 'rejected')) {
            abort(403, 'Transaksi yang ditolak tidak dapat diubah.');
        }

        $itemsQuery = Item::with('cabang')->orderBy('nama_items');
        if (! $user->isAdminHo()) {
            $itemsQuery->where('cabang_id', $user->cabang_id);
        }
        if ($user->isMra()) {
            $itemsQuery->whereIn('kode_items', Item::MRA_ISSUABLE_CODES);
        }
        $items = $itemsQuery->get();
        $this->setAvailableStock($items, $user);

        return view('stockout.edit', compact('stockOut', 'stockOuts', 'items'));
    }

    public function update(Request $request, StockOut $stockOut)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeStockOutAccess($user, $stockOut);

        if (! $user->canViewAllData() && $stockOut->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi cabang lain.');
        }

        if ($stockOut->status === 'approved' && $stockOut->butuhApproval()) {
            abort(403, 'Transaksi yang sudah di-approve tidak dapat diubah. Ajukan transaksi baru agar dapat di-approve ulang.');
        }

        $data = $request->validate([
            'item_id' => 'required|array|min:1',
            'item_id.*' => 'required|exists:items,id',
            'jumlah' => 'required|array|min:1',
            'jumlah.*' => 'required|integer|min:1',
            'pic_penjualan' => 'nullable|string|max:255',
            'nomor_spk' => 'nullable|string|max:100',
            'nomor_im' => 'nullable|string|max:100',
            'jenis_pembayaran' => 'nullable|in:qris,transfer',
            'nama_customer' => 'nullable|string|max:255',
            'nik_ktp' => $stockOut->isTagMemberSale()
                ? ['required', 'string', 'regex:/^[0-9]{16}$/']
                : 'nullable|string|max:16',
            'jabatan' => $stockOut->isTagMemberSale()
                ? ['required', 'string', 'max:100']
                : 'nullable|string|max:100',
            'nomor_telepon' => 'nullable|string|max:30',
            'alamat_customer' => 'nullable|string|max:2000',
            'keterangan' => 'nullable|string|max:2000',
        ], [], [
            'jumlah' => 'jumlah',
        ]);

        $batchId = $stockOut->batch_id;
        $batchRows = $batchId
            ? StockOut::with('item')
                ->where('batch_id', $batchId)
                ->when(! $user->canViewAllData(), fn ($query) => $query->where('cabang_id', $user->cabang_id))
                ->when(! $user->canViewAllData(), fn ($query) => $query->where('user_id', $user->id))
                ->orderBy('id')
                ->get()
            : StockOut::with('item')->whereKey($stockOut->id)->get();
        $this->authorizeMraBatchItems($user, $batchRows);

        $items = Item::whereIn('id', $data['item_id'])->get()->keyBy('id');

        foreach ($data['item_id'] as $index => $itemId) {
            $item = $items->get($itemId);

            if (! $item) {
                return back()->withErrors(['item_id' => 'Item tidak ditemukan.'])->withInput();
            }

            $this->authorizeItemForStockOut($user, $item);
        }

        DB::transaction(function () use ($data, $stockOut, $batchRows, $items, $user) {
            $lockedBatchRows = StockOut::whereIn('id', $batchRows->modelKeys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($lockedBatchRows->count() !== $batchRows->count()) {
                abort(409, 'Data transaksi sudah berubah. Muat ulang halaman lalu coba kembali.');
            }

            if ($lockedBatchRows->contains(fn (StockOut $row): bool => $row->status === 'rejected')) {
                abort(403, 'Transaksi yang ditolak tidak dapat diubah.');
            }

            $firstRow = $lockedBatchRows->first();
            $isApproved = $firstRow->status === 'approved';

            if ($isApproved && $lockedBatchRows->contains(fn (StockOut $row): bool => $row->butuhApproval())) {
                abort(403, 'Transaksi yang sudah di-approve tidak dapat diubah. Ajukan transaksi baru agar dapat di-approve ulang.');
            }

            if ($lockedBatchRows->contains(fn (StockOut $row): bool => $row->status !== $firstRow->status)) {
                abort(409, 'Status transaksi dalam batch sudah berubah. Muat ulang halaman lalu coba kembali.');
            }

            $lockedItemIds = $lockedBatchRows->pluck('item_id')
                ->merge(collect($data['item_id']))
                ->unique()
                ->sort()
                ->values();
            $lockedItems = Item::whereIn('id', $lockedItemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $items = $lockedItems;

            foreach ($lockedBatchRows as $row) {
                $row->setRelation('item', $lockedItems->get($row->item_id));
            }

            if ($isApproved) {
                foreach ($lockedBatchRows as $row) {
                    if ($row->item) {
                        $this->inventory->increase($row->item, $user, $row->jumlah);
                    }
                }
            }

            $firstRow = $lockedBatchRows->first() ?? $stockOut;
            $isPenjualan = $firstRow->jenis === 'penjualan';
            $discountRate = (float) ($firstRow->discount ?? 0);
            $shared = [
                'jenis_pembayaran' => $data['jenis_pembayaran'] ?? $firstRow->jenis_pembayaran,
                'nomor_spk' => $data['nomor_spk'] ?? $firstRow->nomor_spk,
                'nomor_im' => $data['nomor_im'] ?? $firstRow->nomor_im,
                'nama_customer' => $data['nama_customer'] ?? $firstRow->nama_customer,
                'nik_ktp' => $firstRow->isRetailNonKtpSale() ? null : ($data['nik_ktp'] ?? $firstRow->nik_ktp),
                'jabatan' => $data['jabatan'] ?? $firstRow->jabatan,
                'nomor_telepon' => $data['nomor_telepon'] ?? $firstRow->nomor_telepon,
                'alamat_customer' => $data['alamat_customer'] ?? $firstRow->alamat_customer,
                'pic_penjualan' => $data['pic_penjualan'] ?? $firstRow->pic_penjualan,
                'keterangan' => $data['keterangan'] ?? $firstRow->keterangan,
            ];

            $remainingIds = [];
            $orderedRows = $lockedBatchRows->values();

            foreach ($data['item_id'] as $index => $itemId) {
                $item = $items->get($itemId);
                $quantity = (int) $data['jumlah'][$index];
                $row = $orderedRows->shift();

                if ($isApproved) {
                    $available = $this->inventory->quantity($item, $user);

                    if ($quantity > $available) {
                        throw ValidationException::withMessages([
                            'jumlah' => 'Stok '.$item->nama_items.' tidak mencukupi. Stok tersedia: '.$available,
                        ]);
                    }
                }

                $hargaJual = $isPenjualan ? (float) $item->harga_jual : null;
                $total = $isPenjualan ? $hargaJual * $quantity * (1 - ($discountRate / 100)) : null;

                if ($row) {
                    $row->update(array_merge($shared, [
                        'item_id' => $item->id,
                        'cabang_id' => $item->cabang_id,
                        'jumlah' => $quantity,
                        'harga_jual' => $hargaJual,
                        'total' => $total,
                    ]));
                    $remainingIds[] = $row->id;
                } else {
                    $created = StockOut::create(array_merge($shared, [
                        'item_id' => $item->id,
                        'cabang_id' => $item->cabang_id,
                        'jumlah' => $quantity,
                        'jenis' => $firstRow->jenis,
                        'harga_jual' => $hargaJual,
                        'discount' => $firstRow->discount,
                        'paket_bundling' => $firstRow->paket_bundling,
                        'total' => $total,
                        'batch_id' => $firstRow->batch_id,
                        'status' => $firstRow->status,
                        'tanggal' => $firstRow->tanggal,
                        'user_id' => $firstRow->user_id,
                        'approved_by' => $firstRow->approved_by,
                        'approved_at' => $firstRow->approved_at,
                    ]));
                    $remainingIds[] = $created->id;
                }

                if ($isApproved) {
                    $this->inventory->decrease($item, $user, $quantity);
                }
            }

            StockOut::whereIn('id', $lockedBatchRows->pluck('id')->diff($remainingIds))->delete();
        });

        return redirect()->route('stockout.index')->with('success', 'Transaksi berhasil diperbarui.');
    }

    public function updatePaymentProof(Request $request, StockOut $stockOut)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeStockOutAccess($user, $stockOut);

        if (! $user->canViewAllData() && $stockOut->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi cabang lain.');
        }

        if ($stockOut->status !== 'approved') {
            return redirect()->route('stockout.index')->with('error', 'Bukti pembayaran hanya untuk transaksi approved.');
        }

        $data = $request->validate([
            'kode_pembayaran' => 'required|string|max:100',
            'bukti_pembayaran' => 'nullable|file|mimes:pdf|mimetypes:application/pdf|max:5120',
            '_redirect_to' => 'nullable|in:index,edit',
        ]);

        $batchRows = $stockOut->batch_id
            ? StockOut::where('batch_id', $stockOut->batch_id)
                ->when(! $user->canViewAllData(), fn ($query) => $query->where('cabang_id', $user->cabang_id))
                ->when(! $user->canViewAllData(), fn ($query) => $query->where('user_id', $user->id))
                ->get()
            : collect([$stockOut]);

        $proofPath = $batchRows->firstWhere('bukti_pembayaran')?->bukti_pembayaran;
        $previousProofPath = $proofPath;

        if ($request->hasFile('bukti_pembayaran')) {
            $proofPath = $request->file('bukti_pembayaran')->store('stockout-payment-proof', 'private');
            if (! is_string($proofPath)) {
                throw new RuntimeException('Bukti pembayaran gagal disimpan.');
            }
        }

        StockOut::whereIn('id', $batchRows->pluck('id'))->update([
            'kode_pembayaran' => $data['kode_pembayaran'],
            'bukti_pembayaran' => $proofPath,
        ]);

        if ($previousProofPath && $previousProofPath !== $proofPath) {
            Storage::disk('private')->delete($previousProofPath);
            Storage::disk('public')->delete($previousProofPath);
        }

        $redirect = ($data['_redirect_to'] ?? 'index') === 'edit'
            ? redirect()->route('stockout.edit', $stockOut)
            : redirect()->route('stockout.index');

        return $redirect->with('success', 'Bukti pembayaran berhasil disimpan.');
    }

    public function paymentProof(StockOut $stockOut): StreamedResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $this->authorizeStockOutAccess($user, $stockOut);

        if (! $user->canViewAllData() && $stockOut->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi cabang lain.');
        }

        $proofPath = $stockOut->bukti_pembayaran;
        abort_unless(
            is_string($proofPath)
                && $proofPath === 'stockout-payment-proof/'.basename($proofPath),
            404
        );

        $disk = Storage::disk('private');
        if (! $disk->exists($proofPath)) {
            $disk = Storage::disk('public');
        }

        abort_unless($disk->exists($proofPath), 404);

        $stream = $disk->readStream($proofPath);
        if (! is_resource($stream)) {
            throw new RuntimeException('Bukti pembayaran gagal dibuka.');
        }

        $response = response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => 'application/pdf',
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

    public function invoice(StockOut $stockOut)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeStockOutAccess($user, $stockOut);

        if (! $user->canViewAllData() && $stockOut->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi cabang lain.');
        }

        $stockOut->load(['item', 'cabang', 'user', 'approver']);
        $stockOuts = $stockOut->batch_id
            ? StockOut::with(['item', 'cabang', 'user', 'approver'])
                ->where('batch_id', $stockOut->batch_id)
                ->when(! $user->canViewAllData(), fn ($query) => $query->where('cabang_id', $user->cabang_id))
                ->when(! $user->canViewAllData(), fn ($query) => $query->where('user_id', $user->id))
                ->get()
            : collect([$stockOut]);
        $invoiceId = $stockOut->invoiceId();

        return view('stockout.invoice', compact('stockOut', 'stockOuts', 'invoiceId'));
    }

    public function downloadInvoice(StockOut $stockOut): Response|JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeStockOutAccess($user, $stockOut);

        if (! $user->canViewAllData() && $stockOut->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi cabang lain.');
        }

        try {
            $stockOut->load(['item', 'cabang', 'user', 'approver']);
            $stockOuts = $stockOut->batch_id
                ? StockOut::with(['item', 'cabang', 'user', 'approver'])
                    ->where('batch_id', $stockOut->batch_id)
                    ->when(! $user->canViewAllData(), fn ($query) => $query->where('cabang_id', $user->cabang_id))
                    ->when(! $user->canViewAllData(), fn ($query) => $query->where('user_id', $user->id))
                    ->get()
                : collect([$stockOut]);
            $invoiceId = $stockOut->invoiceId();

            $pdf = new Dompdf([
                'chroot' => public_path(),
                'defaultMediaType' => 'print',
            ]);
            $pdf->loadHtml(view('stockout.invoice', [
                'stockOut' => $stockOut,
                'stockOuts' => $stockOuts,
                'invoiceId' => $invoiceId,
                'isPdf' => true,
            ])->render(), 'UTF-8');
            $pdf->setPaper('A4', 'portrait');
            $pdf->render();

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="invoice-'.str_pad((string) $invoiceId, 6, '0', STR_PAD_LEFT).'.pdf"',
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => config('app.debug')
                    ? 'Gagal membuat PDF invoice: '.$exception->getMessage()
                    : 'PDF invoice gagal dibuat. Silakan coba kembali atau hubungi administrator.',
            ], 500);
        }
    }

    public function store(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        $data = $request->validate([
            'item_id' => 'required|array|min:1',
            'item_id.*' => 'required|exists:items,id',
            'jumlah' => 'required|array|min:1',
            'jumlah.*' => 'required|integer|min:1',
            'jenis' => 'required|in:penjualan,DO,request',
            'jenis_pembayaran' => 'required_if:jenis,penjualan|nullable|in:qris,transfer',
            'nomor_spk' => 'required_if:jenis,DO|nullable|string|max:100',
            'nomor_im' => 'required_if:jenis,request|nullable|string|max:100',
            'nama_customer' => 'required_if:jenis,penjualan|nullable|string|max:255',
            'nik_ktp' => [
                Rule::requiredIf(fn (): bool => $this->butuhNikKtp($request)),
                'nullable',
                'string',
                'regex:/^[0-9]{16}$/',
            ],
            'jabatan' => [
                Rule::requiredIf(fn (): bool => $this->butuhJabatan($request)),
                'nullable',
                'string',
                'max:100',
            ],
            'nomor_telepon' => [
                Rule::requiredIf(fn (): bool => $this->butuhKontakCustomer($request)),
                'nullable',
                'regex:/^[0-9]+$/',
                'max:30',
            ],
            'alamat_customer' => [
                Rule::requiredIf(fn (): bool => $this->butuhKontakCustomer($request)),
                'nullable',
                'string',
                'max:2000',
            ],
            'pic_penjualan' => 'nullable|string|max:255',
            'discount' => 'required_if:jenis,penjualan|nullable|in:member,retail,retail_non_ktp',
            'paket_bundling' => 'required_if:jenis,DO|nullable|in:paket_a,paket_b,paket_c,paket_d,paket_e,paket_f,paket_g,paket_h,paket_i,paket_j,paket_k',
            'tanggal' => 'required|date',
            'keterangan' => 'nullable|string|max:255',
        ]);

        $items = Item::whereIn('id', $data['item_id'])->get()->keyBy('id');

        foreach ($data['item_id'] as $index => $itemId) {
            $item = $items->get($itemId);

            if (! $item) {
                throw ValidationException::withMessages([
                    'item_id' => 'Item tidak ditemukan.',
                ]);
            }

            $this->authorizeItemForStockOut($user, $item);
        }

        $isPenjualan = $data['jenis'] === 'penjualan';
        $isMemberSale = $isPenjualan && ($data['discount'] ?? null) === 'member';
        $isRetailNonKtpSale = $isPenjualan && ($data['discount'] ?? null) === 'retail_non_ktp';

        $discount = match ($data['discount'] ?? null) {
            'member' => StockOut::DISCOUNT_TAG_MEMBER,
            'retail' => StockOut::DISCOUNT_RETAIL_KTP,
            'retail_non_ktp' => StockOut::DISCOUNT_RETAIL_NON_KTP,
            default => 0,
        };
        $requiresApproval = $data['jenis'] === 'request'
            || ($isPenjualan && ($data['discount'] ?? 'retail') === 'member');
        $stockOutRows = [];

        foreach ($data['item_id'] as $index => $itemId) {
            $item = $items->get($itemId);
            $hargaJual = $isPenjualan ? (float) $item->harga_jual : null;
            $jumlah = (int) $data['jumlah'][$index];
            $total = $isPenjualan ? $hargaJual * $jumlah * (1 - ($discount / 100)) : null;

            $stockOutRows[] = compact('item', 'jumlah', 'hargaJual', 'total');
        }

        $batchId = (string) Str::uuid();

        DB::transaction(function () use ($data, $user, $requiresApproval, $discount, $isMemberSale, $isRetailNonKtpSale, $stockOutRows, $batchId) {
            $lockedItemIds = collect($stockOutRows)
                ->map(fn (array $row): int => (int) $row['item']->id)
                ->unique()
                ->sort()
                ->values();
            $lockedItems = Item::whereIn('id', $lockedItemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $quantitiesByItem = [];

            foreach ($stockOutRows as $row) {
                $itemId = (int) $row['item']->id;
                $quantitiesByItem[$itemId] = ($quantitiesByItem[$itemId] ?? 0) + (int) $row['jumlah'];
            }

            foreach ($quantitiesByItem as $itemId => $quantity) {
                $item = $lockedItems->get($itemId);

                if (! $item) {
                    throw ValidationException::withMessages([
                        'item_id' => 'Item tidak ditemukan.',
                    ]);
                }

                $availableStock = $this->inventory->quantity($item, $user);
                if ($quantity > $availableStock) {
                    throw ValidationException::withMessages([
                        'jumlah' => 'Stok '.$item->nama_items.' tidak mencukupi. Stok tersedia: '.$availableStock,
                    ]);
                }
            }

            foreach ($stockOutRows as $row) {
                $item = $lockedItems->get($row['item']->id);

                StockOut::create([
                    'item_id' => $item->id,
                    'cabang_id' => $item->cabang_id,
                    'jumlah' => $row['jumlah'],
                    'jenis' => $data['jenis'],
                    'jenis_pembayaran' => $data['jenis_pembayaran'] ?? null,
                    'nomor_spk' => $data['jenis'] === 'DO' ? ($data['nomor_spk'] ?? null) : null,
                    'nomor_im' => $data['jenis'] === 'request' ? ($data['nomor_im'] ?? null) : null,
                    'nomor_telepon' => $isRetailNonKtpSale ? null : ($data['nomor_telepon'] ?? null),
                    'nama_customer' => $data['nama_customer'] ?? null,
                    'nik_ktp' => $isRetailNonKtpSale ? null : ($data['nik_ktp'] ?? null),
                    'jabatan' => $isMemberSale ? ($data['jabatan'] ?? null) : null,
                    'alamat_customer' => $isRetailNonKtpSale ? null : ($data['alamat_customer'] ?? null),
                    'pic_penjualan' => $data['pic_penjualan'] ?? null,
                    'batch_id' => $batchId,
                    'harga_jual' => $row['hargaJual'],
                    'discount' => $discount,
                    'paket_bundling' => $data['jenis'] === 'DO' ? ($data['paket_bundling'] ?? null) : null,
                    'total' => $row['total'],
                    'status' => $requiresApproval ? 'pending' : 'approved',
                    'tanggal' => $data['tanggal'],
                    'keterangan' => $data['keterangan'] ?? null,
                    'user_id' => $user->id,
                    'approved_by' => $requiresApproval ? null : $user->id,
                    'approved_at' => $requiresApproval ? null : now(),
                ]);

                if (! $requiresApproval) {
                    $this->inventory->decrease($item, $user, $row['jumlah']);
                }
            }
        });

        $pesan = match (true) {
            $isPenjualan && $requiresApproval => 'Penjualan TAG Member berhasil diajukan dan menunggu approval Admin Pusat.',
            $isPenjualan => 'Penjualan berhasil dicatat & stok berkurang.',
            $data['jenis'] === 'DO' => 'DO berhasil dicatat & stok berkurang.',
            default => 'Permintaan barang keluar berhasil diajukan, menunggu approval Admin Pusat.',
        };

        return redirect()->route('stockout.index')->with('success', $pesan);
    }

    /**
     * NIK KTP wajib untuk penjualan Retail - KTP dan TAG Member.
     * Jenis DO/request tidak memakai data identitas customer.
     */
    private function butuhNikKtp(Request $request): bool
    {
        return $request->input('jenis') === 'penjualan'
            && in_array($request->input('discount'), ['member', 'retail'], true);
    }

    private function butuhKontakCustomer(Request $request): bool
    {
        return $request->input('jenis') === 'penjualan'
            && $request->input('discount') !== 'retail_non_ktp';
    }

    /**
     * Jabatan wajib untuk penjualan TAG Member.
     */
    private function butuhJabatan(Request $request): bool
    {
        return $request->input('jenis') === 'penjualan'
            && $request->input('discount') === 'member';
    }

    private function authorizeItemForStockOut(User $user, Item $item): void
    {
        if (! $user->canViewAllData() && $item->cabang_id !== $user->cabang_id) {
            abort(403, 'Anda tidak memiliki akses ke item cabang lain.');
        }

        if ($user->isMra() && ! in_array($item->kode_items, Item::MRA_ISSUABLE_CODES, true)) {
            throw ValidationException::withMessages([
                'item_id' => 'Role MRA hanya dapat mengeluarkan item berkode KD-TAG-26 atau KM-TAG-26.',
            ]);
        }
    }

    private function setAvailableStock(iterable $items, User $user): void
    {
        if (! $user->isMra()) {
            return;
        }

        foreach ($items as $item) {
            $item->setAttribute('stok_items', $this->inventory->quantity($item, $user));
        }
    }

    private function authorizeStockOutAccess(User $user, StockOut $stockOut): void
    {
        if (! $user->canViewAllData() && (int) $stockOut->user_id !== (int) $user->getKey()) {
            abort(403, 'Anda hanya dapat melihat transaksi yang Anda buat.');
        }

        if ($user->isMra()) {
            $stockOut->loadMissing('item');

            if (! in_array($stockOut->item?->kode_items, Item::MRA_ISSUABLE_CODES, true)) {
                abort(403, 'MRA hanya dapat melihat transaksi untuk item yang diizinkan.');
            }
        }
    }

    private function authorizeMraBatchItems(User $user, iterable $stockOuts): void
    {
        if (! $user->isMra()) {
            return;
        }

        foreach ($stockOuts as $stockOut) {
            if (! in_array($stockOut->item?->kode_items, Item::MRA_ISSUABLE_CODES, true)) {
                abort(403, 'MRA hanya dapat mengelola transaksi untuk item yang diizinkan.');
            }
        }
    }
}
