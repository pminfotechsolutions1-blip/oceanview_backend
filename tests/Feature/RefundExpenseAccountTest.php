<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

/**
 * Every refund (reservation, check-out, Day Transaction voucher) keeps its account and is an entry in Expenses,
 * also when the hotel's name in Masters > Expenses is not the hotel's own name.
 */
#[RunTestsInSeparateProcesses] // ExpenseController remembers for the whole process which tables exist
class RefundExpenseAccountTest extends TestCase
{
    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('sqlite', config('database.default'));

        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\' . basename($file, '.php');
            $model = new $class;
            if (Schema::hasTable($model->getTable())) {
                continue;
            }
            $cols = array_diff(array_unique($model->getFillable()), ['id', 'created_at', 'updated_at']);
            Schema::create($model->getTable(), function ($t) use ($cols) {
                $t->id();
                foreach ($cols as $c) {
                    str_ends_with($c, '_id') && $c !== 'booking_id' ? $t->integer($c)->nullable() : $t->string($c)->nullable();
                }
                $t->timestamps();
            });
        }
        $make = fn ($table, $cols) => Schema::create($table, function ($t) use ($cols) {
            $t->id();
            foreach ($cols as $c) {
                str_ends_with($c, '_id') || $c === 'voucher_number' ? $t->integer($c)->nullable() : $t->string($c)->nullable();
            }
            $t->timestamps();
        });
        $make('voucher_numbers', []);
        $make('expense_hotels', ['hotel_name']);
        $make('expense_heads', ['expense_hotel_id', 'head_name']);
        $make('expense_accounts', ['account_name']);
        $make('expense_pay_modes', ['mode_name']);
        $make('expense_account_pay_modes', ['expense_account_id', 'expense_pay_mode_id']);
        $make('expenses', ['refund_report_id', 'voucher_number', 'expense_hotel_id', 'hotel_name', 'expense_head_id', 'head_name', 'expense_sub_head_id',
            'sub_head_name', 'expense_account_id', 'account_name', 'pay_mode', 'room_no', 'expense_date', 'amount', 'remarks', 'image', 'user_name']);

        DB::table('voucher_numbers')->insert(['id' => 1]);
        DB::table('hotels')->insert(['name' => 'hotel ocean view']);
        DB::table('expense_hotels')->insert(['hotel_name' => 'HOTEL']); // not the hotel's own name, as on the live server
        foreach (['CASH', 'UPI', 'BANK'] as $m) {
            DB::table('expense_pay_modes')->insert(['mode_name' => $m]);
        }
        DB::table('expense_accounts')->insert([['account_name' => 'OCEAN VIEW'], ['account_name' => 'RAMESH']]);
        foreach ([[1, 1], [1, 2], [1, 3], [2, 2], [2, 3]] as [$a, $m]) { // OCEAN VIEW: CASH, UPI, BANK; RAMESH: UPI, BANK
            DB::table('expense_account_pay_modes')->insert(['expense_account_id' => $a, 'expense_pay_mode_id' => $m]);
        }

        Sanctum::actingAs(new User(['name' => 'Boss', 'username' => 'BOSS', 'role' => 'superadmin']));
        $this->res = Reservation::create(['booking_id' => 'B-1', 'guest_name' => 'GUEST A', 'room_number' => '102', 'status' => 'Confirmed', 'phone_no' => '9000000001']);
        DB::table('advances')->insert(['reservation_id' => $this->res->id, 'advance_amount' => 1000]);
    }

    private function reservationRefund(array $in = [])
    {
        return $this->postJson("/api/reservations/{$this->res->id}/refund-voucher", $in + ['refund_amount' => 1000, 'pay_mode' => 'UPI', 'expense_account_id' => 2]);
    }

    private function gridRow(): array
    {
        return collect($this->getJson('/api/day-amount-transactions?date=' . now()->toDateString())->assertOk()->json())
            ->firstWhere('payment_type', 'REFUND');
    }

    public function test_reservation_refund_keeps_its_account_everywhere(): void
    {
        $this->reservationRefund()->assertOk();

        $e = DB::table('expenses')->sole();
        $this->assertSame(['RAMESH', 'UPI', 'REFUND', 'HOTEL'], [$e->account_name, $e->pay_mode, $e->head_name, $e->hotel_name]);
        $this->assertEquals(1000, $e->amount);

        $row = $this->gridRow();
        $this->assertSame(['RAMESH', 'UPI'], [$row['account_name'], $row['refund_mode']]);
        $this->getJson('/api/refund-reports?voucher_id=' . $e->refund_report_id)->assertOk()->assertJsonPath('0.expense_account_id', 2);

        $report = $this->getJson('/api/expenses?from=' . now()->toDateString() . '&to=' . now()->toDateString())->assertOk();
        $report->assertJsonCount(1, 'data')->assertJsonPath('data.0.account_name', 'RAMESH');
    }

    public function test_mode_must_belong_to_the_account(): void
    {
        $this->reservationRefund(['pay_mode' => 'CASH'])->assertStatus(422); // RAMESH has no CASH
        $this->assertSame(0, DB::table('refund_reports')->count());
        $this->assertSame('Confirmed', $this->res->fresh()->status);
        $this->reservationRefund(['pay_mode' => 'BANK'])->assertOk();
        $this->assertSame('BANK', DB::table('expenses')->sole()->pay_mode);
        $this->assertSame('BANK', $this->gridRow()['refund_mode']);
    }

    public function test_checkout_refund_keeps_its_account(): void
    {
        $stay = CheckIn::create(['reservation_id' => $this->res->id, 'room_number' => '102', 'check_in_guest_name' => 'GUEST A', 'booking_id' => 'B-1',
            'advance_amt' => 1000, 'balance_amt' => -300, 'total_charges' => 700, 'status' => 'Checked-In']);
        $in = ['check_in_id' => $stay->id, 'refund_amount' => 300, 'pay_mode' => 'CASH'];
        $this->postJson('/api/refund-reports', $in + ['expense_account_id' => 2])->assertStatus(422);
        $this->postJson('/api/refund-reports', $in + ['expense_account_id' => 1])->assertOk();
        $e = DB::table('expenses')->sole();
        $this->assertSame(['OCEAN VIEW', 'CASH'], [$e->account_name, $e->pay_mode]);
        $this->assertEquals(300, $e->amount);
    }

    public function test_old_voucher_without_expense_gets_one_on_update_and_delete_removes_it(): void
    {
        $this->reservationRefund()->assertOk();
        DB::table('expenses')->delete(); // as the vouchers made before this fix
        $this->assertNull($this->gridRow()['account_name']);
        $id = DB::table('refund_reports')->value('id');

        $in = ['refund_amount' => 900, 'pay_mode' => 'BANK', 'expense_account_id' => 1];
        $this->putJson("/api/refund-reports/$id", ['pay_mode' => 'CARD'] + $in)->assertStatus(422);
        $this->putJson("/api/refund-reports/$id", $in)->assertOk();
        $e = DB::table('expenses')->sole();
        $this->assertSame(['OCEAN VIEW', 'BANK'], [$e->account_name, $e->pay_mode]);
        $this->assertEquals(900, $e->amount);

        $this->deleteJson("/api/refund-reports/$id")->assertOk();
        $this->assertSame(0, DB::table('expenses')->count());
    }

    public function test_two_expense_hotels_with_other_names_are_not_guessed(): void
    {
        DB::table('expense_hotels')->insert(['hotel_name' => 'OTHER']);
        $this->reservationRefund()->assertOk();
        $this->assertSame(0, DB::table('expenses')->count());
    }
}
