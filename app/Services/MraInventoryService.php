<?php

namespace App\Services;

use App\Models\Item;
use App\Models\MraItemStock;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class MraInventoryService
{
    public function quantity(Item $item, ?User $owner): int
    {
        if (! $owner?->isMra()) {
            return (int) $item->stok_items;
        }

        return (int) MraItemStock::query()
            ->where('item_id', $item->id)
            ->where('user_id', $owner->id)
            ->value('quantity');
    }

    public function increase(Item $item, ?User $owner, int $quantity): void
    {
        if (! $owner?->isMra()) {
            $item->increment('stok_items', $quantity);

            return;
        }

        $stock = MraItemStock::query()->firstOrCreate(
            ['item_id' => $item->id, 'user_id' => $owner->id],
            ['quantity' => 0],
        );
        $stock->increment('quantity', $quantity);
    }

    public function decrease(Item $item, ?User $owner, int $quantity, string $field = 'jumlah'): void
    {
        if (! $owner?->isMra()) {
            if ($quantity > $item->stok_items) {
                throw ValidationException::withMessages([
                    $field => "Stok {$item->nama_items} tidak mencukupi. Stok tersedia: {$item->stok_items}.",
                ]);
            }

            $item->decrement('stok_items', $quantity);

            return;
        }

        $stock = MraItemStock::query()
            ->where('item_id', $item->id)
            ->where('user_id', $owner->id)
            ->lockForUpdate()
            ->first();

        if (! $stock || $quantity > $stock->quantity) {
            $available = $stock?->quantity ?? 0;
            throw ValidationException::withMessages([
                $field => "Stok {$item->nama_items} milik MRA tidak mencukupi. Stok tersedia: {$available}.",
            ]);
        }

        $stock->decrement('quantity', $quantity);
    }
}
