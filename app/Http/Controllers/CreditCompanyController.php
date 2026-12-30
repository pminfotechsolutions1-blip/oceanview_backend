<?php

namespace App\Http\Controllers;

use App\Models\CreditCompany;
use Illuminate\Http\Request;

class CreditCompanyController extends Controller
{
    public function index()
    {
        return response()->json(CreditCompany::all());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'company_name' => 'required|string|max:255|unique:credit_companies,company_name',
        ]);

        $company = CreditCompany::create($validated);
        return response()->json($company, 201);
    }

    public function update(Request $request, $id)
    {
        $company = CreditCompany::findOrFail($id);

        $validated = $request->validate([
            'company_name' => 'required|string|max:255|unique:credit_companies,company_name,' . $id,
        ]);

        $company->update($validated);
        return response()->json($company);
    }

    public function destroy($id)
    {
        $company = CreditCompany::findOrFail($id);
        $company->delete();
        return response()->json(['message' => 'Credit Company deleted successfully']);
    }
}
