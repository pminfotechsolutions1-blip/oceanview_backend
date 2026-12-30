<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use Illuminate\Http\Request;

class IssueTypeController extends Controller
{
    public function index()
    {
        return response()->json(\App\Models\IssueType::with(['department', 'category'])->orderBy('id', 'desc')->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                \Illuminate\Validation\Rule::unique('issue_types')->where(function ($query) use ($request) {
                    return $query->where('department_id', $request->department_id)
                                 ->where('category_id', $request->category_id);
                })
            ],
            'status' => 'nullable|string',
            'department_id' => 'nullable|exists:departments,id',
            'category_id' => 'nullable|exists:categories,id',
        ]);

        $issueType = \App\Models\IssueType::create($validated);
        return response()->json($issueType->load(['department', 'category']), 201);
    }

    public function show(\App\Models\IssueType $issueType)
    {
        return response()->json($issueType->load(['department', 'category']));
    }

    public function update(Request $request, \App\Models\IssueType $issueType)
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                \Illuminate\Validation\Rule::unique('issue_types')->where(function ($query) use ($request) {
                    return $query->where('department_id', $request->department_id)
                                 ->where('category_id', $request->category_id);
                })->ignore($issueType->id)
            ],
            'status' => 'nullable|string',
            'department_id' => 'nullable|exists:departments,id',
            'category_id' => 'nullable|exists:categories,id',
        ]);

        $issueType->update($validated);
        return response()->json($issueType->load(['department', 'category']));
    }

    public function destroy(\App\Models\IssueType $issueType)
    {
        $issueType->delete();
        return response()->json(['message' => 'Issue Type deleted successfully']);
    }

    /**
     * Filter issue types by both department and category via path parameters.
     */
    public function getByDeptAndCategory($departmentId, $categoryId)
    {
        $issueTypes = \App\Models\IssueType::with(['department', 'category'])
            ->where('department_id', $departmentId)
            ->where('category_id', $categoryId)
            ->orderBy('id', 'desc')
            ->get();

        return response()->json($issueTypes);
    }

    /**
     * Filter issue types dynamically using query parameters (department_id, category_id).
     */
    public function filter(Request $request)
    {
        $query = \App\Models\IssueType::with(['department', 'category']);

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        $issueTypes = $query->orderBy('id', 'desc')->get();

        return response()->json($issueTypes);
    }
}

