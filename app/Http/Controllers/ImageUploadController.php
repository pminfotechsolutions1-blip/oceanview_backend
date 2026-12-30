<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class ImageUploadController extends Controller
{
    public function upload(Request $request)
    {
        $request->validate([
            'image' => 'required|image|mimes:jpg,jpeg,png,gif|max:2048',
        ]);

        if ($request->hasFile('image')) {

            $file = $request->file('image');

            $filename = time() . '.' . $file->getClientOriginalExtension();

            $path = $file->storeAs(
                'images',
                $filename,
                'public'
            );

            return response()->json([
                'success' => true,
                'filename' => $filename,
                'path' => $path,
            ]);
        }

        return response()->json([
            'success' => false
        ]);
    }
}
