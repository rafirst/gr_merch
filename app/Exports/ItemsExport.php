<?php

namespace App\Exports;

use App\Models\Item;
use App\Models\User;
use App\Services\MraInventoryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class ItemsExport implements FromCollection, WithHeadings, WithMapping
{
    public function collection(): Collection
    {
        /** @var User $user */
        $user = Auth::user();
        $query = Item::with('cabang');

        if (! $user->canViewAllData()) {
            $query->where('cabang_id', $user->cabang_id);
        }

        if ($user->isMra()) {
            $query->whereIn('kode_items', Item::MRA_ISSUABLE_CODES);
        }

        $items = $query->orderBy('nama_items')->get();
        if ($user->isMra()) {
            $inventory = app(MraInventoryService::class);
            $items->each(function (Item $item) use ($inventory, $user): void {
                $item->setAttribute('stok_items', $inventory->quantity($item, $user));
            });
        }

        return $items;
    }

    public function headings(): array
    {
        return ['Kode Items', 'Nama Items', 'Kategori', 'Harga Items', 'Stok Items', 'Harga Jual', 'Cabang'];
    }

    public function map($item): array
    {
        return [
            $item->kode_items,
            $item->nama_items,
            $item->kategori,
            $item->harga_items,
            $item->stok_items,
            $item->harga_jual,
            $item->cabang->nama_cabang ?? '-',
        ];
    }
}
