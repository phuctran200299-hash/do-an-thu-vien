<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class UploadController extends Controller
{
    /**
     * Admin tải ảnh bìa sách / ảnh tác giả từ máy lên. Trả về URL để gắn vào form.
     */
    public function image(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $file = $request->file('image');
        $name = Str::random(32).'.'.$file->extension();
        $file->move(public_path('uploads'), $name);

        return response()->json(['url' => url('uploads/'.$name)], 201);
    }
}
