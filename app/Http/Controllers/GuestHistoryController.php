<?php

namespace App\Http\Controllers;

use App\Models\CheckIn;
use App\Models\GuestImage;
use App\Models\GuestVisitImport;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Customer Visits History (top bar search): find a guest by name / phone and list every stay with ID proofs.
 * A guest is identified by phone (last 10 digits), so "+91 94924..." and "94924..." are the same guest.
 */
class GuestHistoryController extends Controller
{
    private const CLOSED_OUT = ['CANCELLED', 'CANCELED'];

    private static function phoneKey($phone): string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    private static function stayPhone(CheckIn $ci): string
    {
        return self::phoneKey($ci->guest_phone_no ?: $ci->booking_phone_no);
    }

    private static function stayName(CheckIn $ci): string
    {
        return strtoupper(trim((string) ($ci->check_in_guest_name ?: $ci->booking_guest_name)));
    }

    /**
     * GET /api/guests/search?q=  → [{ label: "NAME - PHONE", guest_name, phone_no, visits, last_visit }]
     */
    public function search(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        if ($q === '') {
            return response()->json([]);
        }
        $digits = preg_replace('/\D/', '', $q);
        // 1-2 characters: names / numbers STARTING with them (a word start), so "T" lists T... guests, not every
        // name containing a t. 3+ characters: anywhere in the name / phone.
        $short = mb_strlen($q) < 3;

        $stays = CheckIn::whereNotIn(\DB::raw('UPPER(status)'), self::CLOSED_OUT)
            ->where(function ($w) use ($q, $digits, $short) {
                foreach (['check_in_guest_name', 'booking_guest_name'] as $col) {
                    if ($short) {
                        $w->orWhere($col, 'LIKE', "{$q}%")->orWhere($col, 'LIKE', "% {$q}%");
                    } else {
                        $w->orWhere($col, 'LIKE', "%{$q}%");
                    }
                }
                if ($digits !== '' && $digits === preg_replace('/\s+/', '', $q)) {
                    $pattern = $short ? "{$digits}%" : "%{$digits}%";
                    $w->orWhere('guest_phone_no', 'LIKE', $pattern)
                      ->orWhere('booking_phone_no', 'LIKE', $pattern);
                }
            })
            ->orderByDesc('check_in_date')->orderByDesc('id')
            ->limit(500)
            ->get();

        $guests = [];
        foreach ($stays as $ci) {
            $key = self::stayPhone($ci) ?: ('NAME:' . self::stayName($ci));
            if (!isset($guests[$key])) {
                // newest stay first, so this is the guest's latest name
                $guests[$key] = [
                    'guest_name' => self::stayName($ci),
                    'phone_no' => self::stayPhone($ci),
                    'last_visit' => $ci->check_in_date ? Carbon::parse($ci->check_in_date)->format('d-m-Y') : '',
                ];
            }
        }

        // Guests found only in the uploaded old data (Excel)
        $imports = GuestVisitImport::where(function ($w) use ($q, $digits, $short) {
                $w->where('guest_name', 'LIKE', $short ? "{$q}%" : "%{$q}%");
                if ($short) {
                    $w->orWhere('guest_name', 'LIKE', "% {$q}%");
                }
                if ($digits !== '' && $digits === preg_replace('/\s+/', '', $q)) {
                    $w->orWhere('phone_key', 'LIKE', $short ? "{$digits}%" : "%{$digits}%");
                }
            })
            ->orderByDesc('check_in_date')->orderByDesc('id')->limit(200)->get();
        foreach ($imports as $im) {
            if ($im->phone_key !== '' && !isset($guests[$im->phone_key])) {
                $guests[$im->phone_key] = [
                    'guest_name' => strtoupper(trim((string) $im->guest_name)),
                    'phone_no' => $im->phone_key,
                    'last_visit' => $im->check_in_date ? $im->check_in_date->format('d-m-Y') : '',
                ];
            }
        }

        // visit count = all stays of that phone (not only the ones matching the typed text)
        $result = [];
        foreach (array_slice($guests, 0, 10, true) as $g) {
            $g['visits'] = $g['phone_no'] !== ''
                ? $this->staysForPhone($g['phone_no'])->count() + GuestVisitImport::where('phone_key', $g['phone_no'])->count()
                : 1;
            $g['label'] = trim($g['guest_name'] . ($g['phone_no'] !== '' ? ' - ' . $g['phone_no'] : ''));
            $result[] = $g;
        }
        return response()->json($result);
    }

    private function staysForPhone(string $phoneKey)
    {
        return CheckIn::whereNotIn(\DB::raw('UPPER(status)'), self::CLOSED_OUT)
            ->where(function ($w) use ($phoneKey) {
                $w->where('guest_phone_no', 'LIKE', "%{$phoneKey}")
                  ->orWhere(function ($b) use ($phoneKey) {
                      $b->where(function ($e) {
                          $e->whereNull('guest_phone_no')->orWhere('guest_phone_no', '');
                      })->where('booking_phone_no', 'LIKE', "%{$phoneKey}");
                  });
            })
            ->get()
            ->filter(fn ($ci) => self::stayPhone($ci) === $phoneKey);
    }

    /**
     * GET /api/guests/last-details?phone=  → { id_proof_type, id_proof_no, visiting_purpose, guest_name, state, district_name, address } for the Check In / Reservation page:
     * from the newest earlier stay (booking or guest phone matches) / uploaded old visit that has each value.
     */
    public function lastDetails(Request $request)
    {
        $phoneKey = self::phoneKey($request->input('phone', ''));
        $out = ['id_proof_type' => '', 'id_proof_no' => '', 'visiting_purpose' => ''];
        if (strlen($phoneKey) !== 10) {
            return response()->json($out + ['guest_name' => '']);
        }

        $stays = CheckIn::whereNotIn(\DB::raw('UPPER(status)'), self::CLOSED_OUT)
            ->where(fn ($w) => $w->where('booking_phone_no', 'LIKE', "%{$phoneKey}")->orWhere('guest_phone_no', 'LIKE', "%{$phoneKey}"))
            ->orderByDesc('check_in_date')->orderByDesc('id')->limit(50)
            ->get(['booking_phone_no', 'guest_phone_no', 'booking_guest_name', 'check_in_guest_name', 'id_proof_type', 'id_proof_no', 'visiting_purpose', 'state', 'district_name', 'address'])
            ->filter(fn ($ci) => self::phoneKey($ci->booking_phone_no) === $phoneKey || self::phoneKey($ci->guest_phone_no) === $phoneKey);
        $imports = GuestVisitImport::where('phone_key', $phoneKey)->orderByDesc('check_in_date')->limit(50)
            ->get(['guest_name', 'id_proof_type', 'id_proof_no', 'visiting_purpose']);

        // Name that goes with this phone (Reservation page): the booking guest's or the checked-in guest's,
        // whichever of the two the number belongs to; else an uploaded old visit; else a booking that never checked in
        $name = $stays->map(function ($ci) use ($phoneKey) {
            $names = [$ci->check_in_guest_name, $ci->booking_guest_name];
            if (self::phoneKey($ci->guest_phone_no) !== $phoneKey) {
                $names = array_reverse($names);
            }
            return trim((string) $names[0]) ?: trim((string) $names[1]);
        })->concat($imports->map(fn ($i) => trim((string) $i->guest_name)))->first(fn ($n) => $n !== '');
        $name = $name ?: \App\Models\Reservation::where('phone_no', 'LIKE', "%{$phoneKey}")->orderByDesc('id')->value('guest_name');

        foreach ($stays->concat($imports) as $row) {
            foreach (array_keys($out) as $k) {
                $v = trim((string) ($row->{$k} ?? ''));
                if ($out[$k] === '' && $v !== '') {
                    $out[$k] = $k === 'id_proof_no' ? $v : strtoupper($v);
                }
            }
        }

        // State and City come together from the newest stay that has a state; Address only from a stay at that same place
        $up = fn ($v) => strtoupper(trim((string) $v));
        $place = $stays->first(fn ($ci) => $up($ci->state) !== '');
        $state = $up($place->state ?? '');
        $city = $up($place->district_name ?? '');
        $home = $stays->first(fn ($ci) => $up($ci->address) !== '' && $up($ci->state) === $state && $up($ci->district_name) === $city);

        return response()->json($out + [
            'guest_name' => $up($name),
            'state' => $state,
            'district_name' => $city,
            'address' => $up($home->address ?? ''),
        ]);
    }

    /**
     * GET /api/guests/history?phone=  → { guest_name, phone_no, summary, visits: [... , id_proofs: [paths]] }
     */
    public function history(Request $request)
    {
        $phoneKey = self::phoneKey($request->input('phone', ''));
        if (strlen($phoneKey) < 6) {
            return response()->json(['message' => 'Phone number is required'], 422);
        }

        $stays = $this->staysForPhone($phoneKey)
            ->sortByDesc(fn ($ci) => (Carbon::parse($ci->check_in_date ?? $ci->created_at)->format('Y-m-d')) . sprintf('%010d', $ci->id))
            ->values();

        // ID proof uploads of this phone, newest first (used when a stay has no photos of its own)
        $uploads = GuestImage::where('phone_number', 'LIKE', "%{$phoneKey}")->orderByDesc('id')->get()
            ->filter(fn ($g) => self::phoneKey($g->phone_number) === $phoneKey && !empty($g->images))
            ->values();

        $visits = $stays->map(function (CheckIn $ci) use ($uploads) {
            $proofs = is_array($ci->guest_images) ? array_values(array_filter($ci->guest_images)) : [];
            if (empty($proofs) && !empty($ci->booking_id)) {
                $match = $uploads->first(fn ($g) => strtoupper(trim((string) $g->booking_id)) === strtoupper(trim((string) $ci->booking_id)));
                $proofs = $match ? array_values($match->images) : [];
            }
            if (empty($proofs) && $uploads->isNotEmpty()) {
                // nearest upload made on or before this stay's check-out
                $until = Carbon::parse($ci->check_out_date ?? $ci->updated_at)->endOfDay();
                $match = $uploads->first(fn ($g) => Carbon::parse($g->created_at)->lte($until));
                $proofs = $match ? array_values($match->images) : [];
            }

            $status = strtoupper((string) $ci->status);
            return [
                'check_in_id' => $ci->id,
                'room_no' => (string) $ci->room_number,
                'company_name' => $ci->company_name ?: 'WALKIN',
                'booking_id' => (string) ($ci->booking_id ?? ''),
                'guest_name' => strtoupper((string) ($ci->check_in_guest_name ?: $ci->booking_guest_name)),
                'check_in' => $ci->check_in_date ? Carbon::parse($ci->check_in_date)->format('d-m-Y') : '',
                'check_out' => $ci->check_out_date ? Carbon::parse($ci->check_out_date)->format('d-m-Y') : '',
                'visiting_purpose' => strtoupper((string) ($ci->visiting_purpose ?? '')),
                // check_ins stores these two swapped (booking_type = "CLASSIC AC"); shown like the room chart
                'booking_type' => strtoupper((string) ($ci->room_type ?? '')),
                'room_type' => strtoupper((string) ($ci->booking_type ?? '')),
                'ep_cp' => strtoupper((string) ($ci->ep_cp_plan ?? '')),
                'oneday_rate' => round((float) $ci->room_charges, 2),
                'nights' => (int) ($ci->no_of_nights ?: 1),
                'gross' => round((float) $ci->total_gross, 2),
                'id_proof_type' => strtoupper((string) ($ci->id_proof_type ?? '')),
                'id_proof_no' => (string) ($ci->id_proof_no ?? ''),
                'phone_no' => self::stayPhone($ci),
                'is_checked_in' => !in_array($status, ['CHECKED-OUT', 'CHECKED_OUT']),
                'id_proofs' => $proofs,
                'sort_key' => (Carbon::parse($ci->check_in_date ?? $ci->created_at)->format('Y-m-d')) . sprintf('%010d', $ci->id),
            ];
        });

        // Old visits uploaded from Excel
        $imported = GuestVisitImport::where('phone_key', $phoneKey)->get();
        $visits = $visits->concat($imported->map(fn (GuestVisitImport $im) => [
            'check_in_id' => null,
            'import_id' => $im->id,
            'is_imported' => true,
            'room_no' => (string) $im->room_no,
            'company_name' => $im->company_name ?: 'WALKIN',
            'booking_id' => (string) ($im->booking_id ?? ''),
            'guest_name' => strtoupper((string) $im->guest_name),
            'check_in' => $im->check_in_date ? $im->check_in_date->format('d-m-Y') : '',
            'check_out' => $im->check_out_date ? $im->check_out_date->format('d-m-Y') : '',
            'visiting_purpose' => strtoupper((string) $im->visiting_purpose),
            'booking_type' => strtoupper((string) $im->booking_type),
            'room_type' => strtoupper((string) $im->room_type),
            'ep_cp' => strtoupper((string) $im->ep_cp),
            'oneday_rate' => round((float) $im->oneday_rate, 2),
            'nights' => (int) ($im->nights ?: 1),
            'gross' => round((float) $im->gross, 2),
            'id_proof_type' => strtoupper((string) ($im->id_proof_type ?? '')),
            'id_proof_no' => (string) ($im->id_proof_no ?? ''),
            'phone_no' => (string) ($im->phone_no ?: $im->phone_key),
            'is_checked_in' => false,
            'id_proofs' => [],
            'sort_key' => ($im->check_in_date ? $im->check_in_date->format('Y-m-d') : '0000-00-00') . '0000000000',
        ]))->sortByDesc('sort_key')->values()->map(function ($v) {
            unset($v['sort_key']);
            return $v;
        });

        $latest = $stays->first();
        $latestImport = $imported->sortByDesc('check_in_date')->first();
        return response()->json([
            'guest_name' => $latest ? self::stayName($latest) : strtoupper((string) ($latestImport->guest_name ?? '')),
            'phone_no' => $phoneKey,
            'summary' => [
                'total_visits' => $visits->count(),
                'total_nights' => $visits->sum('nights'),
                'total_amount' => round($visits->sum('gross'), 2),
                'last_visit' => $visits->first()['check_in'] ?? '',
            ],
            'visits' => $visits,
        ]);
    }

    /** Excel column headings (template, in this order) and the other names accepted for each. */
    private const IMPORT_COLUMNS = [
        'guest_name' => ['GUEST NAME', 'NAME', 'GUEST', 'CUSTOMER NAME'],
        'room_no' => ['ROOM NO', 'ROOM', 'ROOM NUMBER'],
        'company_name' => ['COMPANY NAME', 'COMPANY'],
        'booking_id' => ['BOOKING ID', 'BOOKING NO'],
        'check_in_date' => ['CHECK IN', 'CHECK IN DATE', 'CHECKIN', 'CH-IN DT', 'CH IN DATE', 'ARRIVAL'],
        'check_out_date' => ['CHECK OUT', 'CHECK OUT DATE', 'CHECKOUT', 'CH-OUT DT', 'CH OUT DATE', 'DEPARTURE'],
        'visiting_purpose' => ['VISITING PURPOSE', 'PURPOSE', 'PURPOSE OF VISIT'],
        'booking_type' => ['BOOKING TYPE', 'STAY TYPE'],
        'room_type' => ['ROOM TYPE', 'ROOM CATEGORY'],
        'ep_cp' => ['EP / CP', 'EP/CP', 'EP CP', 'FOOD PLAN', 'PLAN'],
        'oneday_rate' => ['ONEDAY RATE', 'ONE DAY RATE', 'RATE', 'ROOM RATE', 'TARIFF'],
        'nights' => ['NIGHTS', 'NO OF NIGHTS', 'DAYS'],
        'gross' => ['GROSS', 'GROSS AMT', 'GROSS AMOUNT', 'TOTAL', 'AMOUNT', 'TOTAL AMOUNT'],
        'id_proof_type' => ['ID PROOF TYPE', 'ID TYPE', 'PROOF TYPE', 'ID PROOF'],
        'id_proof_no' => ['ID PROOF NO', 'ID NO', 'PROOF NO', 'ID PROOF NUMBER', 'ID NUMBER', 'AADHAR NO', 'AADHAAR NO'],
        'phone_no' => ['PHONE NO', 'PHONE', 'MOBILE', 'MOBILE NO', 'PHONE NUMBER', 'CONTACT NO'],
    ];

    private static function normHead($h): string
    {
        return preg_replace('/\s+/', ' ', strtoupper(trim(str_replace(['_', '.', ':'], ' ', (string) $h))));
    }

    private static function parseDate($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {
            return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $v)->format('Y-m-d');
        }
        $s = trim((string) $v);
        $s = preg_replace('/\s+\d{1,2}:\d{2}(:\d{2})?(\s*[AP]M)?$/i', '', $s); // drop a time part
        foreach (['d-m-Y', 'd/m/Y', 'd.m.Y', 'Y-m-d', 'Y/m/d', 'd-m-y', 'd/m/y', 'd-M-Y', 'd M Y', 'd-M-y'] as $f) {
            try {
                $d = Carbon::createFromFormat('!' . $f, $s);
                if ($d && $d->format($f) === $s || ($d && $d->year > 1990 && $d->year < 2100)) {
                    return $d->format('Y-m-d');
                }
            } catch (\Throwable $e) {
            }
        }
        return null;
    }

    private static function amount($v): float
    {
        return round((float) preg_replace('/[^\d.\-]/', '', (string) $v), 2);
    }

    /**
     * POST /api/guests/history-import (file: .xlsx / .xls / .csv) → old guest visits saved for Customer Visits History.
     * First row = headings (see IMPORT_COLUMNS). Needs Phone No and Check In on each row; a row already uploaded
     * (same phone + check in + room) is skipped.
     */
    public function import(Request $request)
    {
        $request->validate(['file' => 'required|file|max:10240|mimes:xlsx,xls,csv,txt']);
        $file = $request->file('file');

        try {
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file->getRealPath())->getActiveSheet();
            $rows = $sheet->toArray(null, true, false, false);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Could not read the Excel file: ' . $e->getMessage()], 422);
        }

        // Heading row: the first row (in the top 10) that names a Phone column
        $map = null;
        $headIdx = null;
        foreach (array_slice($rows, 0, 10, true) as $idx => $row) {
            $m = [];
            foreach ($row as $col => $h) {
                $h = self::normHead($h);
                foreach (self::IMPORT_COLUMNS as $field => $names) {
                    if (!isset($m[$field]) && in_array($h, $names, true)) {
                        $m[$field] = $col;
                    }
                }
            }
            if (isset($m['phone_no'])) {
                $map = $m;
                $headIdx = $idx;
                break;
            }
        }
        if ($map === null) {
            return response()->json(['message' => 'Heading row not found. The sheet needs a "Phone No" column (download the TEMPLATE).'], 422);
        }
        if (!isset($map['check_in_date'])) {
            return response()->json(['message' => 'A "Check In" column is required (download the TEMPLATE).'], 422);
        }

        $user = $request->user();
        $userName = $user?->name ?? $user?->username;
        $imported = 0;
        $skipped = 0;
        $errors = [];

        foreach ($rows as $idx => $row) {
            if ($idx <= $headIdx) {
                continue;
            }
            $get = fn ($f) => isset($map[$f]) ? trim((string) ($row[$map[$f]] ?? '')) : '';
            $rowNo = $idx + 1;
            if (implode('', array_map(fn ($c) => trim((string) $c), $row)) === '') {
                continue; // empty row
            }

            $phoneKey = self::phoneKey($get('phone_no'));
            $checkIn = self::parseDate(isset($map['check_in_date']) ? ($row[$map['check_in_date']] ?? null) : null);
            if (strlen($phoneKey) < 6) {
                $errors[] = "Row {$rowNo}: phone number missing / wrong";
                continue;
            }
            if (!$checkIn) {
                $errors[] = "Row {$rowNo}: check in date missing / wrong";
                continue;
            }
            $checkOut = self::parseDate(isset($map['check_out_date']) ? ($row[$map['check_out_date']] ?? null) : null);
            $nights = (int) self::amount($get('nights'));
            if ($nights <= 0) {
                $nights = $checkOut ? max(1, Carbon::parse($checkIn)->diffInDays(Carbon::parse($checkOut))) : 1;
            }
            $roomNo = $get('room_no');

            // already uploaded, or a real stay in the system (e.g. a DOWNLOAD file uploaded back)
            $exists = GuestVisitImport::where('phone_key', $phoneKey)->whereDate('check_in_date', $checkIn)
                ->where('room_no', $roomNo)->exists()
                || CheckIn::whereNotIn(\DB::raw('UPPER(status)'), self::CLOSED_OUT)
                    ->whereDate('check_in_date', $checkIn)->where('room_number', $roomNo)
                    ->where(fn ($w) => $w->where('guest_phone_no', 'LIKE', "%{$phoneKey}")->orWhere('booking_phone_no', 'LIKE', "%{$phoneKey}"))
                    ->get()->contains(fn ($ci) => self::stayPhone($ci) === $phoneKey);
            if ($exists) {
                $skipped++;
                continue;
            }

            GuestVisitImport::create([
                'guest_name' => strtoupper($get('guest_name')),
                'phone_no' => $get('phone_no'),
                'phone_key' => $phoneKey,
                'room_no' => $roomNo,
                'company_name' => strtoupper($get('company_name')) ?: 'WALKIN',
                'booking_id' => $get('booking_id'),
                'check_in_date' => $checkIn,
                'check_out_date' => $checkOut,
                'visiting_purpose' => strtoupper($get('visiting_purpose')),
                'booking_type' => strtoupper($get('booking_type')),
                'room_type' => strtoupper($get('room_type')),
                'ep_cp' => strtoupper($get('ep_cp')),
                'oneday_rate' => self::amount($get('oneday_rate')),
                'nights' => $nights,
                'gross' => self::amount($get('gross')),
                'id_proof_type' => strtoupper($get('id_proof_type')) ?: null,
                'id_proof_no' => $get('id_proof_no') ?: null,
                'source_file' => $file->getClientOriginalName(),
                'uploaded_by' => $userName,
            ]);
            $imported++;
        }

        return response()->json([
            'message' => "{$imported} visit(s) uploaded" . ($skipped ? ", {$skipped} already uploaded (skipped)" : '') . (count($errors) ? ', ' . count($errors) . ' row(s) with errors' : ''),
            'imported' => $imported,
            'skipped' => $skipped,
            'errors' => array_slice($errors, 0, 50),
        ]);
    }

    /** GET /api/guests/history-import/template → the Excel template (headings only, no sample data to upload by mistake). */
    public function importTemplate()
    {
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $ws = $book->getActiveSheet();
        $ws->setTitle('Guest Visits');
        $heads = array_map(fn ($names) => $names[0], self::IMPORT_COLUMNS);
        $ws->fromArray([array_values($heads)], null, 'A1');
        // Same order as the screen: Guest Name, Room No, ... Gross (A-M), ID Proof Type (N), ID Proof No (O), Phone No (P)
        foreach (['D', 'E', 'F', 'O', 'P'] as $c) {
            $ws->getStyle("{$c}2:{$c}5000")->getNumberFormat()->setFormatCode('@'); // booking id / dates / id no / phone as text
        }
        $ws->getStyle('A1:P1')->getFont()->setBold(true);
        foreach (range('A', 'P') as $c) {
            $ws->getColumnDimension($c)->setAutoSize(true);
        }

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book);
        return response()->streamDownload(fn () => $writer->save('php://output'), 'guest_visits_template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * GET /api/guests/history-export[?phone=] → all visits (stays + uploaded old visits) as Excel, in the TEMPLATE
     * column order, so the file can be uploaded again. With phone: only that guest.
     * Built into a temp file first and sent complete (no half-written download); IDs / phones saved as text.
     */
    public function export(Request $request)
    {
        @set_time_limit(600);
        @ini_set('memory_limit', '1024M');
        $phoneKey = self::phoneKey($request->input('phone', ''));
        $onlyGuest = strlen($phoneKey) >= 6;

        $rows = [];
        $date = fn ($d) => $d ? Carbon::parse($d)->format('d-m-Y') : '';

        $stayQuery = CheckIn::whereNotIn(\DB::raw('UPPER(status)'), self::CLOSED_OUT)
            ->select(['id', 'check_in_guest_name', 'booking_guest_name', 'guest_phone_no', 'booking_phone_no', 'room_number',
                'company_name', 'booking_id', 'check_in_date', 'check_out_date', 'visiting_purpose', 'room_type', 'booking_type',
                'ep_cp_plan', 'room_charges', 'no_of_nights', 'total_gross', 'id_proof_type', 'id_proof_no', 'created_at']);
        if ($onlyGuest) {
            $stayQuery->where(fn ($w) => $w->where('guest_phone_no', 'LIKE', "%{$phoneKey}")->orWhere('booking_phone_no', 'LIKE', "%{$phoneKey}"));
        }
        $stayQuery->orderBy('id')->chunk(500, function ($chunk) use (&$rows, $date, $onlyGuest, $phoneKey) {
            foreach ($chunk as $ci) {
                if ($onlyGuest && self::stayPhone($ci) !== $phoneKey) {
                    continue;
                }
                $rows[] = [
                    'sort' => Carbon::parse($ci->check_in_date ?? $ci->created_at)->format('Y-m-d') . sprintf('%010d', $ci->id),
                    'cells' => [
                        self::stayName($ci), (string) $ci->room_number, strtoupper((string) ($ci->company_name ?: 'WALKIN')),
                        (string) ($ci->booking_id ?? ''), $date($ci->check_in_date), $date($ci->check_out_date),
                        strtoupper((string) $ci->visiting_purpose),
                        // check_ins stores these two swapped (same as the screen)
                        strtoupper((string) $ci->room_type), strtoupper((string) $ci->booking_type),
                        strtoupper((string) $ci->ep_cp_plan), round((float) $ci->room_charges, 2), (int) ($ci->no_of_nights ?: 1),
                        round((float) $ci->total_gross, 2), strtoupper((string) $ci->id_proof_type), (string) ($ci->id_proof_no ?? ''),
                        self::stayPhone($ci),
                    ],
                ];
            }
        });

        $importQuery = GuestVisitImport::query();
        if ($onlyGuest) {
            $importQuery->where('phone_key', $phoneKey);
        }
        $importQuery->orderBy('id')->chunk(500, function ($chunk) use (&$rows, $date) {
            foreach ($chunk as $im) {
                $rows[] = [
                    'sort' => ($im->check_in_date ? $im->check_in_date->format('Y-m-d') : '0000-00-00') . '0000000000',
                    'cells' => [
                        strtoupper((string) $im->guest_name), (string) $im->room_no, strtoupper((string) ($im->company_name ?: 'WALKIN')),
                        (string) ($im->booking_id ?? ''), $date($im->check_in_date), $date($im->check_out_date),
                        strtoupper((string) $im->visiting_purpose), strtoupper((string) $im->booking_type), strtoupper((string) $im->room_type),
                        strtoupper((string) $im->ep_cp), round((float) $im->oneday_rate, 2), (int) ($im->nights ?: 1),
                        round((float) $im->gross, 2), strtoupper((string) $im->id_proof_type), (string) ($im->id_proof_no ?? ''),
                        (string) ($im->phone_no ?: $im->phone_key),
                    ],
                ];
            }
        });

        usort($rows, fn ($a, $b) => strcmp($b['sort'], $a['sort'])); // newest visit first

        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $ws = $book->getActiveSheet();
        $ws->setTitle('Guest Visits');
        $ws->fromArray([array_values(array_map(fn ($names) => $names[0], self::IMPORT_COLUMNS))], null, 'A1');
        $ws->getStyle('A1:P1')->getFont()->setBold(true);

        $textCols = [3, 4, 5, 14, 15]; // booking id, check in, check out, id proof no, phone no → kept as text
        $r = 2;
        foreach ($rows as $row) {
            foreach ($row['cells'] as $i => $val) {
                $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1) . $r;
                if (in_array($i, $textCols, true) || !is_numeric($val)) {
                    $ws->setCellValueExplicit($cell, (string) $val, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                } else {
                    $ws->setCellValue($cell, $val);
                }
            }
            $r++;
        }
        if ($r > 2) {
            $ws->getStyle('K2:K' . ($r - 1))->getNumberFormat()->setFormatCode('0.00');
            $ws->getStyle('M2:M' . ($r - 1))->getNumberFormat()->setFormatCode('0.00');
        }
        foreach (range('A', 'P') as $c) {
            $ws->getColumnDimension($c)->setAutoSize(true);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'gvx');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmp);
        $book->disconnectWorksheets();

        $name = 'guest_visits_' . ($onlyGuest ? $phoneKey . '_' : '') . now()->format('d-m-Y') . '.xlsx';
        return response()->download($tmp, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'X-Row-Count' => (string) count($rows),
            'Access-Control-Expose-Headers' => 'Content-Disposition, X-Row-Count',
        ])->deleteFileAfterSend(true);
    }

    /** DELETE /api/guests/history-import/{id} → remove one uploaded old visit. */
    public function destroyImport($id)
    {
        GuestVisitImport::findOrFail($id)->delete();
        return response()->json(['message' => 'Deleted']);
    }
}
