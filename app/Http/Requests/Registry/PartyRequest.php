<?php

namespace App\Http\Requests\Registry;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Проверка на формата за собственик или наемател (PROJECT.md, т. 8, 01.12.2026):
 * без адрес и МОЛ. ЕИК само при наемателя (видът му следва ЕИК); собственикът
 * няма ЕИК и вид.
 */
class PartyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // правата се проверяват от маршрута
    }

    public function rules(): array
    {
        return [
            'number' => [$this->isMethod('post') ? 'nullable' : 'required', 'integer', 'min:1', 'max:4294967295'],
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'note' => ['nullable', 'string', 'max:5000'],
        ] + ($this->is('tenants', 'tenants/*') ? ['eik' => ['nullable', 'regex:/^(\d{9}|\d{13})$/']] : []);
    }

    public function messages(): array
    {
        return ['eik.regex' => __('registry.eik_format')];
    }
}
