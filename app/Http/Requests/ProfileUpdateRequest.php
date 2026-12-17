<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => ':attribute wajib diisi.',
            'name.max' => ':attribute maksimal :max karakter.',

            'email.required' => ':attribute wajib diisi.',
            'email.lowercase' => ':attribute harus huruf kecil semua.',
            'email.email' => 'Format :attribute tidak valid.',
            'email.max' => ':attribute maksimal :max karakter.',
            'email.unique' => ':attribute sudah digunakan.',
        ];
    }

    /** Nama isian untuk :attribute. Di FormRequest namanya attributes(), bukan validationAttributes(). */
    public function attributes(): array
    {
        return [
            'name' => 'Nama',
            'email' => 'Email',
        ];
    }
}
