<?php

namespace App\Http\Controllers;

use App\Models\GuestImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class GuestImageController extends Controller
{
    /**
     * Helper to resolve user name from input, current open shift, checkin tariff_by, auth user, or ADMIN
     */
    private function resolveShiftUserName($inputUserName = null, $phoneNo = null, $roomNo = null)
    {
        $uName = trim((string)$inputUserName);
        if (!empty($uName) && strtoupper($uName) !== 'SELF' && strtoupper($uName) !== 'N/A') {
            return $uName;
        }

        // 1. Check current open shift user
        $openShiftUser = \App\Models\Shift::where('status', 'Open')->latest()->value('user_name');
        if (!empty($openShiftUser)) {
            return trim($openShiftUser);
        }

        // 2. Check active CheckIn record for phone / room
        if (!empty($phoneNo) || !empty($roomNo)) {
            $ciQuery = \App\Models\CheckIn::query();
            if (!empty($phoneNo)) {
                $ciQuery->where(function($q) use ($phoneNo) {
                    $q->where('guest_phone_no', $phoneNo)
                      ->orWhere('booking_phone_no', $phoneNo);
                });
            }
            if (!empty($roomNo)) {
                $ciQuery->where('room_number', $roomNo);
            }
            $ciUser = $ciQuery->latest('id')->value('tariff_by');
            if (!empty($ciUser) && strtoupper(trim($ciUser)) !== 'SELF') {
                return trim($ciUser);
            }
        }

        // 3. Fallback to authenticated user name
        if (\Illuminate\Support\Facades\Auth::check()) {
            $authUser = \Illuminate\Support\Facades\Auth::user();
            if ($authUser && !empty($authUser->name)) {
                return trim($authUser->name);
            }
        }

        return 'ADMIN';
    }

    /**
     * Check if a phone number already has an active waiting or Checked-In record.
     */
    public function checkPhone(Request $request)
    {
        $phoneNo = trim((string)$request->query('phone_number', $request->query('phone', $request->query('phone_no', ''))));

        if (empty($phoneNo)) {
            return response()->json([
                'exists' => false,
                'message' => 'Phone number is required'
            ], 400);
        }

        // A guest still checked in with this phone (the stay's phone: check-in guest phone, else booking phone)
        // can't get a new ID upload; after check out the number is available again.
        $key = substr(preg_replace('/\D/', '', $phoneNo), -10);
        if (strlen($key) === 10) {
            $active = \App\Models\CheckIn::whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CHECKED-OUT', 'CHECKED_OUT', 'CHECKED OUT', 'CANCELLED', 'CANCELED'])
                ->where(fn ($w) => $w->where('guest_phone_no', 'LIKE', "%{$key}")->orWhere('booking_phone_no', 'LIKE', "%{$key}"))
                ->orderByDesc('id')
                ->get(['id', 'room_number', 'guest_phone_no', 'booking_phone_no'])
                ->first(function ($ci) use ($key) {
                    $p = preg_replace('/\D/', '', (string) ($ci->guest_phone_no ?: $ci->booking_phone_no));
                    return substr($p, -10) === $key;
                });
            if ($active) {
                return response()->json([
                    'exists' => true,
                    'success' => false,
                    'room_number' => (string) $active->room_number,
                    'message' => "Already checked in (Room {$active->room_number}). Images can be added after check out.",
                ], 200);
            }
        }

        return response()->json([
            'exists' => false,
            'message' => 'Phone number is available'
        ], 200);
    }

    /**
     * Get available rooms for ID proof upload (excluding rooms that already have active waiting/Checked-In ID proofs).
     */
    public function availableRoomsForUpload(Request $request)
    {
        // 1. Get base available rooms using RoomMasterController logic
        $roomMasterController = new \App\Http\Controllers\RoomMasterController();
        $baseRoomsResponse = $roomMasterController->availableRooms($request);
        $baseRoomsData = json_decode($baseRoomsResponse->getContent(), true) ?? [];

        // 2. Fetch all room numbers that currently have active/waiting GuestImage entries
        $activeGuestImages = GuestImage::whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT'])
            ->get();

        // An ID upload holds its room only while the guest is about to check in: a "waiting" upload of the last
        // 24 hours. A guest who did check in holds the room through the check-in itself (below). Old uploads that
        // never got a check-in (e.g. still "Checked-In" from days ago, or abandoned test entries) kept rooms
        // 602-609 out of this list for good.
        $holdSince = \Carbon\Carbon::now()->subHours(24);
        $occupiedRoomNumbers = [];
        foreach ($activeGuestImages as $gi) {
            if (empty($gi->room_number)) {
                continue;
            }
            if (strtolower(trim((string) $gi->status)) !== 'waiting' || \Carbon\Carbon::parse($gi->created_at)->lt($holdSince)) {
                continue;
            }

            // Verify if latest check-in FOR THIS SPECIFIC ROOM is checked out
            $roomToChk = (string)$gi->room_number;
            $itemTimeThreshold = date('Y-m-d H:i:s', strtotime($gi->created_at) - 3600);

            $latestCi = \App\Models\CheckIn::query()
                ->where('room_number', $roomToChk)
                ->where('created_at', '>=', $itemTimeThreshold)
                ->latest('id')
                ->first();

            if ($latestCi && in_array(strtoupper(trim($latestCi->status)), ['CHECKED-OUT', 'CHECKED_OUT', 'CHECKED OUT'])) {
                $gi->update(['status' => 'Checked-Out']);
            } else {
                $occupiedRoomNumbers[] = (string) $gi->room_number;
            }
        }

        // Rooms with a guest still checked in are not available, even when the calendar slot has ended
        // (e.g. checkout time 11:00 passed but the guest has not been checked out yet)
        $checkedInRooms = \App\Models\CheckIn::whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CHECKED-OUT', 'CHECKED_OUT', 'CHECKED OUT', 'CANCELLED'])
            ->pluck('room_number')
            ->map(fn ($r) => (string) $r)
            ->all();
        $occupiedRoomNumbers = array_unique(array_merge($occupiedRoomNumbers, $checkedInRooms));

        // 3. Filter out rooms that already have waiting/active ID proofs or a checked-in guest
        $filteredRooms = array_values(array_filter($baseRoomsData, function ($r) use ($occupiedRoomNumbers) {
            $rNum = (string) ($r['room_number'] ?? '');
            return !in_array($rNum, $occupiedRoomNumbers);
        }));

        return response()->json($filteredRooms);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = GuestImage::query();

        if ($request->filled('phone_number')) {
            $query->where('phone_number', trim($request->phone_number));
        }

        if ($request->filled('room_number')) {
            $query->where('room_number', trim($request->room_number));
        }

        if ($request->filled('company_name')) {
            $query->where('company_name', trim($request->company_name));
        }

        if ($request->filled('booking_id')) {
            $query->where('booking_id', trim($request->booking_id));
        }

        if ($request->filled('status')) {
            $query->where('status', trim($request->status));
        }

        // Filter by user_name / username / user
        if ($request->filled('user_name')) {
            $query->where('user_name', trim($request->user_name));
        } elseif ($request->filled('username')) {
            $query->where('user_name', trim($request->username));
        } elseif ($request->filled('user')) {
            $query->where('user_name', trim($request->user));
        }

        // Date filtering
        if ($request->filled('date')) {
            $query->whereDate('created_at', trim($request->date));
        } elseif ($request->filled('from_date') && $request->filled('to_date')) {
            $query->whereBetween('created_at', [
                trim($request->from_date) . ' 00:00:00',
                trim($request->to_date) . ' 23:59:59'
            ]);
        } elseif ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', trim($request->from_date));
        } elseif ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', trim($request->to_date));
        } elseif ($request->filled('today') && ($request->today === 'true' || $request->today === '1' || $request->today === 1)) {
            $query->whereDate('created_at', \Carbon\Carbon::today('Asia/Kolkata')->format('Y-m-d'));
        }

        // General search term filter
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('phone_number', 'LIKE', "%{$search}%")
                  ->orWhere('room_number', 'LIKE', "%{$search}%")
                  ->orWhere('guest_name', 'LIKE', "%{$search}%")
                  ->orWhere('company_name', 'LIKE', "%{$search}%")
                  ->orWhere('booking_id', 'LIKE', "%{$search}%")
                  ->orWhere('user_name', 'LIKE', "%{$search}%");
            });
        }

        $guestImages = $query->orderBy('created_at', 'desc')->get();
        
        $success = true;
        if ($request->filled('phone_number') || $request->filled('room_number')) {
            $latest = $guestImages->first();
            if ($latest) {
                $today = \Carbon\Carbon::now('Asia/Kolkata')->format('Y-m-d');
                $latestDate = \Carbon\Carbon::parse($latest->created_at)->setTimezone('Asia/Kolkata')->format('Y-m-d');
                
                $dateMatches = ($latestDate === $today);
                
                $roomMatches = true;
                if ($request->filled('room_number')) {
                    $roomMatches = (trim((string)$latest->room_number) === trim((string)$request->room_number));
                }

                $phoneMatches = true;
                if ($request->filled('phone_number')) {
                    $phoneMatches = (trim((string)$latest->phone_number) === trim((string)$request->phone_number));
                }

                $success = ($dateMatches && $roomMatches && $phoneMatches);
            } else {
                $success = false;
            }
        }

        // Auto-sync room_number, details and auto-fill user_name if missing
        $transformedData = $guestImages->map(function ($item) {
            $ci = null;
            $phoneToSearch = $item->phone_number;
            $bookingToSearch = $item->booking_id;
            $roomToSearch = $item->room_number;
            $itemDate = \Carbon\Carbon::parse($item->created_at)->setTimezone('Asia/Kolkata')->format('Y-m-d');
            $itemTimeThreshold = date('Y-m-d H:i:s', strtotime($item->created_at) - 3600);

            $forcedCkoStatus = false;
            // 1. Search CheckIn by room_number, booking_id, or phone_number
            if (!empty($roomToSearch) || !empty($phoneToSearch) || !empty($bookingToSearch)) {
                // First: Look for a CheckIn matching phone or booking_id for this room
                $ciMatchQuery = \App\Models\CheckIn::query();
                if (!empty($roomToSearch)) {
                    $ciMatchQuery->where('room_number', $roomToSearch);
                }

                if (!empty($phoneToSearch) && !empty($bookingToSearch)) {
                    $ciMatchQuery->where(function($q) use ($phoneToSearch, $bookingToSearch) {
                        $q->where('guest_phone_no', $phoneToSearch)
                          ->orWhere('booking_phone_no', $phoneToSearch)
                          ->orWhere('booking_id', $bookingToSearch);
                    });
                } elseif (!empty($phoneToSearch)) {
                    $ciMatchQuery->where(function($q) use ($phoneToSearch) {
                        $q->where('guest_phone_no', $phoneToSearch)
                          ->orWhere('booking_phone_no', $phoneToSearch);
                    });
                } elseif (!empty($bookingToSearch)) {
                    $ciMatchQuery->where('booking_id', $bookingToSearch);
                }

                $ci = (clone $ciMatchQuery)->where('created_at', '>=', $itemTimeThreshold)->latest('id')->first();

                // Second: If no phone/booking match found, inspect latest CheckIn for room_number
                if (!$ci && !empty($roomToSearch)) {
                    $latestRoomCi = \App\Models\CheckIn::where('room_number', $roomToSearch)
                        ->where('created_at', '>=', $itemTimeThreshold)
                        ->latest('id')
                        ->first();

                    if ($latestRoomCi) {
                        $latestCiStatusUpper = strtoupper(trim($latestRoomCi->status));
                        $isLatestCko = in_array($latestCiStatusUpper, ['CHECKED-OUT', 'CHECKED_OUT', 'CHECKED OUT']);

                        $ciPhone = $latestRoomCi->guest_phone_no ?? $latestRoomCi->booking_phone_no;
                        $ciTime = strtotime($latestRoomCi->created_at);
                        $giTime = strtotime($item->created_at);

                        $isDifferentGuestNewCi = ($ciTime > ($giTime + 300)) && (!empty($phoneToSearch) && $ciPhone !== $phoneToSearch);

                        $ci = $latestRoomCi;
                        if ($isLatestCko || $isDifferentGuestNewCi) {
                            $forcedCkoStatus = true;
                        }
                    }
                }
            }

            $res = null;
            if (!$ci && (!empty($bookingToSearch) || !empty($roomToSearch))) {
                $resQuery = \App\Models\Reservation::query()
                    ->whereNotIn('status', ['CANCELLED', 'Cancelled', 'CHECKED-OUT', 'Checked-Out', 'Completed', 'COMPLETED']);

                if (!empty($roomToSearch)) {
                    $res = (clone $resQuery)->where('room_number', $roomToSearch)->latest('id')->first();
                } elseif (!empty($bookingToSearch)) {
                    $res = (clone $resQuery)->where('booking_id', $bookingToSearch)->latest('id')->first();
                } else {
                    $res = null;
                }
            }

            // Resolve values
            $resolvedGuestName = $item->guest_name;
            $resolvedCompanyName = $item->company_name;
            $resolvedBookingId = $item->booking_id;
            $resolvedStatus = $item->status;
            $resolvedRoom = $item->room_number;

            if ($ci) {
                $ciStatus = ($forcedCkoStatus || in_array(strtoupper(trim($ci->status)), ['CHECKED-OUT', 'CHECKED_OUT', 'CHECKED OUT'])) ? 'Checked-Out' : 'Checked-In';
                $resolvedStatus = $ciStatus;
                $resolvedRoom = !empty($item->room_number) ? $item->room_number : ($ci->room_number ?: $resolvedRoom);
                $resolvedGuestName = !empty($item->guest_name) ? $item->guest_name : ($ci->check_in_guest_name ?: $ci->booking_guest_name);
                $resolvedCompanyName = !empty($item->company_name) ? $item->company_name : $ci->company_name;
                $resolvedBookingId = !empty($item->booking_id) ? $item->booking_id : $ci->booking_id;

                // Sync back to database if changed
                $item->update([
                    'room_number' => $resolvedRoom,
                    'guest_name' => $resolvedGuestName,
                    'company_name' => $resolvedCompanyName,
                    'booking_id' => $resolvedBookingId,
                    'status' => $resolvedStatus,
                ]);
            } elseif ($res) {
                $resolvedRoom = !empty($item->room_number) ? $item->room_number : ($res->room_number ?: $resolvedRoom);
                $resolvedGuestName = !empty($item->guest_name) ? $item->guest_name : $res->guest_name;
                $resolvedCompanyName = !empty($item->company_name) ? $item->company_name : $res->company_name;
                $resolvedBookingId = !empty($item->booking_id) ? $item->booking_id : $res->booking_id;
                $resStatusUpper = strtoupper(trim((string)$res->status));
                if (in_array($resStatusUpper, ['CHECKED-IN', 'CHECKED_IN', 'CHECKED IN'])) {
                    $resolvedStatus = 'Checked-In';
                } elseif (empty($resolvedStatus) || $resolvedStatus === 'Checked-Out') {
                    $resolvedStatus = 'waiting';
                }

                $item->update([
                    'room_number' => $resolvedRoom,
                    'guest_name' => $resolvedGuestName,
                    'company_name' => $resolvedCompanyName,
                    'booking_id' => $resolvedBookingId,
                    'status' => $resolvedStatus,
                ]);
            }

            $uName = $item->user_name;
            if (empty($uName)) {
                $uName = $this->resolveShiftUserName(null, $item->phone_number, $resolvedRoom);
                $item->update(['user_name' => $uName]);
            }

            $arr = $item->toArray();
            $arr['guest_name'] = $resolvedGuestName;
            $arr['company_name'] = $resolvedCompanyName;
            $arr['booking_id'] = $resolvedBookingId;
            $arr['status'] = $resolvedStatus;
            $arr['room_number'] = $resolvedRoom;
            $arr['user_name'] = $uName;
            $arr['username'] = $uName;
            // No of persons of the stay: adults (+ children) of the check-in, else the reservation's persons
            $arr['no_of_persons'] = $ci ? (int) $ci->no_of_guests : ($res ? (int) $res->no_of_persons : null);
            $arr['no_of_child'] = $ci ? (int) ($ci->child ?? 0) : 0;
            return $arr;
        });

        return response()->json([
            'success' => $success,
            'count' => $transformedData->count(),
            'data' => $transformedData
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'phone_number' => 'nullable|string',
            'room_number' => 'nullable|string',
            'guest_name' => 'nullable|string',
            'company_name' => 'nullable|string',
            'booking_id' => 'nullable|string',
            'status' => 'nullable|string',
            'user_name' => 'nullable|string',
            'username' => 'nullable|string',
            'user' => 'nullable|string',
            'images' => 'nullable|array',
            'images.*' => 'image|mimes:jpg,jpeg,png,gif|max:5120', // Up to 5MB per image
        ]);

        // Check if an active/waiting record already exists for this room_number, phone_number or booking_id
        $guestImage = null;
        $phoneInput = trim((string)$request->phone_number);
        $roomInput = trim((string)$request->room_number);
        $bookingInput = trim((string)$request->booking_id);

        if (!empty($roomInput) || !empty($phoneInput) || !empty($bookingInput)) {
            $candidateQuery = GuestImage::whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT']);
            $candidate = null;
            if (!empty($roomInput)) {
                $candidate = (clone $candidateQuery)->where('room_number', $roomInput)->latest('id')->first();
            }
            if (!$candidate && !empty($bookingInput)) {
                $candidate = (clone $candidateQuery)->where('booking_id', $bookingInput)->latest('id')->first();
            }

            if ($candidate) {
                $candidateRoom = (string)$candidate->room_number;
                if (!empty($roomInput) && !empty($candidateRoom) && $roomInput !== $candidateRoom) {
                    $candidate = null;
                }
            }

            if ($candidate) {
                $roomToChk = $candidate->room_number ?: $roomInput;
                $bookingToChk = $candidate->booking_id ?: $bookingInput;
                $itemTimeThreshold = date('Y-m-d H:i:s', strtotime($candidate->created_at) - 3600);

                $latestCi = \App\Models\CheckIn::query()
                    ->where(function($q) use ($roomToChk, $bookingToChk) {
                        if (!empty($roomToChk)) {
                            $q->where('room_number', $roomToChk);
                        }
                        if (!empty($bookingToChk)) {
                            $q->orWhere('booking_id', $bookingToChk);
                        }
                    })
                    ->where('created_at', '>=', $itemTimeThreshold)
                    ->latest('id')
                    ->first();

                $isCiCheckedOut = $latestCi && in_array(strtoupper(trim($latestCi->status)), ['CHECKED-OUT', 'CHECKED_OUT', 'CHECKED OUT']);

                $activeRes = \App\Models\Reservation::query()
                    ->where(function($q) use ($roomToChk, $bookingToChk) {
                        if (!empty($roomToChk)) $q->where('room_number', $roomToChk);
                        if (!empty($bookingToChk)) $q->orWhere('booking_id', $bookingToChk);
                    })
                    ->whereNotIn('status', ['CANCELLED', 'Cancelled', 'CHECKED-OUT', 'Checked-Out', 'Completed', 'COMPLETED'])
                    ->latest('id')
                    ->first();

                if ($isCiCheckedOut || (!$latestCi && !$activeRes && (time() - strtotime($candidate->created_at)) > 43200)) {
                    $candidate->update(['status' => 'Checked-Out']);
                    $candidate = null;
                } else {
                    $guestImage = $candidate;
                }
            }
        }

        $imagePaths = [];

        // Support existing_images passed in payload (JSON string or array)
        if ($request->has('existing_images')) {
            $existing = $request->input('existing_images');
            if (is_string($existing)) {
                $existing = json_decode($existing, true);
            }
            if (is_array($existing)) {
                $imagePaths = array_merge($imagePaths, array_values($existing));
            }
        }

        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $file) {
                $filename = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
                // Saving to public disk
                $path = $file->storeAs('guest_images', $filename, 'public');
                $imagePaths[] = $path;
            }
        }

        // Remove duplicate image paths from array
        $imagePaths = array_values(array_unique($imagePaths));

        // Auto-detect active check-in for status and room_number sync
        $activeCheckIn = null;
        $phoneToSearch = $request->phone_number;
        $roomInputStr = $request->filled('room_number') ? trim((string)$request->room_number) : null;

        $ciActiveQuery = \App\Models\CheckIn::query()
            ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT']);

        if (!empty($roomInputStr)) {
            $activeCheckIn = (clone $ciActiveQuery)->where('room_number', $roomInputStr)->latest('id')->first();
        } elseif (!empty($bookingInput)) {
            $activeCheckIn = (clone $ciActiveQuery)->where('booking_id', $bookingInput)->latest('id')->first();
        }

        $determinedStatus = $request->status;
        if (empty($determinedStatus) || $determinedStatus === 'waiting') {
            if ($activeCheckIn) {
                $determinedStatus = 'Checked-In';
            }
        }
        $determinedStatus = $determinedStatus ?? ($guestImage ? $guestImage->status : 'waiting');
        $determinedRoom = $roomInputStr ?? ($guestImage ? $guestImage->room_number : ($activeCheckIn ? $activeCheckIn->room_number : null));

        $isSameRoomCandidate = $guestImage && ((string)$guestImage->room_number === (string)$determinedRoom);

        $determinedGuestName = $request->filled('guest_name') ? trim((string)$request->guest_name) : ($isSameRoomCandidate ? $guestImage->guest_name : ($activeCheckIn ? ($activeCheckIn->check_in_guest_name ?? $activeCheckIn->booking_guest_name) : null));
        $determinedCompany = $request->filled('company_name') ? trim((string)$request->company_name) : ($isSameRoomCandidate ? $guestImage->company_name : ($activeCheckIn ? $activeCheckIn->company_name : null));
        $determinedBookingId = $request->filled('booking_id') ? trim((string)$request->booking_id) : ($isSameRoomCandidate ? $guestImage->booking_id : ($activeCheckIn ? $activeCheckIn->booking_id : null));

        // Resolve current shift user name
        $inputUserName = $request->user_name ?? $request->username ?? $request->user ?? ($guestImage ? $guestImage->user_name : null);
        $determinedUserName = $this->resolveShiftUserName($inputUserName, $phoneToSearch, $determinedRoom);

        if ($activeCheckIn) {
            $activeCheckIn->update(['guest_images' => $imagePaths]);
        }

        if ($guestImage) {
            $existingImgs = $guestImage->images ?? [];
            if (is_string($existingImgs)) {
                $existingImgs = json_decode($existingImgs, true) ?? [];
            }
            if (!is_array($existingImgs)) {
                $existingImgs = [];
            }
            $mergedImages = array_values(array_unique(array_merge($existingImgs, $imagePaths)));

            $upData = [
                'phone_number' => $request->filled('phone_number') ? trim((string)$request->phone_number) : $guestImage->phone_number,
                'room_number' => $determinedRoom,
                'guest_name' => $determinedGuestName,
                'company_name' => $determinedCompany,
                'booking_id' => $determinedBookingId,
                'status' => $determinedStatus,
                'user_name' => $determinedUserName,
                'images' => $mergedImages,
            ];
            if ($request->has('created_at') && !empty($request->input('created_at'))) {
                $upData['created_at'] = date('Y-m-d H:i:s', strtotime($request->input('created_at')));
            }
            $guestImage->update($upData);
            $guestImage->refresh();
        } else {
            $crData = [
                'phone_number' => $request->phone_number,
                'room_number' => $determinedRoom,
                'guest_name' => $determinedGuestName,
                'company_name' => $determinedCompany,
                'booking_id' => $determinedBookingId,
                'status' => $determinedStatus,
                'user_name' => $determinedUserName,
                'images' => $imagePaths,
            ];
            if ($request->has('created_at') && !empty($request->input('created_at'))) {
                $crData['created_at'] = date('Y-m-d H:i:s', strtotime($request->input('created_at')));
            }
            $guestImage = GuestImage::create($crData);
            $guestImage->refresh();
        }

        $responseData = $guestImage->toArray();
        $responseData['user_name'] = $guestImage->user_name;
        $responseData['username'] = $guestImage->user_name;

        return response()->json([
            'success' => true,
            'message' => 'Record created successfully',
            'data' => $responseData
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        $guestImage = GuestImage::find($id);

        if (!$guestImage) {
            return response()->json(['message' => 'Record not found'], 404);
        }

        if (empty($guestImage->user_name)) {
            $uName = $this->resolveShiftUserName(null, $guestImage->phone_number, $guestImage->room_number);
            $guestImage->update(['user_name' => $uName]);
        }

        $responseData = $guestImage->toArray();
        $responseData['user_name'] = $guestImage->user_name;
        $responseData['username'] = $guestImage->user_name;

        return response()->json($responseData);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        $guestImage = GuestImage::find($id);

        if (!$guestImage) {
            return response()->json([
                'message' => 'Record not found'
            ], 404);
        }

        $request->validate([
            'phone_number' => 'nullable|string',
            'room_number' => 'nullable|string',
            'status' => 'nullable|string',
            'user_name' => 'nullable|string',
            'username' => 'nullable|string',
            'user' => 'nullable|string',
            'created_at' => 'nullable|string',
            'images' => 'nullable',
            'images.*' => 'image|mimes:jpg,jpeg,png,gif|max:5120',
        ]);

        $existingImages = $guestImage->images ?? [];
        if (is_string($existingImages)) {
            $existingImages = json_decode($existingImages, true) ?? [];
        }
        if (!is_array($existingImages)) {
            $existingImages = [];
        }

        // If client explicitly provided existing_images array to keep specific old images
        if ($request->has('existing_images')) {
            $kept = $request->input('existing_images');
            if (is_string($kept)) {
                $kept = json_decode($kept, true);
            }
            if (is_array($kept)) {
                $existingImages = array_values($kept);
            }
        }

        $imagePaths = $existingImages;

        // NEW IMAGES - Append to existing image paths
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $file) {
                $filename = time().'_'.uniqid().'.'.$file->getClientOriginalExtension();

                $path = $file->storeAs(
                    'guest_images',
                    $filename,
                    'public'
                );

                $imagePaths[] = $path;
            }
        }

        // Remove duplicate image paths from array
        $imagePaths = array_values(array_unique($imagePaths));

        $phoneToSearch = $request->phone_number ?? $guestImage->phone_number;
        $roomToSearch = $request->room_number ?? $guestImage->room_number;
        $bookingToSearch = $request->booking_id ?? $guestImage->booking_id;
        $activeCheckIn = null;

        $ciActiveQuery = \App\Models\CheckIn::query()
            ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT']);

        if (!empty($roomToSearch)) {
            $activeCheckIn = (clone $ciActiveQuery)->where('room_number', $roomToSearch)->latest('id')->first();
        } elseif (!empty($bookingToSearch)) {
            $activeCheckIn = (clone $ciActiveQuery)->where('booking_id', $bookingToSearch)->latest('id')->first();
        }

        $determinedStatus = $request->filled('status') ? trim((string)$request->status) : $guestImage->status;
        if (empty($determinedStatus) || $determinedStatus === 'waiting') {
            if ($activeCheckIn) {
                $determinedStatus = 'Checked-In';
            }
        }
        $determinedRoom = $request->filled('room_number') ? trim((string)$request->room_number) : ($activeCheckIn ? $activeCheckIn->room_number : $guestImage->room_number);
        $determinedGuestName = $request->filled('guest_name') ? trim((string)$request->guest_name) : ($activeCheckIn ? ($activeCheckIn->check_in_guest_name ?? $activeCheckIn->booking_guest_name) : $guestImage->guest_name);
        $determinedCompany = $request->filled('company_name') ? trim((string)$request->company_name) : ($activeCheckIn ? $activeCheckIn->company_name : $guestImage->company_name);
        $determinedBookingId = $request->filled('booking_id') ? trim((string)$request->booking_id) : ($activeCheckIn ? $activeCheckIn->booking_id : $guestImage->booking_id);

        // Resolve current shift user name
        $inputUserName = $request->user_name ?? $request->username ?? $request->user ?? $guestImage->user_name;
        $determinedUserName = $this->resolveShiftUserName($inputUserName, $phoneToSearch, $determinedRoom);

        if ($activeCheckIn) {
            $activeCheckIn->update(['guest_images' => $imagePaths]);
        }

        $updateData = [
            'phone_number' => $phoneToSearch,
            'room_number' => $determinedRoom,
            'guest_name' => $determinedGuestName,
            'company_name' => $determinedCompany,
            'booking_id' => $determinedBookingId,
            'status' => $determinedStatus,
            'user_name' => $determinedUserName,
            'images' => $imagePaths,
        ];

        if ($request->has('created_at') && !empty($request->input('created_at'))) {
            $updateData['created_at'] = date('Y-m-d H:i:s', strtotime($request->input('created_at')));
        }

        $guestImage->update($updateData);
        $guestImage->refresh();

        $responseData = $guestImage->toArray();
        $responseData['user_name'] = $guestImage->user_name;
        $responseData['username'] = $guestImage->user_name;

        return response()->json([
            'message' => 'Record updated successfully',
            'data' => $responseData
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $guestImage = GuestImage::find($id);

        if (!$guestImage) {
            return response()->json(['message' => 'Record not found'], 404);
        }

        $guestImage->delete();

        return response()->json(['message' => 'Record deleted successfully']);
    }
}
