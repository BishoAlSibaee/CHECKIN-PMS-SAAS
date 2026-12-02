<?php

namespace App\Http\Controllers;

use App\Services\OccupancyBoardCache;
use App\Services\RoomOccupancyService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class RoomBoardController extends Controller
{
    public function __construct(private RoomOccupancyService $occupancyService)
    {
    }

    public function occupancyBoard(Request $request)
    {
        try {
            $date = $request->filled('date')
                ? Carbon::parse($request->date)->startOfDay()
                : Carbon::today();

            $filters = array_filter([
                'building_id' => $request->input('building_id'),
                'floor_id' => $request->input('floor_id'),
                'suite_id' => $request->input('suite_id'),
                'occupancy_status' => $request->input('occupancy_status'),
                'search' => $request->input('search'),
            ], fn ($v) => $v !== null && $v !== '');

            $hotelId = (int) $request->attributes->get('currentHotelId');

            $board = OccupancyBoardCache::remember(
                $date,
                $filters,
                fn () => $this->occupancyService->buildBoard($date, $hotelId, $filters),
                $hotelId,
            );

            // GRMS is the sole source of truth for housekeeping cleanliness
            // once a hotel is linked (pms_protocol=v1) — the frontend uses
            // this to hide the local "mark ready" action rather than let
            // staff declare a room clean without GRMS's own verification.
            $board['grms_linked'] = \App\Services\Grms\GrmsProtocolGuard::allows($hotelId, 'v1');

            return \SuccessData('Room occupancy board retrieved', $board);
        } catch (\Exception $e) {
            return \Failed($e->getMessage());
        }
    }
}
