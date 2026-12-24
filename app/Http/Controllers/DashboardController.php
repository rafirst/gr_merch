<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\MraItemStock;
use App\Models\StockIn;
use App\Models\StockOut;
use App\Models\User;
use App\Services\MraInventoryService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    public function __construct(private readonly MraInventoryService $inventory) {}

    public function index(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();
        $canViewAllData = $user->canViewAllData();
        $isAdminHo = $user->isAdminHo();

        $itemQuery = Item::query();
        $stockInQuery = StockIn::query();
        $stockOutQuery = StockOut::query();

        if (! $canViewAllData) {
            $itemQuery->where('cabang_id', $user->cabang_id);
            $stockInQuery->where('cabang_id', $user->cabang_id);
            $stockOutQuery->where('cabang_id', $user->cabang_id);
        }

        if ($user->isMra()) {
            $itemQuery->whereIn('kode_items', Item::MRA_ISSUABLE_CODES);
            $stockInQuery->where('recipient_user_id', $user->id)
                ->whereHas('item', fn ($query) => $query->whereIn('kode_items', Item::MRA_ISSUABLE_CODES));
            $stockOutQuery->where('user_id', $user->id)
                ->whereHas('item', fn ($query) => $query->whereIn('kode_items', Item::MRA_ISSUABLE_CODES));
        }

        $totalItems = (clone $itemQuery)->count();
        $totalStok = $user->isMra()
            ? (int) MraItemStock::query()
                ->where('user_id', $user->id)
                ->whereHas('item', fn ($query) => $query
                    ->where('cabang_id', $user->cabang_id)
                    ->whereIn('kode_items', Item::MRA_ISSUABLE_CODES))
                ->sum('quantity')
            : (clone $itemQuery)->sum('stok_items');
        $pendingApproval = (clone $stockOutQuery)->where('status', 'pending')->count();

        // Grafik in vs out 6 bulan terakhir
        $bulanLabel = [];
        $dataIn = [];
        $dataOut = [];
        for ($i = 5; $i >= 0; $i--) {
            $bulan = now()->subMonths($i);
            $bulanLabel[] = $bulan->translatedFormat('M Y');

            $dataIn[] = (clone $stockInQuery)
                ->whereYear('tanggal', $bulan->year)
                ->whereMonth('tanggal', $bulan->month)
                ->sum('jumlah');

            $dataOut[] = (clone $stockOutQuery)
                ->where('status', 'approved')
                ->whereYear('tanggal', $bulan->year)
                ->whereMonth('tanggal', $bulan->month)
                ->sum('jumlah');
        }

        $topItems = (clone $itemQuery)
            ->withSum(['stockOuts as total_terjual' => function ($q) use ($user) {
                $q->where('jenis', 'penjualan')
                    ->where('status', 'approved')
                    ->when($user->isMra(), fn ($query) => $query->where('user_id', $user->id));
            }], 'jumlah')
            ->orderByDesc('total_terjual')
            ->take(5)
            ->get();

        $stockItemsQuery = Item::query()
            ->with('cabang')
            ->orderBy('nama_items')
            ->when($user->isMra(), fn ($query) => $query
                ->where('cabang_id', $user->cabang_id)
                ->whereIn('kode_items', Item::MRA_ISSUABLE_CODES));
        $stockItemRows = $stockItemsQuery->get();
        if ($user->isMra()) {
            $stockItemRows->each(function (Item $item) use ($user): void {
                $item->setAttribute('stok_items', $this->inventory->quantity($item, $user));
            });
        }
        $stockItems = $stockItemRows
            ->groupBy(fn (Item $item): string => json_encode([$item->kode_items, $item->nama_items], JSON_UNESCAPED_UNICODE))
            ->map(fn ($items): array => [
                'item' => $items->first(),
                'total_stok' => (int) $items->sum('stok_items'),
            ])
            ->values();

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $normalizedSearch = mb_strtolower($search);
            $stockItems = $stockItems->filter(function (array $stockGroup) use ($normalizedSearch): bool {
                $item = $stockGroup['item'];
                $searchableText = mb_strtolower($item->kode_items.' '.$item->nama_items);

                return str_contains($searchableText, $normalizedSearch);
            });
        }

        $stockItems = $stockItems->values();
        $perPage = 15;
        $currentPage = LengthAwarePaginator::resolveCurrentPage('stock_page');
        $stockItems = new LengthAwarePaginator(
            $stockItems->forPage($currentPage, $perPage)->values(),
            $stockItems->count(),
            $perPage,
            $currentPage,
            [
                'path' => $request->url(),
                'pageName' => 'stock_page',
                'query' => $request->query(),
            ],
        );

        return view('dashboard.index', compact(
            'totalItems', 'totalStok', 'pendingApproval',
            'bulanLabel', 'dataIn', 'dataOut', 'topItems', 'canViewAllData', 'isAdminHo', 'stockItems', 'search'
        ));
    }

    public function showStock(Item $item)
    {
        /** @var User $user */
        $user = Auth::user();

        if ($user->isMra() && (
            $item->cabang_id !== $user->cabang_id
            || ! in_array($item->kode_items, Item::MRA_ISSUABLE_CODES, true)
        )) {
            abort(403, 'MRA hanya dapat melihat stok item yang diizinkan.');
        }

        $item->load('cabang');
        $stockByCabang = Item::with('cabang')
            ->where('kode_items', $item->kode_items)
            ->where('nama_items', $item->nama_items)
            ->when($user->isMra(), fn ($query) => $query->where('cabang_id', $user->cabang_id))
            ->orderBy('cabang_id')
            ->get();
        if ($user->isMra()) {
            $stockByCabang->each(function (Item $branchItem) use ($user): void {
                $branchItem->setAttribute('stok_items', $this->inventory->quantity($branchItem, $user));
            });
        }
        $totalStock = (int) $stockByCabang->sum('stok_items');

        return view('dashboard.show', compact('item', 'stockByCabang', 'totalStock'));
    }
}
