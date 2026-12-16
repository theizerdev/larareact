<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'username' => ['nullable', 'string', 'max:255', 'unique:landlord.users,username'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:landlord.users,email'],
            'password' => ['required', 'string', 'min:8'],
            'sueldo_base' => ['nullable', 'numeric', 'min:0'],
            'telefono' => ['nullable', 'string', 'max:255'],
            'pais_telefono_id' => ['nullable', 'exists:landlord.pais,id'],
            'status' => ['required', Rule::in(['activo', 'inactivo', 'suspendido'])],
            'empresa_id' => ['nullable', 'exists:landlord.empresas,id'],
            'sucursal_id' => ['nullable', 'exists:landlord.sucursales,id'],
            'sucursal_ids' => ['nullable', 'array'],
            'sucursal_ids.*' => ['integer', 'exists:landlord.sucursales,id'],
            'roles' => ['array'],
            'send_welcome_whatsapp' => ['nullable', 'boolean'],
        ];
    }
}
