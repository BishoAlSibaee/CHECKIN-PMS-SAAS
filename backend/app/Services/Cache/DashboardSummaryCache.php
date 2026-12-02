<?php

namespace App\Services\Cache;

use Carbon\Carbon;

class DashboardSummaryCache
{
    private const TTL_SECONDS = 45;

    /**
     * @return array<string, mixed>
     */
    public static function remember(Carbon $date, callable $resolver, ?int $hotelId = null): array
    {
        $suffix = sprintf('hotel:%s:%s', $hotelId ?? 'all', $date->toDateString());

        return VersionedCache::remember(
            'dashboard_summary',
            HotelCacheVersion::board(),
            $suffix,
            self::TTL_SECONDS,
            $resolver
        );
    }
}
