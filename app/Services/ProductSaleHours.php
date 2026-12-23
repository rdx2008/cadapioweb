<?php

namespace App\Services;

use Carbon\CarbonInterface;

class ProductSaleHours
{
    public function isAvailable(object $product, object $store, ?CarbonInterface $at = null): bool
    {
        if (! $product->available) {
            return false;
        }
        $hours = $product->sale_hours ?? null;
        if ($hours === null) {
            return true;
        }
        if (! is_array(json_decode($hours, true))) {
            return false;
        }

        return app(StoreAvailability::class)->isOpen((object) ['open' => true, 'timezone' => $store->timezone, 'weekly_hours' => $hours, 'special_hours' => null], $at);
    }
}
