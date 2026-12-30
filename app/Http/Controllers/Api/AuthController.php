<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $request->validate([
            'username' => 'required|string|max:255|unique:users',
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'phone_number' => 'required|string|max:15|unique:users',
            'password' => 'required|string|min:8|confirmed',
            'role' => 'nullable|string|in:admin,receptionist,superadmin,user',
        ]);

        $user = User::create([
            'username' => $request->username,
            'name' => $request->name,
            'email' => $request->email,
            'phone_number' => $request->phone_number,
            'password' => Hash::make($request->password),
            'plain_password' => $request->password,
            'role' => $request->role ?? 'receptionist',
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user
        ], 201);
    }

    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        $user = User::where('username', $request->username)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'username' => ['Invalid credentials.'],
            ]);
        }

        if ($request->has('continue_previous_shift') && filter_var($request->continue_previous_shift, FILTER_VALIDATE_BOOLEAN)) {
            $globalActiveShift = \App\Models\Shift::where('status', 'Open')->latest()->first();
            
            if ($globalActiveShift) {
                \DB::transaction(function() use ($globalActiveShift, $user) {
                    $oldUserName = $globalActiveShift->user_name;
                    $updateData = ['end_time' => null];
                    
                    if ($oldUserName !== $user->name) {
                        $updateData['user_name'] = $user->name;
                    }
                    
                    $globalActiveShift->update($updateData);
                    
                    if ($oldUserName !== $user->name) {
                        \App\Models\DayAmountTransaction::where('user_name', $oldUserName)
                            ->where('created_at', '>=', $globalActiveShift->start_time)
                            ->update([
                                'user_name' => $user->name
                            ]);
                    }
                });
            }
        } elseif ($request->has('tally_data')) {
            $tally = $request->tally_data;
            $shift = \App\Models\Shift::find($tally['shift_id']);
            // Admins only view; they never get a shift of their own (see below), so closing the running
            // user's shift on an admin login leaves the desk with no open shift.
            $loginRole = strtolower(trim($user->role ?? ''));
            $loginIsAdmin = in_array($loginRole, ['superadmin', 'admin', 'super_admin'])
                || in_array(strtoupper(trim($user->name)), ['PRABHU', 'PRUBHU', 'SESHU', 'RAMESH']);
            if ($shift && $shift->status === 'Open' && !$loginIsAdmin) {
                $shiftUserNorm = strtoupper(trim($shift->user_name ?? ''));
                $currentUserNorm = strtoupper(trim($user->name ?? ''));

                if ($shiftUserNorm !== $currentUserNorm) {
                    $transactions = \App\Models\DayAmountTransaction::where('user_name', $shift->user_name)
                        ->where('created_at', '>=', $shift->start_time)
                        ->get();
                        
                    $expCash = $transactions->sum('cash');
                    $expUpi = $transactions->sum('upi');
                    $expCard = $transactions->sum('card');

                    $diff = ($tally['actual_cash'] ?? 0) + ($tally['actual_upi'] ?? 0) + ($tally['actual_card'] ?? 0) 
                          - ($expCash + $expUpi + $expCard);

                    \DB::transaction(function() use ($shift, $tally, $expCash, $expUpi, $expCard, $diff, $user) {
                        $shift->update([
                            'end_time' => $shift->end_time ?? now(), 
                            'status' => 'Closed'
                        ]);
                        \App\Models\ShiftHandover::create([
                            'shift_id' => $shift->id,
                            'handed_over_to' => $user->name,
                            'expected_cash' => $expCash,
                            'actual_cash' => $tally['actual_cash'] ?? 0,
                            'expected_upi' => $expUpi,
                            'actual_upi' => $tally['actual_upi'] ?? 0,
                            'expected_card' => $expCard,
                            'actual_card' => $tally['actual_card'] ?? 0,
                            'difference_amount' => $diff,
                            'notes' => $tally['notes'] ?? null,
                        ]);
                    });
                }
            }
        }

        // Preserve open shift for the logged in user or global open shift
        // Auto-create open shift ONLY for non-admin shift users (role === 'user')
        $userRole = strtolower(trim($user->role ?? ''));
        $isAdminRole = in_array($userRole, ['superadmin', 'admin', 'super_admin'])
            || in_array(strtoupper(trim($user->name)), ['PRABHU', 'PRUBHU', 'SESHU', 'RAMESH']);

        $activeShift = \App\Models\Shift::where('status', 'Open')->latest()->first();
        if (!$activeShift && !$isAdminRole) {
            $startTime = now();
            $latestHandover = \App\Models\ShiftHandover::latest()->first();
            if ($latestHandover && !empty($latestHandover->handed_over_to)) {
                $handoverUserNorm = strtoupper(trim($latestHandover->handed_over_to));
                $currentUserNorm = strtoupper(trim($user->name ?? ''));
                if ($handoverUserNorm === $currentUserNorm && $latestHandover->created_at) {
                    $startTime = $latestHandover->created_at;
                }
            }

            \App\Models\Shift::create([
                'user_name' => $user->name,
                'start_time' => $startTime,
                'status' => 'Open'
            ]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user
        ]);
    }

    public function index()
    {
        $users = User::all()->map(function($user) {
            $data = $user->toArray();
            $data['password'] = $user->plain_password;
            return $data;
        });
        return response()->json($users);
    }

    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'username' => 'sometimes|string|max:255|unique:users,username,' . $user->id,
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|string|email|max:255|unique:users,email,' . $user->id,
            'phone_number' => 'sometimes|string|max:15|unique:users,phone_number,' . $user->id,
            'password' => 'nullable|string|min:8|confirmed',
            'role' => 'nullable|string|in:admin,receptionist,superadmin,user',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($request->has('username')) $user->username = $request->username;
        if ($request->has('name')) $user->name = $request->name;
        if ($request->has('email')) $user->email = $request->email;
        if ($request->has('phone_number')) $user->phone_number = $request->phone_number;
        if ($request->has('role')) $user->role = $request->role;
        
        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
            $user->plain_password = $request->password;
        }

        $user->save();

        return response()->json([
            'message' => 'User updated successfully',
            'user' => $user
        ]);
    }

    public function destroy($id)
    {
        $user = User::findOrFail($id);
        $user->delete();

        return response()->json([
            'message' => 'User deleted successfully'
        ]);
    }

    public function checkAdminRole(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
        ]);

        $user = User::where('username', $request->username)
                    ->orWhere('name', $request->username)
                    ->first();

        if ($user && in_array($user->role, ['admin', 'superadmin'])) {
            return response()->json([
                'role' => $user->role
            ]);
        }

        return response()->json([
            'role' => 'no'
        ]);
    }
}
