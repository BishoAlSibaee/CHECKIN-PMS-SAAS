<?php

namespace Tests\Feature\Tenancy;

use App\Models\Building;
use App\Models\Floor;
use App\Models\Hotel;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Regression coverage for the Tenant layer added above Hotel — a user in one
 * tenant's hotel must never see, list, or modify another tenant's hotels or
 * users, even with a permission ('manage hotels'/'view users') that would
 * normally grant that access within their own tenant.
 */
class TenantIsolationTest extends TestCase
{
    use DatabaseTransactions;

    protected function connectionsToTransact(): array
    {
        return ['mysql', 'mysql2'];
    }

    private function createHotelForNewTenant(string $label): Hotel
    {
        $tenant = Tenant::create([
            'name_ar' => 'مستأجر '.$label,
            'name_en' => 'Tenant '.$label,
            'is_active' => true,
        ]);

        return Hotel::create([
            'tenant_id' => $tenant->id,
            'name_ar' => 'فندق '.$label,
            'name_en' => 'Hotel '.$label,
            'is_active' => true,
        ]);
    }

    /** @param  list<string>  $permissions */
    private function userForHotel(Hotel $hotel, array $permissions): User
    {
        $suffix = (string) random_int(10000000, 99999999);
        $user = User::create([
            'name' => 'Tenant Test '.$suffix,
            'job_number' => 'TENANT-TEST-'.$suffix,
            'email' => 'tenant-test-'.$suffix.'@test.local',
            'mobile' => '05'.$suffix,
            'active' => 1,
            'password' => bcrypt('tenant-test-password'),
        ]);

        $user->hotels()->attach($hotel->id);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($hotel->id);
        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'api');
        }
        $user->syncRoles([]);
        $user->syncPermissions($permissions);
        $registrar->forgetCachedPermissions();

        return $user;
    }

    public function test_hotels_index_only_shows_the_callers_own_tenant(): void
    {
        $hotelA = $this->createHotelForNewTenant('A'.uniqid());
        $hotelB = $this->createHotelForNewTenant('B'.uniqid());
        $userA = $this->userForHotel($hotelA, ['manage hotels']);

        $response = $this->actingAs($userA, 'api')
            ->withHeader('X-Hotel-Id', (string) $hotelA->id)
            ->getJson('/api/users/getHotels');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($hotelA->id));
        $this->assertFalse($ids->contains($hotelB->id));
    }

    public function test_cannot_update_another_tenants_hotel(): void
    {
        $hotelA = $this->createHotelForNewTenant('A'.uniqid());
        $hotelB = $this->createHotelForNewTenant('B'.uniqid());
        $userA = $this->userForHotel($hotelA, ['manage hotels']);

        $response = $this->actingAs($userA, 'api')
            ->withHeader('X-Hotel-Id', (string) $hotelA->id)
            ->postJson("/api/users/updateHotel/{$hotelB->id}", ['name_en' => 'Hijacked']);

        $response->assertStatus(404);
        $this->assertDatabaseMissing('hotels', ['id' => $hotelB->id, 'name_en' => 'Hijacked']);
    }

    public function test_assign_user_rejects_a_user_from_another_tenant(): void
    {
        $hotelA = $this->createHotelForNewTenant('A'.uniqid());
        $hotelB = $this->createHotelForNewTenant('B'.uniqid());
        $userA = $this->userForHotel($hotelA, ['manage hotels']);
        $userB = $this->userForHotel($hotelB, []);

        $response = $this->actingAs($userA, 'api')
            ->withHeader('X-Hotel-Id', (string) $hotelA->id)
            ->postJson("/api/users/hotels/{$hotelA->id}/users", ['user_id' => $userB->id]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('hotel_user', ['hotel_id' => $hotelA->id, 'user_id' => $userB->id]);
    }

    public function test_assign_user_allows_a_brand_new_user_with_no_hotel_yet(): void
    {
        $hotelA = $this->createHotelForNewTenant('A'.uniqid());
        $userA = $this->userForHotel($hotelA, ['manage hotels']);

        $suffix = (string) random_int(10000000, 99999999);
        $newUser = User::create([
            'name' => 'Brand New '.$suffix,
            'job_number' => 'NEW-USER-'.$suffix,
            'email' => 'new-user-'.$suffix.'@test.local',
            'mobile' => '05'.$suffix,
            'active' => 1,
            'password' => bcrypt('x'),
        ]);

        $response = $this->actingAs($userA, 'api')
            ->withHeader('X-Hotel-Id', (string) $hotelA->id)
            ->postJson("/api/users/hotels/{$hotelA->id}/users", ['user_id' => $newUser->id]);

        $response->assertOk();
        $this->assertDatabaseHas('hotel_user', ['hotel_id' => $hotelA->id, 'user_id' => $newUser->id]);
    }

    public function test_hotel_users_list_never_offers_another_tenants_users(): void
    {
        $hotelA = $this->createHotelForNewTenant('A'.uniqid());
        $hotelB = $this->createHotelForNewTenant('B'.uniqid());
        $userA = $this->userForHotel($hotelA, ['manage hotels']);
        $userB = $this->userForHotel($hotelB, []);

        $response = $this->actingAs($userA, 'api')
            ->withHeader('X-Hotel-Id', (string) $hotelA->id)
            ->getJson("/api/users/hotels/{$hotelA->id}/users");

        $response->assertOk();
        $availableIds = collect($response->json('data.available'))->pluck('id');
        $this->assertFalse($availableIds->contains($userB->id));
    }

    public function test_getinfousers_only_lists_the_callers_own_tenant(): void
    {
        $hotelA = $this->createHotelForNewTenant('A'.uniqid());
        $hotelB = $this->createHotelForNewTenant('B'.uniqid());
        $userA = $this->userForHotel($hotelA, ['manage users']);
        $userB = $this->userForHotel($hotelB, []);

        $response = $this->actingAs($userA, 'api')
            ->withHeader('X-Hotel-Id', (string) $hotelA->id)
            ->getJson('/api/users/getInfoUsers?per_page=500');

        $response->assertOk();
        $ids = collect($response->json('data.users'))->pluck('id');
        $this->assertTrue($ids->contains($userA->id));
        $this->assertFalse($ids->contains($userB->id));
    }

    public function test_buildings_index_only_shows_the_callers_own_hotel(): void
    {
        $hotelA = $this->createHotelForNewTenant('A'.uniqid());
        $hotelB = $this->createHotelForNewTenant('B'.uniqid());
        $userA = $this->userForHotel($hotelA, ['view buildings']);

        $buildingA = Building::create(['hotel_id' => $hotelA->id, 'name' => 'Tower A '.uniqid(), 'number' => (string) random_int(100, 999)]);
        $buildingB = Building::create(['hotel_id' => $hotelB->id, 'name' => 'Tower B '.uniqid(), 'number' => (string) random_int(100, 999)]);

        $response = $this->actingAs($userA, 'api')
            ->withHeader('X-Hotel-Id', (string) $hotelA->id)
            ->getJson('/api/users/buildings');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($buildingA->id));
        $this->assertFalse($ids->contains($buildingB->id));
    }

    public function test_cannot_update_or_delete_another_hotels_building(): void
    {
        $hotelA = $this->createHotelForNewTenant('A'.uniqid());
        $hotelB = $this->createHotelForNewTenant('B'.uniqid());
        $userA = $this->userForHotel($hotelA, ['manage buildings']);

        $buildingB = Building::create(['hotel_id' => $hotelB->id, 'name' => 'Tower B '.uniqid(), 'number' => (string) random_int(100, 999)]);

        $updateResponse = $this->actingAs($userA, 'api')
            ->withHeader('X-Hotel-Id', (string) $hotelA->id)
            ->postJson('/api/users/updateBuilding', ['id' => $buildingB->id, 'name' => 'Hijacked', 'number' => $buildingB->number]);
        $updateResponse->assertStatus(422);
        $this->assertDatabaseMissing('buildings', ['id' => $buildingB->id, 'name' => 'Hijacked']);

        $deleteResponse = $this->actingAs($userA, 'api')
            ->withHeader('X-Hotel-Id', (string) $hotelA->id)
            ->deleteJson('/api/users/building', ['id_building' => $buildingB->id]);
        $deleteResponse->assertStatus(422);
        $this->assertDatabaseHas('buildings', ['id' => $buildingB->id]);
    }

    private function createRoomForHotel(Hotel $hotel): Room
    {
        $building = Building::create(['hotel_id' => $hotel->id, 'name' => 'Tower '.uniqid(), 'number' => (string) random_int(100, 999)]);
        $floor = Floor::create(['building_id' => $building->id, 'number' => '1', 'active' => 1]);
        $roomType = RoomType::create(['name_ar' => 'نوع '.uniqid(), 'name_en' => 'Type '.uniqid(), 'active_type' => 1]);

        return Room::forceCreate([
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'number' => (string) random_int(1000, 9999),
            'room_type_id' => $roomType->id,
            'capacity' => 2,
            'roomStatus' => 1,
            'active' => 1,
        ]);
    }

    /**
     * Regression for the room board showing a different hotel's buildings/
     * rooms — RoomOccupancyService::buildBoard() queried Room with zero
     * hotel scoping (only reachable via building->hotel_id), so every
     * hotel's board quietly included every other hotel's rooms (and their
     * live reservation data) until buildBoard()/summaryCountsForDate() were
     * given a required $hotelId filter.
     */
    public function test_occupancy_board_only_shows_the_callers_own_hotel_rooms(): void
    {
        $hotelA = $this->createHotelForNewTenant('A'.uniqid());
        $hotelB = $this->createHotelForNewTenant('B'.uniqid());
        $userA = $this->userForHotel($hotelA, ['view reservations']);

        $roomA = $this->createRoomForHotel($hotelA);
        $roomB = $this->createRoomForHotel($hotelB);

        $response = $this->actingAs($userA, 'api')
            ->withHeader('X-Hotel-Id', (string) $hotelA->id)
            ->getJson('/api/users/rooms/occupancy-board?date='.now()->toDateString());

        $response->assertOk();
        $ids = collect($response->json('data.rooms'))->pluck('id');
        $this->assertTrue($ids->contains($roomA->id));
        $this->assertFalse($ids->contains($roomB->id));
    }
}
