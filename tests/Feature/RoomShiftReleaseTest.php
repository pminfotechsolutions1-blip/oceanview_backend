<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomMaster;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Guest shifted 405 -> 402 today: once the issue is cleared and the room made AVAILABLE, 405 must be free
 * for a new check-in, while the shifted guest stays checked in to 402.
 */
class RoomShiftReleaseTest extends TestCase
{
    private Room $r405;
    private Room $r402;
    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('sqlite', config('database.default'));

        // The full migrations are written for MySQL: simple tables from each model's own fields
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\' . basename($file, '.php');
            $model = new $class;
            $table = $model->getTable();
            if (Schema::hasTable($table)) {
                continue;
            }
            $cols = array_diff(array_unique($model->getFillable()), ['id', 'created_at', 'updated_at']);
            Schema::create($table, function ($t) use ($cols) {
                $t->id();
                foreach ($cols as $c) {
                    str_ends_with($c, '_id') && $c !== 'booking_id' ? $t->integer($c)->nullable() : $t->string($c)->nullable();
                }
                $t->timestamps();
            });
            // MySQL DATE columns keep only the day; sqlite would keep "Y-m-d 00:00:00"
            foreach (array_filter($cols, fn ($c) => $c === 'date' || str_ends_with($c, '_date')) as $c) {
                foreach (['INSERT', 'UPDATE'] as $event) {
                    DB::statement("CREATE TRIGGER {$table}_{$c}_{$event} AFTER {$event} ON {$table} WHEN length(NEW.\"{$c}\") > 10
                        BEGIN UPDATE {$table} SET \"{$c}\" = substr(NEW.\"{$c}\", 1, 10) WHERE id = NEW.id; END");
                }
            }
        }

        Sanctum::actingAs(new User(['name' => 'Tester', 'role' => 'admin']));
        $this->r405 = Room::create(['room_number' => '405']);
        $this->r402 = Room::create(['room_number' => '402']);
    }

    private function day(int $n): string
    {
        return date('Y-m-d', strtotime("$n days"));
    }

    /** Guest in 405 since yesterday; shifted to 402 today just after midnight */
    private function shiftGuest(int $outInDays): void
    {
        $stay = ['room_id' => $this->r405->id, 'room_number' => '405', 'room_type' => 'MULTIPLE DAY', 'booking_type' => 'AC',
            'check_in_date' => $this->day(-1), 'check_out_date' => $this->day($outInDays), 'check_out_time' => '23:59:00', 'status' => 'Checked-In'];
        $this->res = Reservation::create($stay + ['guest_name' => 'OLD GUEST']);
        CheckIn::create($stay + ['reservation_id' => $this->res->id, 'check_in_guest_name' => 'OLD GUEST']);
        for ($d = -1; $d <= $outInDays; $d++) {
            RoomMaster::create(['room_id' => $this->r405->id, 'room_number' => '405', 'status' => 'CHECK IN AC', 'date' => $this->day($d),
                'start_time' => '00:00:00', 'end_time' => $d === $outInDays ? '23:59:00' : '23:59:59',
                'guest_name' => 'OLD GUEST', 'reservation_id' => $this->res->id]);
        }
        $this->postJson('/api/room-masters/shift', ['reservation_id' => $this->res->id, 'old_room_number' => '405', 'new_room_number' => '402',
            'shift_date' => $this->day(0), 'shift_time' => '00:00:01'])->assertOk();
    }

    private function clearIssueAndMakeAvailable(): void
    {
        $this->putJson('/api/maintenances/' . Maintenance::firstOrFail()->id, ['status' => 'COMPLETED'])->assertOk();
        $this->postJson('/api/room-masters', ['room_id' => $this->r405->id, 'room_number' => '405', 'status' => 'AVAILABLE', 'date' => 'all'])->assertCreated();
    }

    private function freeRooms(): array
    {
        return array_column($this->getJson('/api/room-masters/available-rooms')->assertOk()->json(), 'room_number');
    }

    private function checkInNewGuest()
    {
        return $this->postJson('/api/check-ins', ['room_id' => $this->r405->id, 'room_number' => '405', 'check_in_guest_name' => 'NEW GUEST',
            'guest_phone_no' => '9000000001', 'check_in_date' => $this->day(0), 'check_in_time' => '00:00:00', 'check_out_date' => $this->day(1),
            'check_out_time' => '11:00:00', 'no_of_nights' => 1, 'no_of_guests' => 1, 'booking_type' => 'AC', 'room_type' => 'MULTIPLE DAY',
            'tariff' => 1000, 'gst' => 0, 'total_gross' => 1000, 'advance_amt' => 0, 'balance_amt' => 1000, 'company_name' => 'WALKIN']);
    }

    public function test_old_room_stays_closed_until_the_issue_is_cleared(): void
    {
        $this->shiftGuest(1);
        $this->assertSame('ROOM SHIFT', RoomMaster::resolveStatus($this->r405->id, $this->day(0))->status);
        $this->assertNotContains('405', $this->freeRooms());
        $this->checkInNewGuest()->assertStatus(422);
    }

    public function test_old_room_is_not_ready_once_the_issue_is_cleared(): void
    {
        $this->shiftGuest(1);
        $this->putJson('/api/maintenances/' . Maintenance::firstOrFail()->id, ['status' => 'CLEARED'])->assertOk();

        $room = collect($this->getJson('/api/room-masters/calendar?date=' . $this->day(0))->assertOk()->json('data'))->firstWhere('room_number', '405');
        $this->assertSame('NOT READY', $room['calendar'][0]['status']);
    }

    public function test_cleared_room_is_not_ready_even_if_its_block_was_removed(): void
    {
        $this->shiftGuest(1);
        RoomMaster::where('room_id', $this->r405->id)->whereNull('reservation_id')->delete();
        $url = '/api/maintenances/' . Maintenance::firstOrFail()->id;
        $this->putJson($url, ['status' => 'CLEARED'])->assertOk();
        $this->assertSame('NOT READY', RoomMaster::resolveStatus($this->r405->id, $this->day(0))->status);

        // made AVAILABLE, then the cleared record saved again: stays AVAILABLE
        $this->postJson('/api/room-masters', ['room_id' => $this->r405->id, 'room_number' => '405', 'status' => 'AVAILABLE', 'date' => 'all'])->assertCreated();
        $this->putJson($url, ['status' => 'CLEARED'])->assertOk();
        $this->assertSame('AVAILABLE', RoomMaster::resolveStatus($this->r405->id, $this->day(0))->status);
    }

    public function test_old_room_is_free_after_the_issue_is_cleared(): void
    {
        $this->shiftGuest(1);
        $this->clearIssueAndMakeAvailable();
        $this->assertSame('AVAILABLE', RoomMaster::resolveStatus($this->r405->id, $this->day(0))->status);
        $this->assertContains('405', $this->freeRooms());
        $this->assertNotContains('402', $this->freeRooms());
    }

    public function test_new_guest_can_check_in_and_shifted_guest_is_not_moved(): void
    {
        $this->shiftGuest(1);
        Room::create(['room_number' => '406']); // a free room the old code could move the shifted guest to
        $this->clearIssueAndMakeAvailable();
        $this->checkInNewGuest()->assertSuccessful();

        $this->assertSame('402', $this->res->fresh()->room_number);
        $this->assertSame('402', CheckIn::where('check_in_guest_name', 'OLD GUEST')->value('room_number'));
        $this->assertSame('405', CheckIn::where('check_in_guest_name', 'NEW GUEST')->value('room_number'));
        $this->assertFalse(RoomMaster::where('room_number', '406')->where('reservation_id', $this->res->id)->exists());
        $this->assertNotContains('405', $this->freeRooms());
    }

    public function test_guest_shifted_back_still_holds_the_room(): void
    {
        $this->shiftGuest(1);
        $this->clearIssueAndMakeAvailable();
        $this->postJson('/api/room-masters/shift', ['reservation_id' => $this->res->id, 'old_room_number' => '402', 'new_room_number' => '405',
            'shift_date' => $this->day(0), 'shift_time' => '00:00:02'])->assertOk();
        $this->assertStringContainsString('CHECK IN', RoomMaster::resolveStatus($this->r405->id, $this->day(0))->status);
        $this->assertFalse(RoomMaster::guestShiftedOut($this->r405->id, $this->res->id));
        $this->assertTrue(RoomMaster::guestShiftedOut($this->r402->id, $this->res->id));
        $this->checkInNewGuest()->assertStatus(422);
    }

    public function test_new_maintenance_closes_the_old_room_again(): void
    {
        $this->shiftGuest(1);
        $this->clearIssueAndMakeAvailable();
        $this->postJson('/api/maintenances', ['room_id' => $this->r405->id, 'room_number' => '405', 'department_name' => 'AC', 'category' => 'AC',
            'date' => $this->day(0)])->assertCreated();
        $this->assertSame('MAINTENANCE', RoomMaster::resolveStatus($this->r405->id, $this->day(0))->status);
        $this->checkInNewGuest()->assertStatus(422);
    }
}
