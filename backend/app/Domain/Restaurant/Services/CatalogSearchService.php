<?php

namespace App\Domain\Restaurant\Services;

use App\Models\MenuFlyer;
use App\Models\MenuItem;

class CatalogSearchService
{
    /**
     * Authoritative menu item search used across Native AI and HTTP Tool routes.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $businessId, string $query = '', ?string $category = null, int $limit = 10): array
    {
        $limit = min(max($limit, 1), 50);

        $itemsQuery = MenuItem::where('business_id', $businessId)
            ->with(['category', 'variants', 'addOns']);

        $query = trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $query));
        if (!empty($query)) {
            $words = array_filter(explode(' ', $query), fn ($w) => mb_strlen(trim($w)) >= 2);
            $itemsQuery->where(function ($q) use ($query, $words) {
                $q->where('name', 'like', "%{$query}%")
                  ->orWhere('description', 'like', "%{$query}%");
                foreach ($words as $w) {
                    $q->orWhere('name', 'like', "%{$w}%");
                }
            });
        }

        if (!empty($category)) {
            $itemsQuery->whereHas('category', function ($q) use ($category) {
                $q->where('name', 'like', "%{$category}%");
            });
        }

        return $itemsQuery->limit($limit)->get()->map(function (MenuItem $item) {
            return [
                'id' => (string) $item->id,
                'name' => (string) $item->name,
                'description' => (string) ($item->description ?? ''),
                'price' => (float) $item->price,
                'category' => $item->category?->name ?? 'General',
                'is_available' => (bool) $item->is_available,
                'variants' => $item->variants->map(fn ($v) => [
                    'id' => (string) $v->id,
                    'name' => (string) $v->name,
                    'price' => (float) ($v->price_override ?? $item->price),
                ])->values()->all(),
                'add_ons' => $item->addOns->map(fn ($a) => [
                    'id' => (string) $a->id,
                    'name' => (string) $a->name,
                    'price' => (float) $a->price,
                    'is_available' => (bool) $a->is_available,
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Compact catalog browse grouped by categories with Menu Flyer image fallback to text menu.
     *
     * @return array<string, mixed>
     */
    public function browse(string $businessId, ?string $category = null): array
    {
        $query = MenuItem::where('business_id', $businessId)
            ->where('is_available', true)
            ->with(['category', 'variants']);

        if (!empty($category)) {
            $query->whereHas('category', function ($q) use ($category) {
                $q->where('name', 'like', "%{$category}%");
            });
        }

        $items = $query->get();

        $grouped = [];
        foreach ($items->groupBy(fn ($i) => $i->category?->name ?? 'Specialties') as $catName => $catItems) {
            $grouped[] = [
                'name' => (string) $catName,
                'items' => $catItems->map(fn (MenuItem $item) => [
                    'id' => (string) $item->id,
                    'name' => (string) $item->name,
                    'price' => (float) $item->price,
                    'description' => (string) ($item->description ?? ''),
                    'is_available' => (bool) $item->is_available,
                ])->values()->all(),
            ];
        }

        // Fetch uploaded menu flyers for business
        $flyers = MenuFlyer::where('business_id', $businessId)
            ->where('status', 'ready')
            ->latest()
            ->get();

        $hasFlyers = $flyers->count() > 0;

        $flyerImages = $flyers->map(fn ($f) => [
            'id' => (string) $f->id,
            'name' => (string) $f->original_name,
            'url' => (string) $f->file_url,
            'mime_type' => (string) $f->mime_type,
            'extension' => (string) $f->extension,
            'file_size' => (int) $f->file_size,
        ])->values()->all();

        // Generate clean formatted text menu as fallback or reference
        $textMenuLines = ["📜 *Menu Catalog*\n"];
        foreach ($grouped as $cat) {
            $textMenuLines[] = "*" . $cat['name'] . "*";
            foreach ($cat['items'] as $it) {
                $priceStr = "PKR " . number_format($it['price'], 0);
                $line = "• " . $it['name'] . " - " . $priceStr;
                if (!empty($it['description'])) {
                    $line .= "\n  _" . $it['description'] . "_";
                }
                $textMenuLines[] = $line;
            }
            $textMenuLines[] = "";
        }
        $formattedTextMenu = trim(implode("\n", $textMenuLines));

        return [
            'has_flyer_images' => $hasFlyers,
            'flyer_count' => $flyers->count(),
            'flyer_images' => $flyerImages,
            'text_menu' => $formattedTextMenu,
            'total_items' => $items->count(),
            'categories' => $grouped,
            'instruction' => $hasFlyers
                ? "Uploaded flyer image(s) are available. Share the flyer image URLs with the customer so they can view the visual menu."
                : "No menu flyers uploaded. Share the text_menu directly with the customer.",
        ];
    }
}
