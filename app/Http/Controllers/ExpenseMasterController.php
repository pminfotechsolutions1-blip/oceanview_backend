<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Masters -> Expenses: Hotel Names -> Heads -> Sub Heads; Account Names -> Pay Modes.
 */
class ExpenseMasterController extends Controller
{
    private function clean($v)
    {
        return strtoupper(trim(preg_replace('/\s+/', ' ', (string) $v)));
    }

    // ---------- Hotel Names ----------

    public function hotels()
    {
        return response()->json(DB::table('expense_hotels')->orderBy('hotel_name')->get(['id', 'hotel_name']));
    }

    private function hotelInput(Request $request, $ignoreId = null)
    {
        $name = $this->clean($request->input('hotel_name'));
        if ($name === '') {
            abort(response()->json(['message' => 'HOTEL NAME IS REQUIRED'], 422));
        }
        $dup = DB::table('expense_hotels')->where('hotel_name', $name)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($dup) {
            abort(response()->json(['message' => "HOTEL {$name} ALREADY EXISTS"], 422));
        }
        return ['hotel_name' => $name];
    }

    public function storeHotel(Request $request)
    {
        $data = $this->hotelInput($request);
        DB::table('expense_hotels')->insert($data + ['created_at' => now(), 'updated_at' => now()]);
        return response()->json(['message' => 'HOTEL SAVED'], 201);
    }

    public function updateHotel(Request $request, $id)
    {
        if (!DB::table('expense_hotels')->where('id', $id)->exists()) {
            return response()->json(['message' => 'HOTEL NOT FOUND'], 404);
        }
        $data = $this->hotelInput($request, $id);
        DB::table('expense_hotels')->where('id', $id)->update($data + ['updated_at' => now()]);
        return response()->json(['message' => 'HOTEL UPDATED']);
    }

    public function destroyHotel($id)
    {
        if (DB::table('expense_heads')->where('expense_hotel_id', $id)->exists()) {
            return response()->json(['message' => 'THIS HOTEL HAS HEADS. DELETE THEM FIRST'], 422);
        }
        DB::table('expense_hotels')->where('id', $id)->delete();
        return response()->json(['message' => 'HOTEL DELETED']);
    }

    // ---------- Pay Modes ----------

    public function payModes()
    {
        return response()->json(DB::table('expense_pay_modes')->orderBy('id')->get(['id', 'mode_name']));
    }

    private function payModeInput(Request $request, $ignoreId = null)
    {
        $name = $this->clean($request->input('mode_name'));
        if ($name === '') {
            abort(response()->json(['message' => 'PAY MODE NAME IS REQUIRED'], 422));
        }
        $dup = DB::table('expense_pay_modes')->where('mode_name', $name)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($dup) {
            abort(response()->json(['message' => "PAY MODE {$name} ALREADY EXISTS"], 422));
        }
        return ['mode_name' => $name];
    }

    public function storePayMode(Request $request)
    {
        $data = $this->payModeInput($request);
        DB::table('expense_pay_modes')->insert($data + ['created_at' => now(), 'updated_at' => now()]);
        return response()->json(['message' => 'PAY MODE SAVED'], 201);
    }

    public function updatePayMode(Request $request, $id)
    {
        if (!DB::table('expense_pay_modes')->where('id', $id)->exists()) {
            return response()->json(['message' => 'PAY MODE NOT FOUND'], 404);
        }
        $data = $this->payModeInput($request, $id);
        DB::table('expense_pay_modes')->where('id', $id)->update($data + ['updated_at' => now()]);
        return response()->json(['message' => 'PAY MODE UPDATED']);
    }

    public function destroyPayMode($id)
    {
        if (DB::table('expense_account_pay_modes')->where('expense_pay_mode_id', $id)->exists()) {
            return response()->json(['message' => 'THIS PAY MODE IS USED IN AN ACCOUNT. REMOVE IT THERE FIRST'], 422);
        }
        DB::table('expense_pay_modes')->where('id', $id)->delete();
        return response()->json(['message' => 'PAY MODE DELETED']);
    }

    // ---------- Account Names (linked only to pay modes) ----------

    /** "CASH, UPI" for each account id, in pay mode order */
    private function accountModes(): array
    {
        $out = [];
        $rows = DB::table('expense_account_pay_modes as ap')
            ->join('expense_pay_modes as m', 'm.id', '=', 'ap.expense_pay_mode_id')
            ->orderBy('m.id')->get(['ap.expense_account_id', 'm.id', 'm.mode_name']);
        foreach ($rows as $r) {
            $out[$r->expense_account_id]['ids'][] = $r->id;
            $out[$r->expense_account_id]['names'][] = $r->mode_name;
        }
        return $out;
    }

    public function accounts()
    {
        $modes = $this->accountModes();
        $rows = DB::table('expense_accounts')->orderBy('account_name')->get(['id', 'account_name']);
        foreach ($rows as $r) {
            $r->pay_mode_ids = $modes[$r->id]['ids'] ?? [];
            $r->pay_mode = implode(', ', $modes[$r->id]['names'] ?? []);
        }
        return response()->json($rows);
    }

    private function accountInput(Request $request, $ignoreId = null)
    {
        $name = $this->clean($request->input('account_name'));
        if ($name === '') {
            abort(response()->json(['message' => 'ACCOUNT NAME IS REQUIRED'], 422));
        }
        $modeIds = array_values(array_unique(array_map('intval', (array) $request->input('pay_mode_ids', []))));
        $modeIds = DB::table('expense_pay_modes')->whereIn('id', $modeIds)->pluck('id')->all();
        if (!$modeIds) {
            abort(response()->json(['message' => 'SELECT AT LEAST ONE PAY MODE'], 422));
        }
        $dup = DB::table('expense_accounts')->where('account_name', $name)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($dup) {
            abort(response()->json(['message' => "ACCOUNT {$name} ALREADY EXISTS"], 422));
        }
        return [['account_name' => $name], $modeIds];
    }

    private function saveModes($accountId, array $modeIds)
    {
        DB::table('expense_account_pay_modes')->where('expense_account_id', $accountId)->delete();
        foreach ($modeIds as $m) {
            DB::table('expense_account_pay_modes')->insert(['expense_account_id' => $accountId, 'expense_pay_mode_id' => $m]);
        }
    }

    public function storeAccount(Request $request)
    {
        [$data, $modeIds] = $this->accountInput($request);
        DB::transaction(function () use ($data, $modeIds) {
            $id = DB::table('expense_accounts')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            $this->saveModes($id, $modeIds);
        });
        return response()->json(['message' => 'ACCOUNT SAVED'], 201);
    }

    public function updateAccount(Request $request, $id)
    {
        if (!DB::table('expense_accounts')->where('id', $id)->exists()) {
            return response()->json(['message' => 'ACCOUNT NOT FOUND'], 404);
        }
        [$data, $modeIds] = $this->accountInput($request, $id);
        DB::transaction(function () use ($id, $data, $modeIds) {
            DB::table('expense_accounts')->where('id', $id)->update($data + ['updated_at' => now()]);
            $this->saveModes($id, $modeIds);
        });
        return response()->json(['message' => 'ACCOUNT UPDATED']);
    }

    public function destroyAccount($id)
    {
        DB::table('expense_accounts')->where('id', $id)->delete(); // pay mode links go with it (cascade)
        return response()->json(['message' => 'ACCOUNT DELETED']);
    }

    // ---------- Heads (under a hotel) ----------

    public function heads(Request $request)
    {
        return response()->json(
            DB::table('expense_heads as h')
                ->leftJoin('expense_hotels as ht', 'ht.id', '=', 'h.expense_hotel_id')
                ->when($request->filled('hotel_id'), fn ($q) => $q->where('h.expense_hotel_id', $request->hotel_id))
                ->orderBy('ht.hotel_name')->orderBy('h.head_name')
                ->get(['h.id', 'h.expense_hotel_id', 'ht.hotel_name', 'h.head_name'])
        );
    }

    private function headInput(Request $request, $ignoreId = null)
    {
        $hotelId = (int) $request->input('expense_hotel_id');
        $name = $this->clean($request->input('head_name'));
        if (!$hotelId || !DB::table('expense_hotels')->where('id', $hotelId)->exists()) {
            abort(response()->json(['message' => 'SELECT HOTEL NAME'], 422));
        }
        if ($name === '') {
            abort(response()->json(['message' => 'HEAD NAME IS REQUIRED'], 422));
        }
        $dup = DB::table('expense_heads')->where('expense_hotel_id', $hotelId)->where('head_name', $name)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($dup) {
            abort(response()->json(['message' => "HEAD {$name} ALREADY EXISTS FOR THIS HOTEL"], 422));
        }
        return ['expense_hotel_id' => $hotelId, 'head_name' => $name];
    }

    public function storeHead(Request $request)
    {
        $data = $this->headInput($request);
        DB::table('expense_heads')->insert($data + ['created_at' => now(), 'updated_at' => now()]);
        return response()->json(['message' => 'HEAD SAVED'], 201);
    }

    public function updateHead(Request $request, $id)
    {
        if (!DB::table('expense_heads')->where('id', $id)->exists()) {
            return response()->json(['message' => 'HEAD NOT FOUND'], 404);
        }
        $data = $this->headInput($request, $id);
        DB::table('expense_heads')->where('id', $id)->update($data + ['updated_at' => now()]);
        return response()->json(['message' => 'HEAD UPDATED']);
    }

    public function destroyHead($id)
    {
        if (DB::table('expense_sub_heads')->where('expense_head_id', $id)->exists()) {
            return response()->json(['message' => 'THIS HEAD HAS SUB HEADS. DELETE THEM FIRST'], 422);
        }
        DB::table('expense_heads')->where('id', $id)->delete();
        return response()->json(['message' => 'HEAD DELETED']);
    }

    // ---------- Sub Heads (under a head) ----------

    public function subHeads(Request $request)
    {
        return response()->json(
            DB::table('expense_sub_heads as s')
                ->join('expense_heads as h', 'h.id', '=', 's.expense_head_id')
                ->leftJoin('expense_hotels as ht', 'ht.id', '=', 'h.expense_hotel_id')
                ->when($request->filled('head_id'), fn ($q) => $q->where('s.expense_head_id', $request->head_id))
                ->when($request->filled('hotel_id'), fn ($q) => $q->where('h.expense_hotel_id', $request->hotel_id))
                ->orderBy('ht.hotel_name')->orderBy('h.head_name')->orderBy('s.sub_head_name')
                ->get(['s.id', 's.expense_head_id', 's.sub_head_name', 'h.head_name', 'h.expense_hotel_id', 'ht.hotel_name'])
        );
    }

    private function subHeadInput(Request $request, $ignoreId = null)
    {
        $headId = (int) $request->input('expense_head_id');
        $name = $this->clean($request->input('sub_head_name'));
        if (!$headId || !DB::table('expense_heads')->where('id', $headId)->exists()) {
            abort(response()->json(['message' => 'SELECT HEAD'], 422));
        }
        if ($name === '') {
            abort(response()->json(['message' => 'SUB HEAD NAME IS REQUIRED'], 422));
        }
        $dup = DB::table('expense_sub_heads')->where('expense_head_id', $headId)->where('sub_head_name', $name)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($dup) {
            abort(response()->json(['message' => "SUB HEAD {$name} ALREADY EXISTS FOR THIS HEAD"], 422));
        }
        return ['expense_head_id' => $headId, 'sub_head_name' => $name];
    }

    public function storeSubHead(Request $request)
    {
        $data = $this->subHeadInput($request);
        DB::table('expense_sub_heads')->insert($data + ['created_at' => now(), 'updated_at' => now()]);
        return response()->json(['message' => 'SUB HEAD SAVED'], 201);
    }

    public function updateSubHead(Request $request, $id)
    {
        if (!DB::table('expense_sub_heads')->where('id', $id)->exists()) {
            return response()->json(['message' => 'SUB HEAD NOT FOUND'], 404);
        }
        $data = $this->subHeadInput($request, $id);
        DB::table('expense_sub_heads')->where('id', $id)->update($data + ['updated_at' => now()]);
        return response()->json(['message' => 'SUB HEAD UPDATED']);
    }

    public function destroySubHead($id)
    {
        DB::table('expense_sub_heads')->where('id', $id)->delete();
        return response()->json(['message' => 'SUB HEAD DELETED']);
    }
}