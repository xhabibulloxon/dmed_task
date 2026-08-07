<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class StoreImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'image' => [
                'required',
                'file',
                'mimes:jpeg,jpg,png',
                'mimetypes:image/jpeg,image/png',
                'max:5120',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'image.mimes' => 'Only JPEG and PNG images are allowed.',
            'image.mimetypes' => 'Only JPEG and PNG images are allowed.',
            'image.max' => 'The image may not be larger than 5MB.',
        ];
    }
}
