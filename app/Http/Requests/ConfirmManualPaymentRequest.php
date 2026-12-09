<?php

namespace App\Http\Requests;

class ConfirmManualPaymentRequest extends InitiatePaymentRequest
{
    /**
     * Normalise les champs envoyés via multipart/form-data (FormData navigateur).
     */
    protected function prepareForValidation()
    {
        $merged = [];

        if (is_string($this->cart)) {
            $decoded = json_decode($this->cart, true);
            if (is_array($decoded)) {
                $merged['cart'] = $decoded;
            }
        }

        if ($this->has('anonymous') && ! is_bool($this->anonymous)) {
            $parsed = filter_var($this->anonymous, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $merged['anonymous'] = $parsed;
            }
        }

        if ($this->payment_index === 'null' || $this->payment_index === '') {
            $merged['payment_index'] = null;
        }

        if ($this->operator === 'null' || $this->operator === '') {
            $merged['operator'] = null;
        }

        if (! empty($merged)) {
            $this->merge($merged);
        }
    }

    /**
     * Get the validation rules that apply to manual Mobile Money declaration.
     *
     * @return array<string, mixed>
     */
    public function rules()
    {
        return array_merge(parent::rules(), [
            'reference' => 'required|string|max:64',
            'operator' => 'nullable|string|in:orange_money,wave,mtn_momo',
            'payer_phone' => 'required|string|max:30',
            'proof' => 'required|file|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);
    }

    public function messages()
    {
        return [
            'proof.required' => 'La capture d\'écran du dépôt Mobile Money est obligatoire.',
            'proof.image' => 'La capture du dépôt doit être une image (JPG, PNG ou WEBP).',
            'proof.mimes' => 'La capture du dépôt doit être au format JPG, PNG ou WEBP.',
            'proof.max' => 'La capture du dépôt ne doit pas dépasser 5 Mo.',
        ];
    }
}
