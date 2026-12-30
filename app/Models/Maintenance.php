<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Maintenance extends Model
{
    use HasFactory;

    protected $fillable = [
        'room_id',
        'room_number',
        'shift_to',
        'current_condition',
        'status',
        'amount',
        'payment_mode',
        'payment_remarks',
        'issue_time',
        'user_name',
        'date',
        'department_name',
        'category',
        'remark',
        'issue_type',
    ];

    /**
     * Resolves the highest priority active maintenance issue for a given room.
     * Priority: BLOCK > ROOM SHIFT > MAINTENANCE > IN PROGRESS > others
     *
     * @param int $roomId
     * @return \stdClass|null Object with 'status' and 'remark' properties, or null if no active issue
     */
    public static function getPriorityIssue($roomId)
    {
        $allMaintenanceRecords = self::where('room_id', $roomId)->get();
        $activeIssues = $allMaintenanceRecords->filter(function ($rec) {
            $statusUpper = strtoupper($rec->status ?? '');
            return $statusUpper !== 'COMPLETED' && $statusUpper !== 'CLEARED';
        });

        if ($activeIssues->isEmpty()) {
            return null;
        }

        $hasBlock = $activeIssues->contains(function($rec) { return strtoupper($rec->status) === 'BLOCK'; });
        $hasRoomShift = $activeIssues->contains(function($rec) { return strtoupper($rec->status) === 'ROOM SHIFT'; });
        $hasMaintenance = $activeIssues->contains(function($rec) { return strtoupper($rec->status) === 'MAINTENANCE'; });
        
        if ($hasBlock) {
            $priorityIssue = $activeIssues->first(function($rec) { return strtoupper($rec->status) === 'BLOCK'; });
        } elseif ($hasRoomShift) {
            $priorityIssue = $activeIssues->first(function($rec) { return strtoupper($rec->status) === 'ROOM SHIFT'; });
        } elseif ($hasMaintenance) {
            $priorityIssue = $activeIssues->first(function($rec) { return strtoupper($rec->status) === 'MAINTENANCE'; });
        } else {
            $priorityIssue = $activeIssues->sortByDesc('id')->first();
        }

        return (object)[
            'status' => strtoupper($priorityIssue->status ?? 'MAINTENANCE'),
            'remark' => 'Pending: ' . ($priorityIssue->remark ?? $priorityIssue->issue_type ?? 'Maintenance'),
            'record' => $priorityIssue
        ];
    }
}
