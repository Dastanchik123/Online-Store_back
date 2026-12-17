<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCouponRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    // Код храним заглавными — тогда «abc» и «ABC» не станут двумя купонами
    protected function prepareForValidation()
    {
        if ($this->has('code')) {
            $this->merge(['code' => \App\Models\Coupon::normalizeCode($this->input('code'))]);
        }
    }

    public function rules()
    {
        return [
            'code'             => 'required|string|unique:coupons',
            'type'             => 'required|in:fixed,percent',
            'value'            => array_filter(['required', 'numeric', 'min:0', $this->percentLimit($this->input('type'))]),
            'min_order_amount' => 'nullable|numeric|min:0',
            'usage_limit'      => 'nullable|integer|min:1',
            'is_active'        => 'boolean',
            'expires_at'       => 'nullable|date',
        ];
    }

    // Скидка в процентах не должна превышать 100 — иначе купон может обнулить
    // или увести заказ в минус ниже себестоимости.
    private function percentLimit(?string $type): string
    {
        return $type === 'percent' ? 'max:100' : '';
    }
}
