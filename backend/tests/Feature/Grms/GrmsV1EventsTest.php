<?php

namespace Tests\Feature\Grms;

use App\Events\HotelLiveUpdated;
use App\Models\Client;
use App\Models\GrmsHotelCredential;
use App\Models\Reservation;
use App\Models\Reservation_source;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\Stay_reason;
use App\Services\Grms\GrmsCredentialService;
use App\Services\Grms\GrmsSignatureService;
use App\Services\HotelLivePublisher;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class GrmsV1EventsTest extends TestCase
{
    use \Illuminate\Foundation\Testing\DatabaseTransactions;

    protected function connectionsToTransact(): array
    {
        return ['mysql', 'mysql2'];
    }

    private function inboundCredentialForHotel(int $hotelId): array
    {
        $result = app(GrmsCredentialService::class)->generate($hotelId, GrmsHotelCredential::DIRECTION_INBOUND);

        return [$result['credential']->key_id, $result['secret']];
    }

    private function signedHeaders(string $keyId, string $secret, string $body): array
    {
        $timestamp = (string) time();
        $signature = app(GrmsSignatureService::class)->sign($timestamp, $body, $secret);

        return [
            'X-Key-Id' => $keyId,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
            'CONTENT_TYPE' => 'application/json',
        ];
    }

    private function hotelId(): int
    {
        return (int) DB::table('hotels')->orderBy('id')->value('id');
    }

    public function test_events_endpoint_rejects_an_invalid_signature(): void
    {
        $hotelId = $this->hotelId();
        [$keyId] = $this->inboundCredentialForHotel($hotelId);

        $response = $this->postJson('/api/grms/v1/events', ['events' => []], [
            'X-Key-Id' => $keyId,
            'X-Timestamp' => (string) time(),
            'X-Signature' => 'wrong',
        ]);

        $response->assertStatus(401);
    }

    public function test_events_endpoint_rejects_a_legacy_hotel(): void
    {
        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'legacy']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);
        $body = json_encode(['events' => []]);

        $response = $this->call(
            'POST',
            '/api/grms/v1/events',
            [], [], [],
            $this->transformHeadersToServerVars($this->signedHeaders($keyId, $secret, $body)),
            $body,
        );

        $response->assertStatus(409);
    }

    public function test_housekeeping_status_changed_updates_room_status(): void
    {
        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'v1']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);

        $room = Room::whereHas('building', fn ($q) => $q->where('hotel_id', $hotelId))->first();
        $this->assertNotNull($room);

        $body = json_encode(['events' => [[
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'room.housekeeping_status_changed',
            'data' => ['room' => ['code' => $room->number], 'status' => 'out_of_order'],
        ]]]);

        $response = $this->call(
            'POST',
            '/api/grms/v1/events',
            [], [], [],
            $this->transformHeadersToServerVars($this->signedHeaders($keyId, $secret, $body)),
            $body,
        );

        $response->assertStatus(202);
        $response->assertJsonPath('results.0.status', 'accepted');
        $this->assertSame(
            \App\Services\ReservationRoomStatusService::ROOM_OUT_OF_SERVICE,
            (int) Room::find($room->id)->roomStatus,
        );
    }

    /**
     * Regression: GRMS-driven room status updates only bumped the server
     * cache, never told a connected browser to refetch — so the room board
     * stayed stale until a manual refresh. Must broadcast the same way the
     * PMS's own actions already do (notifyReservationLive).
     */
    public function test_housekeeping_status_changed_broadcasts_a_live_update(): void
    {
        Event::fake([HotelLiveUpdated::class]);

        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'v1']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);
        $room = Room::whereHas('building', fn ($q) => $q->where('hotel_id', $hotelId))->first();

        $body = json_encode(['events' => [[
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'room.housekeeping_status_changed',
            'data' => ['room' => ['code' => $room->number], 'status' => 'clean'],
        ]]]);

        $this->call(
            'POST',
            '/api/grms/v1/events',
            [], [], [],
            $this->transformHeadersToServerVars($this->signedHeaders($keyId, $secret, $body)),
            $body,
        )->assertStatus(202);

        Event::assertDispatched(HotelLiveUpdated::class, function (HotelLiveUpdated $event) {
            return in_array(HotelLivePublisher::SCOPE_OCCUPANCY_BOARD, $event->scopes, true);
        });
    }

    public function test_occupancy_changed_broadcasts_a_live_update(): void
    {
        Event::fake([HotelLiveUpdated::class]);

        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'v1']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);
        $room = Room::whereHas('building', fn ($q) => $q->where('hotel_id', $hotelId))->first();

        $body = json_encode(['events' => [[
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'room.occupancy_changed',
            'data' => ['room' => ['code' => $room->number], 'occupied' => true],
        ]]]);

        $this->call(
            'POST',
            '/api/grms/v1/events',
            [], [], [],
            $this->transformHeadersToServerVars($this->signedHeaders($keyId, $secret, $body)),
            $body,
        )->assertStatus(202);

        Event::assertDispatched(HotelLiveUpdated::class, function (HotelLiveUpdated $event) {
            return in_array(HotelLivePublisher::SCOPE_OCCUPANCY_BOARD, $event->scopes, true);
        });
    }

    public function test_occupancy_changed_stores_the_sensor_reading(): void
    {
        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'v1']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);

        $room = Room::whereHas('building', fn ($q) => $q->where('hotel_id', $hotelId))->first();
        $this->assertNotNull($room);
        $this->assertNull($room->grms_occupied);

        $body = json_encode(['events' => [[
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'room.occupancy_changed',
            'data' => ['room' => ['code' => $room->number], 'occupied' => true, 'changed_at' => '2026-11-08T10:00:00+03:00'],
        ]]]);

        $response = $this->call(
            'POST',
            '/api/grms/v1/events',
            [], [], [],
            $this->transformHeadersToServerVars($this->signedHeaders($keyId, $secret, $body)),
            $body,
        );

        $response->assertStatus(202);
        $response->assertJsonPath('results.0.status', 'accepted');

        $room->refresh();
        $this->assertTrue((bool) $room->grms_occupied);
        $this->assertNotNull($room->grms_occupancy_changed_at);
    }

    public function test_occupancy_changed_with_a_non_boolean_value_is_rejected(): void
    {
        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'v1']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);
        $room = Room::whereHas('building', fn ($q) => $q->where('hotel_id', $hotelId))->first();

        $body = json_encode(['events' => [[
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'room.occupancy_changed',
            'data' => ['room' => ['code' => $room->number], 'occupied' => 'yes'],
        ]]]);

        $response = $this->call(
            'POST',
            '/api/grms/v1/events',
            [], [], [],
            $this->transformHeadersToServerVars($this->signedHeaders($keyId, $secret, $body)),
            $body,
        );

        $response->assertStatus(202);
        $response->assertJsonPath('results.0.status', 'rejected');
        $response->assertJsonPath('results.0.reason', 'invalid_value');
    }

    public function test_a_repeated_event_id_is_reported_as_duplicate(): void
    {
        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'v1']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);
        $room = Room::whereHas('building', fn ($q) => $q->where('hotel_id', $hotelId))->first();

        $eventId = (string) \Illuminate\Support\Str::uuid();
        $event = [
            'id' => $eventId,
            'type' => 'room.housekeeping_status_changed',
            'data' => ['room' => ['code' => $room->number], 'status' => 'clean'],
        ];

        foreach ([1, 2] as $attempt) {
            $body = json_encode(['events' => [$event]]);
            $response = $this->call(
                'POST',
                '/api/grms/v1/events',
                [], [], [],
                $this->transformHeadersToServerVars($this->signedHeaders($keyId, $secret, $body)),
                $body,
            );
            $response->assertStatus(202);
            $response->assertJsonPath('results.0.status', $attempt === 1 ? 'accepted' : 'duplicate');
        }
    }

    public function test_reconcile_requires_a_valid_signature(): void
    {
        $hotelId = $this->hotelId();
        [$keyId] = $this->inboundCredentialForHotel($hotelId);

        $response = $this->getJson('/api/grms/v1/reconcile?date=2026-08-15', [
            'X-Key-Id' => $keyId,
            'X-Timestamp' => (string) time(),
            'X-Signature' => 'wrong',
        ]);

        $response->assertStatus(401);
    }

    public function test_snapshot_returns_rooms_for_the_credentials_hotel(): void
    {
        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'v1']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);

        $timestamp = (string) time();
        $signature = app(GrmsSignatureService::class)->sign($timestamp, '', $secret);

        $response = $this->call(
            'GET',
            '/api/grms/v1/snapshot',
            [], [], [],
            $this->transformHeadersToServerVars([
                'X-Key-Id' => $keyId,
                'X-Timestamp' => $timestamp,
                'X-Signature' => $signature,
            ]),
        );

        $response->assertStatus(200);
        $this->assertGreaterThan(0, count($response->json('rooms')));
    }

    /**
     * Regression: GrmsSnapshotController used to build its own thin,
     * hand-rolled reservation shape that dropped `primary_guest` entirely —
     * GRMS's ReservationHandler rejected every synced reservation as
     * invalid_value because of it. It must now reuse the same
     * GrmsReservationPayload the real-time event path already uses.
     */
    public function test_snapshot_reservations_include_the_primary_guest(): void
    {
        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'v1']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);

        $room = Room::whereHas('building', fn ($q) => $q->where('hotel_id', $hotelId))->first();
        $client = Client::create([
            'first_name' => 'Guest',
            'last_name' => 'Snapshot'.$this->uniqueSuffix(),
            'international_code' => '+966',
            'mobile' => '05'.substr($this->uniqueSuffix(), -8),
            'IdType' => 'PASSPORT',
            'IdNumber' => 'TEST-'.$this->uniqueSuffix(),
            'gender' => 'MALE',
            'guest_type' => 'VISITOR',
        ]);
        $start = now()->addDay()->toDateString();
        $end = now()->addDays(3)->toDateString();

        $reservation = Reservation::query()->create([
            'client_id' => $client->id,
            'start_date' => $start,
            'expire_date' => $end,
            'nights' => Carbon::parse($start)->diffInDays(Carbon::parse($end)),
            'reservation_type' => 0,
            'reservation_status' => Reservation::STATUS_CONFIRMED,
            'stay_reason_id' => Stay_reason::first()->id,
            'reservation_source_id' => Reservation_source::first()->id,
            'rent_type' => 0,
            'price_calculation_mode' => 0,
            'base_price' => 500,
            'classification_discount' => 0,
            'discount' => 0,
            'extras' => 0,
            'penalties' => 0,
            'subtotal' => 500,
            'taxes' => 75,
            'total' => 575,
            'logedin' => Reservation::LOGEDIN_NOT_IN_HOUSE,
            'login_time' => $start,
            'user_id' => $this->apiTestUser()->id,
        ]);
        ReservationRoom::query()->create([
            'reservation_id' => $reservation->id,
            'room_id' => $room->id,
            'price' => 287.5,
        ]);

        $timestamp = (string) time();
        $signature = app(GrmsSignatureService::class)->sign($timestamp, '', $secret);

        $response = $this->call(
            'GET',
            '/api/grms/v1/snapshot',
            [], [], [],
            $this->transformHeadersToServerVars([
                'X-Key-Id' => $keyId,
                'X-Timestamp' => $timestamp,
                'X-Signature' => $signature,
            ]),
        );

        $response->assertStatus(200);
        $synced = collect($response->json('reservations'))->firstWhere('id', (string) $reservation->id);
        $this->assertNotNull($synced);
        $this->assertNotNull($synced['primary_guest'] ?? null);
        $this->assertSame((string) $client->id, $synced['primary_guest']['id']);
        $this->assertSame('+966'.$client->mobile, $synced['primary_guest']['mobile']);
    }

    public function test_reconcile_includes_room_status_only_for_today(): void
    {
        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'v1']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);

        $room = Room::whereHas('building', fn ($q) => $q->where('hotel_id', $hotelId))->first();
        $this->assertNotNull($room);
        Room::where('id', $room->id)->update(['roomStatus' => \App\Services\ReservationRoomStatusService::ROOM_PREPARATION]);

        $today = now()->toDateString();
        $timestamp = (string) time();
        $signature = app(GrmsSignatureService::class)->sign($timestamp, '', $secret);

        $response = $this->call(
            'GET',
            "/api/grms/v1/reconcile?date={$today}",
            [], [], [],
            $this->transformHeadersToServerVars([
                'X-Key-Id' => $keyId,
                'X-Timestamp' => $timestamp,
                'X-Signature' => $signature,
            ]),
        );

        $response->assertStatus(200);
        $rooms = collect($response->json('rooms'));
        $this->assertNotNull($rooms, 'rooms key must be present for today.');
        $entry = $rooms->firstWhere('code', $room->number);
        $this->assertNotNull($entry);
        $this->assertSame('dirty', $entry['status']);
    }

    public function test_reconcile_omits_room_status_for_a_past_date(): void
    {
        $hotelId = $this->hotelId();
        DB::table('hotels')->where('id', $hotelId)->update(['pms_protocol' => 'v1']);
        [$keyId, $secret] = $this->inboundCredentialForHotel($hotelId);

        $timestamp = (string) time();
        $signature = app(GrmsSignatureService::class)->sign($timestamp, '', $secret);

        $response = $this->call(
            'GET',
            '/api/grms/v1/reconcile?date=2026-01-01',
            [], [], [],
            $this->transformHeadersToServerVars([
                'X-Key-Id' => $keyId,
                'X-Timestamp' => $timestamp,
                'X-Signature' => $signature,
            ]),
        );

        $response->assertStatus(200);
        $this->assertArrayNotHasKey('rooms', $response->json());
    }
}
