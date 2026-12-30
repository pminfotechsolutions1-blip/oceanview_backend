<?php

namespace App\Http\Controllers;

use App\Models\AccountName;
use App\Models\BeverageUpiAccount;
use Illuminate\Http\Request;

/** Masters -> Beverages: choose the UPI account for beverages UPI (applies to sales from now on). */
class BeverageUpiAccountController extends Controller
{
    public function index()
    {
        return response()->json([
            'current' => BeverageUpiAccount::current(),
            'history' => BeverageUpiAccount::orderByDesc('id')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['account_name' => 'required|string|max:255', 'user_name' => 'nullable|string|max:255']);
        $name = trim($data['account_name']);

        $exists = AccountName::get()->contains(fn ($a) => strtoupper(trim($a->account_name)) === strtoupper($name));
        if (!$exists) {
            return response()->json(['message' => 'Account not found in Account Names'], 422);
        }
        if (strtoupper((string) BeverageUpiAccount::current()) === strtoupper($name)
            && BeverageUpiAccount::exists()) {
            return response()->json(['message' => 'Already selected', 'current' => $name]);
        }

        $row = BeverageUpiAccount::create(['account_name' => $name, 'user_name' => $data['user_name'] ?? null]);

        return response()->json(['message' => 'Saved', 'current' => $name, 'row' => $row], 201);
    }
}
