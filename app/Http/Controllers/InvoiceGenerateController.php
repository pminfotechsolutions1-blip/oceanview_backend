<?php

namespace App\Http\Controllers;

use App\Models\InvoiceGenerate;
use Illuminate\Http\Request;

class InvoiceGenerateController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(InvoiceGenerate::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'status' => 'required|string|max:255|unique:invoice_generates',
        ]);

        $invoiceGenerate = InvoiceGenerate::create($validated);

        return response()->json($invoiceGenerate, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(InvoiceGenerate $invoiceGenerate)
    {
        return response()->json($invoiceGenerate);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, InvoiceGenerate $invoiceGenerate)
    {
        $validated = $request->validate([
            'status' => 'required|string|max:255|unique:invoice_generates,status,' . $invoiceGenerate->id,
        ]);

        $invoiceGenerate->update($validated);

        return response()->json($invoiceGenerate);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(InvoiceGenerate $invoiceGenerate)
    {
        $invoiceGenerate->delete();
        return response()->json(['message' => 'Invoice Generate option deleted successfully']);
    }
}
