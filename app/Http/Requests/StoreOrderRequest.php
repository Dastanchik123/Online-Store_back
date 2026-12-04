<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreOrderRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'shipping_address_id' => 'nullable|exists:addresses,id',
            'billing_address_id'  => 'nullable|exists:addresses,id',
            'shipping_address'    => 'nullable|array',
            'billing_address'     => 'nullable|array',
            // Точка на карте — только парой и в пределах земных координат
            'shipping_address.latitude'  => 'nullable|numeric|between:-90,90|required_with:shipping_address.longitude',
            'shipping_address.longitude' => 'nullable|numeric|between:-180,180|required_with:shipping_address.latitude',
            'billing_address.latitude'   => 'nullable|numeric|between:-90,90|required_with:billing_address.longitude',
            'billing_address.longitude'  => 'nullable|numeric|between:-180,180|required_with:billing_address.latitude',
            'notes'               => 'nullable|string',
            'is_debt'             => 'boolean',
            'due_date'            => 'nullable|date|after:today',
            'initial_payment'     => 'nullable|numeric|min:0',
            'payment_method'      => 'nullable|string',
            'coupon_code'         => 'nullable|string',
        ];
    }
}

