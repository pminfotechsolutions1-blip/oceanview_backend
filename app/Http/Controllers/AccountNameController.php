<?php

namespace App\Http\Controllers;

use App\Models\AccountName;
use Illuminate\Http\Request;

class AccountNameController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(AccountName::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'account_name' => 'required|string|max:255|unique:account_names',
        ]);

        $accountName = AccountName::create($validated);

        return response()->json($accountName, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(AccountName $accountName)
    {
        return response()->json($accountName);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, AccountName $accountName)
    {
        $validated = $request->validate([
            'account_name' => 'required|string|max:255|unique:account_names,account_name,' . $accountName->id,
        ]);

        $accountName->update($validated);

        return response()->json($accountName);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(AccountName $accountName)
    {
        $accountName->delete();
        return response()->json(['message' => 'Account Name deleted successfully']);
    }
}
