<?php

namespace App\Http\Requests;

use App\Rules\SafeUpload;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AttachShopPaymentInvoiceRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'invoice' => ['required', 'bail', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:4096', new SafeUpload],
        ];
    }
}
