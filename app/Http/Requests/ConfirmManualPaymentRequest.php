<?php

namespace App\Http\Requests;

class ConfirmManualPaymentRequest extends InitiatePaymentRequest
{
    /**
     * Get the validation rules that apply to manual Mobile Money declaration.
     *
     * @return array<string, mixed>
     */
    public function rules()
    {
        return array_merge(parent::rules(), [
            'reference' => 'required|string|max:64',
            'operator' => 'required|string|in:orange_money,wave,mtn_momo',
            'payer_phone' => 'required|string|max:30',
            'operator_reference' => 'nullable|string|max:100',
        ]);
    }
}
