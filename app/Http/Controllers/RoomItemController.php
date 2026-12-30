<?php

namespace App\Http\Controllers;

use App\Models\RoomItem;
use App\Models\RoomItemIssue;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Room items (ALL OUT, IRON BOX ...): master list, items given to a room,
 * returned at checkout, and the pending (not returned) list.
 */
class RoomItemController extends Controller
{
    // ---------- master ----------

    /** every item with total qty, out (given, not returned) and available */
    public function items()
    {
        // with rooms = not returned; admin pending = not returned and kept pending by admin (counted separately)
        $out = RoomItemIssue::whereNull('returned_at')->whereNull('pending_at')->selectRaw('room_item_id, SUM(qty) qty')
            ->groupBy('room_item_id')->pluck('qty', 'room_item_id');
        $pend = RoomItemIssue::whereNull('returned_at')->whereNotNull('pending_at')->selectRaw('room_item_id, SUM(qty) qty')
            ->groupBy('room_item_id')->pluck('qty', 'room_item_id');

        $rows = RoomItem::orderBy('item_name')->get()->map(function ($it) use ($out, $pend) {
            $o = (int) ($out[$it->id] ?? 0);
            $p = (int) ($pend[$it->id] ?? 0);
            return $it->toArray() + ['out_qty' => $o, 'pending_qty' => $p, 'available' => (int) $it->total_qty - $o - $p];
        });

        return response()->json(['data' => $rows]);
    }

    public function storeItem(Request $request)
    {
        $name = $this->itemName($request);
        $qty = $this->totalQty($request);
        if (RoomItem::whereRaw('UPPER(item_name) = ?', [$name])->exists()) {
            return response()->json(['message' => "{$name} already exists."], 422);
        }

        return response()->json(RoomItem::create(['item_name' => $name, 'total_qty' => $qty] + $this->reminder($request)), 201);
    }

    public function updateItem(Request $request, RoomItem $roomItem)
    {
        $name = $this->itemName($request);
        $qty = $this->totalQty($request);
        if (RoomItem::whereRaw('UPPER(item_name) = ?', [$name])->where('id', '!=', $roomItem->id)->exists()) {
            return response()->json(['message' => "{$name} already exists."], 422);
        }
        $out = $this->outQty($roomItem->id);
        if ($qty < $out) {
            return response()->json(['message' => "{$out} {$name} are with rooms now. Total qty cannot be less than {$out}."], 422);
        }
        $roomItem->update(['item_name' => $name, 'total_qty' => $qty] + $this->reminder($request));

        return response()->json($roomItem);
    }

    public function destroyItem(Request $request, RoomItem $roomItem)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can delete an item.'], 403);
        }
        $roomItem->delete();

        return response()->json(['message' => 'Item deleted']);
    }

    // ---------- items given to rooms ----------

    /**
     * ?check_in_id=  -> all items of that stay (given + returned)
     * ?status=pending -> every item not returned yet (report), with the stay's check-in status
     */
    public function issues(Request $request)
    {
        $q = RoomItemIssue::query()
            ->leftJoin('check_ins', 'check_ins.id', '=', 'room_item_issues.check_in_id')
            ->select('room_item_issues.*', 'check_ins.status as check_in_status', 'check_ins.check_out_date', 'check_ins.guest_phone_no');

        if ($request->filled('check_in_id')) {
            $q->where('room_item_issues.check_in_id', $request->input('check_in_id'));
        }
        if ($request->input('status') === 'pending') {
            $q->whereNull('room_item_issues.returned_at');
        } elseif ($request->input('status') === 'returned') {
            $q->whereNotNull('room_item_issues.returned_at');
        }

        return response()->json(['data' => $q->orderByDesc('room_item_issues.id')->get()]);
    }

    public function issue(Request $request)
    {
        $data = $request->validate([
            'room_item_id' => 'required|integer|exists:room_items,id',
            'qty' => 'required|integer|min:1|max:99',
            'check_in_id' => 'required|integer',
            'room_number' => 'nullable|string|max:50',
            'guest_name' => 'nullable|string|max:255',
            'remarks' => 'nullable|string|max:255',
        ], ['room_item_id.required' => 'Select the item.']);

        return DB::transaction(function () use ($data, $request) {
        $item = RoomItem::lockForUpdate()->findOrFail($data['room_item_id']);
        $available = (int) $item->total_qty - $this->outQty($item->id);
        if ($data['qty'] > $available) {
            return response()->json(['message' => 'Only ' . max(0, $available) . " {$item->item_name} available."], 422);
        }
        $issue = RoomItemIssue::create([
            'room_item_id' => $item->id,
            'item_name' => $item->item_name,
            'qty' => (int) $data['qty'],
            'check_in_id' => $data['check_in_id'],
            'room_number' => $data['room_number'] ?? null,
            'guest_name' => isset($data['guest_name']) ? strtoupper(trim($data['guest_name'])) : null,
            'remarks' => $data['remarks'] ?? null,
            'issued_by' => $this->userName($request),
        ]);

        return response()->json($issue, 201);
        });
    }

    /** Mark an item as returned (any user). */
    public function returnItem(Request $request, RoomItemIssue $roomItemIssue)
    {
        if ($roomItemIssue->returned_at) {
            return response()->json(['message' => 'Already returned.'], 422);
        }
        $roomItemIssue->returned_at = Carbon::now('Asia/Kolkata');
        $roomItemIssue->returned_by = $this->userName($request);
        $roomItemIssue->save();

        return response()->json($roomItemIssue->fresh());
    }

    /** Admin "Pending" on one item: it stays pending but no longer stops the check-out. */
    public function markPending(Request $request, RoomItemIssue $roomItemIssue)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can keep an item pending.'], 403);
        }
        if ($roomItemIssue->returned_at || $roomItemIssue->pending_at) {
            return response()->json(['message' => 'Already returned / pending.'], 422);
        }
        $roomItemIssue->fill($this->pendingFields($request))->save();

        return response()->json($roomItemIssue->fresh());
    }

    /** Admin "Pending" on every open item of one stay (checkout popup). */
    public function markPendingAll(Request $request, int $checkInId)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can keep items pending.'], 403);
        }
        $n = RoomItemIssue::where('check_in_id', $checkInId)->whereNull('returned_at')->whereNull('pending_at')
            ->update($this->pendingFields($request) + ['updated_at' => Carbon::now('Asia/Kolkata')]);

        return response()->json(['pending' => $n]);
    }

    /** Return every pending item of one stay at once (checkout). */
    public function returnAll(Request $request, int $checkInId)
    {
        $n = RoomItemIssue::where('check_in_id', $checkInId)->whereNull('returned_at')
            // only the items shown in the checkout popup (not the ones admin kept pending)
            ->when($request->boolean('skip_admin_pending'), fn ($q) => $q->whereNull('pending_at'))
            ->update([
            'returned_at' => Carbon::now('Asia/Kolkata'),
            'returned_by' => $this->userName($request),
            'updated_at' => Carbon::now('Asia/Kolkata'),
        ]);

        return response()->json(['returned' => $n]);
    }

    /** A wrong entry: only super admin can delete it. */
    public function destroyIssue(Request $request, RoomItemIssue $roomItemIssue)
    {
        $role = str_replace([' ', '_'], '', strtolower(trim((string) ($request->user()->role ?? ''))));
        if ($role !== 'superadmin') {
            return response()->json(['message' => 'Only super admin can delete an entry.'], 403);
        }
        $roomItemIssue->delete();

        return response()->json(['message' => 'Entry deleted']);
    }

    // ---------- reminder popup ----------

    /**
     * Items whose reminder window (remind_from -> remind_to, every day) is running now or starts in the
     * next 5 minutes, with every not-returned entry of that item. Read only. The screen shows the
     * "COLLECT ITEM" popup remind_count times, evenly spread over the window.
     */
    public function reminderDue()
    {
        $now = Carbon::now('Asia/Kolkata');
        $soon = $now->copy()->addMinutes(5);
        $items = RoomItem::where('remind_count', '>', 0)->whereNotNull('remind_from')->whereNotNull('remind_to')->get();

        $out = [];
        foreach ($items as $it) {
            // today's window, yesterday's (when it runs past midnight, e.g. 10 PM -> 2 AM) and tomorrow's (starts soon after midnight)
            foreach ([-1, 0, 1] as $dayShift) {
                $day = $now->copy()->addDays($dayShift)->toDateString();
                $start = Carbon::parse("{$day} {$it->remind_from}", 'Asia/Kolkata');
                $end = Carbon::parse("{$day} {$it->remind_to}", 'Asia/Kolkata');
                if ($end->lte($start)) $end->addDay();
                if ($start->lte($soon) && $end->gt($now)) {
                    $out[] = ['item' => $it, 'start' => $start, 'end' => $end];
                    break;
                }
            }
        }

        $ids = array_map(fn ($r) => $r['item']->id, $out);
        $issues = $ids ? RoomItemIssue::query()
            ->leftJoin('check_ins', 'check_ins.id', '=', 'room_item_issues.check_in_id')
            ->whereIn('room_item_issues.room_item_id', $ids)
            ->whereNull('room_item_issues.returned_at')
            ->select('room_item_issues.id', 'room_item_issues.room_item_id', 'room_item_issues.room_number', 'room_item_issues.guest_name',
                'room_item_issues.qty', 'room_item_issues.created_at', 'room_item_issues.pending_at', 'check_ins.status as check_in_status')
            ->orderBy('room_item_issues.room_number')->get()->groupBy('room_item_id') : collect();

        $rows = [];
        foreach ($out as $r) {
            $list = $issues->get($r['item']->id, collect())->values();
            if ($list->isEmpty()) continue; // nothing to collect: no popup
            $rows[] = [
                'id' => $r['item']->id,
                'item_name' => $r['item']->item_name,
                'count' => (int) $r['item']->remind_count,
                'start' => $r['start']->format('Y-m-d H:i:s'),
                'end' => $r['end']->format('Y-m-d H:i:s'),
                'issues' => $list,
            ];
        }

        return response()->json(['now' => $now->format('Y-m-d H:i:s'), 'items' => $rows]);
    }

    /** remind_from / remind_to (HH:mm) + remind_count; count 0 or no times = reminder off */
    private function reminder(Request $request): array
    {
        $request->validate([
            'remind_from' => 'nullable|date_format:H:i',
            'remind_to' => 'nullable|date_format:H:i',
            'remind_count' => 'nullable|integer|min:0|max:100',
        ], ['remind_from.date_format' => 'Select the reminder from time.', 'remind_to.date_format' => 'Select the reminder due time.']);
        $from = $request->input('remind_from');
        $to = $request->input('remind_to');
        $count = (int) $request->input('remind_count', 0);
        if (!$from || !$to || $count < 1) {
            return ['remind_from' => null, 'remind_to' => null, 'remind_count' => 0];
        }
        if ($from === $to) {
            abort(response()->json(['message' => 'Reminder from time and due time cannot be the same.'], 422));
        }

        return ['remind_from' => $from . ':00', 'remind_to' => $to . ':00', 'remind_count' => $count];
    }

    /** who kept it pending (name + role), when, and who was on shift then */
    private function pendingFields(Request $request): array
    {
        $role = strtoupper(str_replace([' ', '_'], '', trim((string) ($request->user()->role ?? ''))));

        return [
            'pending_by' => $this->userName($request),
            'pending_role' => $role ?: null,
            'pending_at' => Carbon::now('Asia/Kolkata'),
            'pending_shift_user' => DB::table('shifts')->where('status', 'Open')->orderByDesc('id')->value('user_name'),
        ];
    }

    /** given to rooms and not returned yet (admin-pending ones included) */
    private function outQty(int $itemId): int
    {
        return (int) RoomItemIssue::where('room_item_id', $itemId)->whereNull('returned_at')->sum('qty');
    }

    private function totalQty(Request $request): int
    {
        $request->validate(['total_qty' => 'required|integer|min:0|max:100000'], ['total_qty.required' => 'Enter total qty.']);

        return (int) $request->input('total_qty');
    }

    private function itemName(Request $request): string
    {
        $request->validate(['item_name' => 'required|string|max:255']);

        return strtoupper(trim($request->input('item_name')));
    }

    private function isAdmin(Request $request): bool
    {
        $role = str_replace([' ', '_'], '', strtolower(trim((string) ($request->user()->role ?? ''))));

        return in_array($role, ['admin', 'superadmin']);
    }

    private function userName(Request $request): ?string
    {
        $user = $request->user();
        $name = $user ? ($user->username ?: $user->name) : null;

        return $name ? strtoupper(trim($name)) : null;
    }
}
