<?php

namespace App\Exports;

use App\Models\Item;
use App\Models\StockIn;
use App\Models\StockInEditRequest;
use App\Models\StockOut;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class HistoryExport implements FromCollection, WithHeadings, WithMapping
{
    /**
     * @var array<int, array{ppn: int, total: float}>
     */
    private array $stockOutFinancialSummaries = [];

    /**
     * @var array<int, int>
     */
    private array $stockOutInvoiceIds = [];

    /**
     * @param  array{tipe?: string|null, jenis?: string|null, item?: string|null, dari?: string|null, sampai?: string|null}  $filters
     */
    public function __construct(private readonly array $filters = []) {}

    public function collection(): Collection
    {
        return match ($this->filters['tipe'] ?? null) {
            'in' => $this->stockInQuery()->latest('tanggal')->get(),
            'out' => $this->stockOutCollection(),
            'approval' => $this->approvalCollection(),
            default => $this->stockInQuery()->get()
                ->concat($this->stockOutQuery()->get())
                ->sortByDesc(fn (StockIn|StockOut $row) => $row->tanggal->getTimestamp())
                ->values(),
        };
    }

    private function stockInQuery(): Builder
    {
        $query = StockIn::with(['item', 'cabang', 'user']);

        $this->applyBranchScope($query);
        /** @var User $user */
        $user = Auth::user();
        if ($user->isMra()) {
            $query->where('recipient_user_id', $user->id)
                ->whereHas('item', fn (Builder $itemQuery) => $itemQuery
                    ->whereIn('kode_items', Item::MRA_ISSUABLE_CODES));
        }
        $this->applyItemAndDateFilters($query, 'tanggal');

        return $query;
    }

    private function stockOutCollection(): Collection
    {
        $stockOuts = $this->stockOutQuery()->latest('tanggal')->get();
        $this->prepareStockOutInvoiceIds($stockOuts);
        $this->prepareStockOutFinancialSummaries($stockOuts);

        return $stockOuts;
    }

    private function prepareStockOutInvoiceIds(Collection $stockOuts): void
    {
        $this->stockOutInvoiceIds = [];
        $batchIds = $stockOuts->pluck('batch_id')->filter()->unique()->values();
        $invoiceIdsByBatch = $batchIds->isNotEmpty()
            ? StockOut::query()
                ->whereIn('batch_id', $batchIds)
                ->selectRaw('batch_id, MIN(id) as invoice_id')
                ->groupBy('batch_id')
                ->pluck('invoice_id', 'batch_id')
            : collect();

        foreach ($stockOuts as $row) {
            $this->stockOutInvoiceIds[$row->id] = $row->batch_id === null
                ? (int) $row->id
                : (int) ($invoiceIdsByBatch[$row->batch_id] ?? $row->id);
        }
    }

    private function prepareStockOutFinancialSummaries(Collection $stockOuts): void
    {
        $this->stockOutFinancialSummaries = [];
        $saleRows = $stockOuts->filter(fn (StockOut $row): bool => $row->jenis === 'penjualan');

        if ($saleRows->isEmpty()) {
            return;
        }

        $firstSelectedRowByGroup = [];
        foreach ($saleRows as $row) {
            $groupKey = $this->stockOutGroupKey($row);
            $firstSelectedRowByGroup[$groupKey] ??= $row->id;
        }

        $batchIds = $saleRows->pluck('batch_id')->filter()->unique()->values();
        $unbatchedIds = $saleRows->filter(fn (StockOut $row): bool => $row->batch_id === null)
            ->pluck('id')
            ->all();

        $financialRows = StockOut::with('item')
            ->where(function (Builder $query) use ($batchIds, $unbatchedIds): void {
                if ($batchIds->isNotEmpty()) {
                    $query->whereIn('batch_id', $batchIds);

                    if ($unbatchedIds !== []) {
                        $query->orWhereIn('id', $unbatchedIds);
                    }

                    return;
                }

                $query->whereIn('id', $unbatchedIds);
            });
        $this->applyBranchScope($financialRows);
        $this->applyStockOutCreatorScope($financialRows);

        $groups = $financialRows->get()
            ->filter(fn (StockOut $row): bool => $row->jenis === 'penjualan')
            ->groupBy(fn (StockOut $row): string => $this->stockOutGroupKey($row));

        foreach ($groups as $groupKey => $rows) {
            $summaryRowId = $firstSelectedRowByGroup[$groupKey] ?? null;

            if ($summaryRowId === null) {
                continue;
            }

            $subtotal = $rows->sum(fn (StockOut $row): float => $this->stockOutLineSubtotal($row));
            $discountedSubtotal = $rows->sum(function (StockOut $row): float {
                if ($row->total !== null) {
                    return (float) $row->total;
                }

                return $this->stockOutLineSubtotal($row) * (1 - ((float) ($row->discount ?? 0) / 100));
            });
            $discountAmount = $subtotal - $discountedSubtotal;
            $dpp = $subtotal - $discountAmount;
            $ppnAmount = (int) round($dpp * 0.11);

            $this->stockOutFinancialSummaries[$summaryRowId] = [
                'ppn' => $ppnAmount,
                'total' => $dpp + $ppnAmount,
            ];
        }
    }

    private function stockOutGroupKey(StockOut $row): string
    {
        return $row->batch_id !== null
            ? 'batch:'.$row->batch_id
            : 'row:'.$row->id;
    }

    private function stockOutLineSubtotal(StockOut $row): float
    {
        $unitPrice = $row->harga_jual !== null
            ? (float) $row->harga_jual
            : (float) ($row->item->harga_jual ?? 0);

        return $unitPrice * (int) $row->jumlah;
    }

    private function stockOutQuery(): Builder
    {
        $query = StockOut::with(['item', 'cabang', 'user']);

        $this->applyBranchScope($query);
        $this->applyStockOutCreatorScope($query);
        /** @var User $user */
        $user = Auth::user();
        if ($user->isMra()) {
            $query->whereHas('item', fn (Builder $itemQuery) => $itemQuery
                ->whereIn('kode_items', Item::MRA_ISSUABLE_CODES));
        }
        $this->applyItemAndDateFilters($query, 'tanggal');

        if (($this->filters['tipe'] ?? null) === 'out') {
            $query->when($this->filters['jenis'] ?? null, fn (Builder $query, string $jenis) => $query->where('jenis', $jenis));
        }

        return $query;
    }

    private function approvalCollection(): Collection
    {
        $stockOutApprovals = StockOut::with(['item', 'cabang', 'user', 'approver'])
            ->whereIn('status', ['approved', 'rejected'])
            ->whereNotNull('approved_by');
        $this->applyBranchScope($stockOutApprovals);
        $this->applyStockOutCreatorScope($stockOutApprovals);
        $this->applyItemAndDateFilters($stockOutApprovals, 'approved_at');

        $stockInApprovals = StockInEditRequest::with(['oldItem.cabang', 'requester', 'approver'])
            ->whereIn('status', ['approved', 'rejected']);

        /** @var User $user */
        $user = Auth::user();
        if (! $user->canViewAllData()) {
            $stockInApprovals->whereHas('oldItem', fn (Builder $query) => $query->where('cabang_id', $user->cabang_id));
        }
        if ($user->isMra()) {
            $stockInApprovals->where('requested_by', $user->id)
                ->whereHas('oldItem', fn (Builder $query) => $query->whereIn('kode_items', Item::MRA_ISSUABLE_CODES));
        }

        if ($this->filters['item'] ?? null) {
            $stockInApprovals->whereHas('oldItem', fn (Builder $query) => $query->where('nama_items', 'like', '%'.$this->filters['item'].'%'));
        }

        $stockInApprovals
            ->when($this->filters['dari'] ?? null, fn (Builder $query, string $date) => $query->whereDate('approved_at', '>=', $date))
            ->when($this->filters['sampai'] ?? null, fn (Builder $query, string $date) => $query->whereDate('approved_at', '<=', $date));

        return $stockOutApprovals->get()
            ->concat($stockInApprovals->get())
            ->sortByDesc(fn (StockOut|StockInEditRequest $row) => ($row->approved_at ?? $row->updated_at)->getTimestamp())
            ->values();
    }

    private function applyBranchScope(Builder $query): void
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->canViewAllData()) {
            $query->where('cabang_id', $user->cabang_id);
        }

    }

    private function applyStockOutCreatorScope(Builder $query): void
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->canViewAllData()) {
            $query->where('user_id', $user->id);
        }
    }

    private function applyItemAndDateFilters(Builder $query, string $dateColumn): void
    {
        if ($this->filters['item'] ?? null) {
            $query->whereHas('item', fn (Builder $itemQuery) => $itemQuery->where('nama_items', 'like', '%'.$this->filters['item'].'%'));
        }

        $query
            ->when($this->filters['dari'] ?? null, fn (Builder $query, string $date) => $query->whereDate($dateColumn, '>=', $date))
            ->when($this->filters['sampai'] ?? null, fn (Builder $query, string $date) => $query->whereDate($dateColumn, '<=', $date));
    }

    public function headings(): array
    {
        return match ($this->filters['tipe'] ?? null) {
            'in' => ['Tanggal', 'Item', 'Cabang', 'Jumlah', 'Oleh'],
            'out' => ['Tanggal', 'No.Invoice', 'Cabang', 'Item', 'Jumlah', 'Jenis', 'Referensi', 'NIK', 'Alamat', 'Subtotal', 'Diskon', 'PPN', 'Total', 'Status', 'Pembayaran'],
            'approval' => ['Tanggal', 'Item', 'Jumlah', 'User Pengaju', 'Tipe', 'Status', 'Approved By', 'Catatan'],
            default => $this->summaryHeadings(),
        };
    }

    /**
     * @return array<int, string>
     */
    private function summaryHeadings(): array
    {
        return ['Tanggal', 'Tipe Transaksi', 'Kode Items', 'Nama Items', 'Cabang', 'Jumlah', 'Sumber', 'Jenis', 'Status', 'Harga Jual', 'Total', 'Diinput Oleh'];
    }

    /**
     * @return array<int, mixed>
     */
    public function map(mixed $row): array
    {
        if (($this->filters['tipe'] ?? null) === 'approval') {
            if ($row instanceof StockInEditRequest) {
                return [
                    ($row->approved_at ?? $row->updated_at)->format('Y-m-d'),
                    $row->oldItem->nama_items ?? '-',
                    $row->old_jumlah.' -> '.$row->new_jumlah,
                    $row->requester->name ?? '-',
                    'Edit Stok',
                    ucfirst($row->status),
                    $row->approver->name ?? '-',
                    $row->catatan_approval ?: $row->new_keterangan ?: '-',
                ];
            }

            return [
                ($row->approved_at ?? $row->updated_at)->format('Y-m-d'),
                $row->item->nama_items ?? '-',
                $row->jumlah,
                $row->user->name ?? '-',
                'Approval Transaksi',
                ucfirst($row->status),
                $row->approver->name ?? '-',
                $row->catatan_approval ?: $row->keterangan ?: '-',
            ];
        }

        if (($this->filters['tipe'] ?? null) === 'in') {
            return [
                $row->tanggal->format('Y-m-d'),
                $row->item->nama_items ?? '-',
                $row->cabang->nama_cabang ?? '-',
                $row->jumlah,
                $row->user->name ?? '-',
            ];
        }

        if (($this->filters['tipe'] ?? null) === 'out') {
            $financialSummary = $this->stockOutFinancialSummaries[$row->id] ?? null;
            $isSale = $row->jenis === 'penjualan';
            $lineSubtotal = $isSale ? $this->stockOutLineSubtotal($row) : null;
            $lineDiscount = $lineSubtotal !== null
                ? $lineSubtotal * ((float) ($row->discount ?? 0) / 100)
                : null;

            return [
                $row->tanggal->format('Y-m-d'),
                str_pad((string) ($this->stockOutInvoiceIds[$row->id] ?? $row->invoiceId()), 6, '0', STR_PAD_LEFT),
                $row->cabang->nama_cabang ?? '-',
                $row->item->nama_items ?? '-',
                $row->jumlah,
                ucfirst($row->jenis),
                match ($row->jenis) {
                    'penjualan' => $row->nama_customer ?: '-',
                    'DO' => $row->nomor_spk ?: '-',
                    'request' => $row->nomor_im ?: '-',
                    default => '-',
                },
                $isSale ? ($row->nik_ktp ?: '-') : '-',
                $isSale ? ($row->alamat_customer ?: '-') : '-',
                $lineSubtotal !== null ? $this->formatCurrency($lineSubtotal) : '-',
                $lineDiscount !== null ? $this->formatCurrency($lineDiscount) : '-',
                $financialSummary !== null ? $this->formatCurrency($financialSummary['ppn']) : '-',
                $financialSummary !== null ? $this->formatCurrency($financialSummary['total']) : '-',
                ucfirst($row->status),
                $row->jenis_pembayaran ? ucfirst($row->jenis_pembayaran) : '-',
            ];
        }

        $isStockIn = $row instanceof StockIn;

        return [
            $row->tanggal->format('Y-m-d'),
            $isStockIn ? 'Barang Masuk' : 'Barang Keluar',
            $row->item->kode_items ?? '-',
            $row->item->nama_items ?? '-',
            $row->cabang->nama_cabang ?? '-',
            $row->jumlah,
            $isStockIn ? ($row->sumber ?: '-') : '-',
            $isStockIn ? '-' : ucfirst($row->jenis),
            $isStockIn ? '-' : ucfirst($row->status),
            $isStockIn ? '-' : $row->harga_jual,
            $isStockIn ? '-' : $row->total,
            $row->user->name ?? '-',
        ];
    }

    private function formatCurrency(float|int $amount): string
    {
        return 'Rp '.number_format($amount, 0, ',', '.');
    }
}
