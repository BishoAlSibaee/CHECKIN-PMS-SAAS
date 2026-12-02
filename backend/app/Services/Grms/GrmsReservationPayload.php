<?php

namespace App\Services\Grms;

use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\Suite;

/**
 * The contract's exact `reservation` shape (docs/pms-contract.md section 5) —
 * shared by the real-time outbox events (ReservationController) and the
 * initial bulk sync (GrmsSnapshotController) so both represent a reservation
 * identically. GrmsSnapshotController used to build its own thinner, ad-hoc
 * version of this shape that silently dropped `primary_guest` and other
 * fields — reuse this instead of a second hand-rolled mapping.
 */
class GrmsReservationPayload
{
    public static function build(Reservation $reservation): array
    {
        $payload = [
            'id' => (string) $reservation->id,
            'confirmation_code' => $reservation->confirmation_code,
            'status' => $reservation->is_no_show
                ? 'no_show'
                : GrmsContractEnums::reservationStatus((int) $reservation->reservation_status),
            'check_in_date' => $reservation->start_date,
            'check_out_date' => $reservation->expire_date,
            'primary_guest' => $reservation->client ? GrmsGuestPayload::build($reservation->client) : null,
            'rooms' => $reservation->reservationRooms
                ->filter(fn (ReservationRoom $rr) => !ReservationRoom::isCancelled((int) $rr->status))
                ->map(fn (ReservationRoom $rr) => [
                    'room' => ['code' => $rr->room?->number],
                    'room_type' => $rr->room?->roomType?->name_en,
                    'check_in_date' => $reservation->start_date,
                    'check_out_date' => $reservation->expire_date,
                    // We don't track per-room occupant counts — 1 is a safe
                    // placeholder until/unless GRMS tells us this matters.
                    'guests' => 1,
                ])
                ->values(),
        ];

        $suite = self::suiteMarker($reservation);
        if ($suite !== null) {
            $payload['suite'] = $suite;
        }

        return $payload;
    }

    /**
     * Contract section 5 "Suites": present only for a WHOLE-suite booking —
     * every active room on the reservation belongs to the same suite, and
     * every active member room of that suite is on the reservation (no
     * partial booking, no extra ordinary room mixed in). Absent otherwise,
     * even if some of the rooms happen to be suite members.
     *
     * @return array{id: string, number: string}|null
     */
    private static function suiteMarker(Reservation $reservation): ?array
    {
        $activeRooms = $reservation->reservationRooms
            ->filter(fn (ReservationRoom $rr) => !ReservationRoom::isCancelled((int) $rr->status))
            ->map(fn (ReservationRoom $rr) => $rr->room)
            ->filter();

        if ($activeRooms->isEmpty()) {
            return null;
        }

        $suiteIds = $activeRooms->map(fn ($room) => $room->suite_id)->unique();
        if ($suiteIds->count() !== 1 || $suiteIds->first() === null) {
            return null;
        }

        $suite = Suite::find($suiteIds->first());
        if ($suite === null) {
            return null;
        }

        $suiteMemberCount = Room::where('suite_id', $suite->id)->where('active', 1)->count();
        if ($suiteMemberCount !== $activeRooms->count()) {
            return null;
        }

        return ['id' => (string) $suite->id, 'number' => (string) $suite->number];
    }
}
