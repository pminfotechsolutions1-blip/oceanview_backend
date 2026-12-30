<?php

namespace App\Http\Controllers;

use App\Models\GuestImageDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Dummy (draft) guest submissions. Stored in guest_image_drafts only, so they never reach check-in or any
 * report. "Move" hands a draft to the real Saved Submissions through GuestImageController::store (the same
 * save the Add Guest Image page uses), so the real submission logic is reused, not copied.
 */
class GuestImageDraftController extends Controller
{
    private const MAX_IMAGES = 6;

    private function userName(Request $request): string
    {
        $u = trim((string) ($request->input('user_name') ?? $request->input('username') ?? ''));
        if ($u !== '') {
            return $u;
        }
        return Auth::user()->name ?? 'ADMIN';
    }

    /** Paths kept from the draft (existing_images) + newly uploaded files, de-duplicated */
    private function collectImages(Request $request, array $current = []): array
    {
        $paths = $current;
        if ($request->has('existing_images')) {
            $kept = $request->input('existing_images');
            if (is_string($kept)) {
                $kept = json_decode($kept, true);
            }
            $paths = is_array($kept) ? array_values($kept) : [];
        }
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $file) {
                $name = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
                $paths[] = $file->storeAs('guest_images', $name, 'public');
            }
        }
        return array_values(array_unique(array_filter($paths)));
    }

    public function index(Request $request)
    {
        $q = GuestImageDraft::query();

        if ($request->filled('date')) {
            $q->whereDate('created_at', trim($request->date));
        }
        if ($request->filled('status')) {
            $q->where('status', strtoupper(trim($request->status)));
        }
        if ($request->filled('search')) {
            $s = trim($request->search);
            $q->where(function ($w) use ($s) {
                $w->where('phone_number', 'LIKE', "%{$s}%")
                    ->orWhere('guest_name', 'LIKE', "%{$s}%")
                    ->orWhere('room_number', 'LIKE', "%{$s}%")
                    ->orWhere('user_name', 'LIKE', "%{$s}%");
            });
        }

        $data = $q->orderByDesc('created_at')->get();
        return response()->json(['success' => true, 'count' => $data->count(), 'data' => $data]);
    }

    public function show($id)
    {
        $draft = GuestImageDraft::find($id);
        return $draft ? response()->json($draft) : response()->json(['message' => 'Record not found'], 404);
    }

    public function store(Request $request)
    {
        $request->validate([
            'phone_number' => ['required', 'regex:/^\d{10}$/'],
            'guest_name' => 'nullable|string',
            'room_number' => 'nullable|string',
            'notes' => 'nullable|string',
            'images' => 'nullable|array',
            'images.*' => 'image|mimes:jpg,jpeg,png,gif|max:5120',
        ], ['phone_number.regex' => 'Enter a 10-digit phone number.']);

        $images = $this->collectImages($request);
        if (count($images) === 0) {
            return response()->json(['message' => 'Upload at least 1 guest image.'], 422);
        }
        if (count($images) > self::MAX_IMAGES) {
            return response()->json(['message' => 'Maximum ' . self::MAX_IMAGES . ' images allowed.'], 422);
        }

        $draft = GuestImageDraft::create([
            'phone_number' => trim($request->phone_number),
            'guest_name' => $request->filled('guest_name') ? trim($request->guest_name) : null,
            'room_number' => $request->filled('room_number') ? trim($request->room_number) : null,
            'notes' => $request->input('notes'),
            'images' => $images,
            'user_name' => $this->userName($request),
            'status' => 'DRAFT',
        ]);

        return response()->json(['success' => true, 'message' => 'Dummy submission saved', 'data' => $draft], 201);
    }

    public function update(Request $request, $id)
    {
        $draft = GuestImageDraft::find($id);
        if (!$draft) {
            return response()->json(['message' => 'Record not found'], 404);
        }
        if ($draft->status === 'MOVED') {
            return response()->json(['message' => 'Already moved to Saved Submissions; edit it there.'], 422);
        }

        $request->validate([
            'phone_number' => ['nullable', 'regex:/^\d{10}$/'],
            'guest_name' => 'nullable|string',
            'room_number' => 'nullable|string',
            'notes' => 'nullable|string',
            'images' => 'nullable|array',
            'images.*' => 'image|mimes:jpg,jpeg,png,gif|max:5120',
        ], ['phone_number.regex' => 'Enter a 10-digit phone number.']);

        $images = $this->collectImages($request, (array) ($draft->images ?? []));
        if (count($images) === 0) {
            return response()->json(['message' => 'Upload at least 1 guest image.'], 422);
        }
        if (count($images) > self::MAX_IMAGES) {
            return response()->json(['message' => 'Maximum ' . self::MAX_IMAGES . ' images allowed.'], 422);
        }

        $fields = ['phone_number', 'guest_name', 'room_number', 'notes'];
        $data = ['images' => $images];
        foreach ($fields as $f) {
            if ($request->has($f)) {
                $v = $request->input($f);
                $data[$f] = ($v === null || trim((string) $v) === '') ? null : trim((string) $v);
            }
        }
        $draft->update($data);

        return response()->json(['success' => true, 'message' => 'Dummy submission updated', 'data' => $draft->fresh()]);
    }

    public function destroy($id)
    {
        $draft = GuestImageDraft::find($id);
        if (!$draft) {
            return response()->json(['message' => 'Record not found'], 404);
        }
        // Image files are kept: a moved draft's images are used by the real submission too
        $draft->delete();
        return response()->json(['message' => 'Dummy submission deleted']);
    }

    /**
     * Move a draft to the real Saved Submissions (guest_images) with the given room.
     */
    public function move(Request $request, $id)
    {
        $draft = GuestImageDraft::find($id);
        if (!$draft) {
            return response()->json(['message' => 'Record not found'], 404);
        }
        if ($draft->status === 'MOVED') {
            return response()->json(['message' => 'Already moved to Saved Submissions.'], 422);
        }

        $room = trim((string) ($request->input('room_number') ?: $draft->room_number));
        if ($room === '') {
            return response()->json(['message' => 'Select a room number to move.'], 422);
        }
        $images = array_values((array) ($draft->images ?? []));
        if (count($images) === 0 || count($images) > self::MAX_IMAGES) {
            return response()->json(['message' => 'A submission needs 1 to ' . self::MAX_IMAGES . ' images.'], 422);
        }

        // Same room rule as the Add Guest Image page: only rooms free for an ID upload
        $available = app(GuestImageController::class)->availableRoomsForUpload(Request::create('/x', 'GET'));
        $freeRooms = collect(json_decode($available->getContent(), true) ?? [])
            ->map(fn ($r) => (string) (is_array($r) ? ($r['room_number'] ?? '') : $r))->filter()->all();
        if (!in_array($room, $freeRooms, true)) {
            return response()->json(['message' => "Room {$room} is not available for an ID upload (occupied or already has a submission)."], 422);
        }

        return DB::transaction(function () use ($draft, $room, $images, $request) {
            $payload = [
                'phone_number' => $draft->phone_number,
                'room_number' => $room,
                'status' => 'waiting',
                'user_name' => $this->userName($request) ?: $draft->user_name,
                'existing_images' => json_encode($images),
            ];
            if (!empty($draft->guest_name)) {
                $payload['guest_name'] = $draft->guest_name;
            }

            // The real save, exactly as the Add Guest Image page does it
            $resp = app(GuestImageController::class)->store(Request::create('/x', 'POST', $payload));
            $body = json_decode($resp->getContent(), true) ?? [];
            $realId = $body['data']['id'] ?? null;
            if ($resp->getStatusCode() >= 300 || !$realId) {
                throw new \RuntimeException($body['message'] ?? 'Could not save to Saved Submissions.');
            }

            $draft->update([
                'status' => 'MOVED',
                'room_number' => $room,
                'moved_to_id' => $realId,
                'moved_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => "Moved to Saved Submissions (room {$room})",
                'data' => $draft->fresh(),
                'saved_submission' => $body['data'],
            ]);
        });
    }
}
