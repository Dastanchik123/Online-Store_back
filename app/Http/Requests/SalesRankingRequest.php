<?php

namespace App\Http\Requests;

use App\Services\SalesRanking\SalesPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Единая валидация всех эндпоинтов «Рейтинга продаж». Доступ к самому роуту
 * закрыт middleware permission:reports.view, здесь authorize() только пропускает.
 */
class SalesRankingRequest extends FormRequest
{
    public const SORTS = ['units', 'revenue', 'velocity', 'change', 'stock', 'ss_share', 'profit', 'name'];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['compare', 'only_sold'] as $key) {
            if ($this->has($key)) {
                $merge[$key] = filter_var($this->input($key), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            }
        }
        // categories=1,2,3 в строке запроса — тоже допустимо
        foreach (['categories', 'compare_products', 'compare_categories'] as $key) {
            if (is_string($this->input($key))) {
                $merge[$key] = array_values(array_filter(explode(',', $this->input($key)), 'strlen'));
            }
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        return [
            'preset'     => ['nullable', Rule::in(SalesPeriod::PRESETS)],
            'date_from'  => ['nullable', 'date_format:Y-m-d', 'required_if:preset,custom'],
            'date_to'    => ['nullable', 'date_format:Y-m-d', 'required_if:preset,custom', 'after_or_equal:date_from'],
            'channel'    => ['nullable', Rule::in(['all', 'cashier', 'self_checkout'])],
            'compare'    => ['nullable', 'boolean'],
            'categories'   => ['nullable', 'array', 'max:50'],
            'categories.*' => ['integer', 'min:1'],
            'search'     => ['nullable', 'string', 'max:100'],
            'terminal'   => ['nullable', 'string', 'max:64'],
            'only_sold'  => ['nullable', 'boolean'],
            'sort'       => ['nullable', Rule::in(self::SORTS)],
            'dir'        => ['nullable', Rule::in(['asc', 'desc'])],
            'page'       => ['nullable', 'integer', 'min:1'],
            'per_page'   => ['nullable', 'integer', 'min:1', 'max:100'],
            'heatmap_channel' => ['nullable', Rule::in(['all', 'cashier', 'self_checkout'])],
            'compare_products'     => ['nullable', 'array', 'max:5'],
            'compare_products.*'   => ['integer', 'min:1'],
            'compare_categories'   => ['nullable', 'array', 'max:5'],
            'compare_categories.*' => ['integer', 'min:1'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'format'     => ['nullable', Rule::in(['csv', 'xlsx', 'pdf'])],
        ];
    }

    public function messages(): array
    {
        return [
            'date_to.after_or_equal'   => 'Конец периода раньше начала.',
            'date_from.required_if'    => 'Укажите начало периода.',
            'date_to.required_if'      => 'Укажите конец периода.',
            'compare_products.max'     => 'Для сравнения можно выбрать не больше 5 позиций.',
            'compare_categories.max'   => 'Для сравнения можно выбрать не больше 5 позиций.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            if (count((array) $this->input('compare_products')) + count((array) $this->input('compare_categories')) > 5) {
                $v->errors()->add('compare_products', 'Для сравнения можно выбрать не больше 5 позиций.');
            }
            if ($this->input('preset') === 'custom' && $this->filled('date_from') && $this->filled('date_to')
                && \Carbon\Carbon::parse($this->input('date_from'))->diffInDays(\Carbon\Carbon::parse($this->input('date_to'))) > 1830) {
                $v->errors()->add('date_to', 'Период не может быть длиннее 5 лет.');
            }
        });
    }

    public function period(): SalesPeriod
    {
        return SalesPeriod::make($this->input('preset', 'month'), $this->input('date_from'), $this->input('date_to'));
    }

    /** Канал из запроса во внутренний формат: all | pos | self_service. */
    public static function channelOf(?string $value): string
    {
        return match ($value) {
            'cashier'       => 'pos',
            'self_checkout' => 'self_service',
            default         => 'all',
        };
    }

    public function channel(): string
    {
        return self::channelOf($this->input('channel'));
    }

    /** Нормализованные параметры (для ключа кеша и для запросов). */
    public function normalized(): array
    {
        return [
            'preset'    => $this->input('preset', 'month'),
            'date_from' => $this->input('date_from'),
            'date_to'   => $this->input('date_to'),
            'channel'   => $this->input('channel', 'all'),
            'categories' => collect((array) $this->input('categories'))->map(fn ($v) => (int) $v)->unique()->sort()->values()->all(),
            'search'    => trim((string) $this->input('search', '')),
            'terminal'  => (string) $this->input('terminal', ''),
            'only_sold' => $this->has('only_sold') ? (bool) $this->input('only_sold') : true,
            'compare'   => $this->has('compare') ? (bool) $this->input('compare') : true,
            'sort'      => $this->input('sort', 'units'),
            'dir'       => $this->input('dir', 'desc'),
            'page'      => (int) $this->input('page', 1),
            'per_page'  => (int) $this->input('per_page', 20),
            'heatmap_channel'    => $this->input('heatmap_channel', 'all'),
            'compare_products'   => array_map('intval', (array) $this->input('compare_products')),
            'compare_categories' => array_map('intval', (array) $this->input('compare_categories')),
            'product_id' => (int) $this->input('product_id', 0),
            'format'    => $this->input('format', 'csv'),
        ];
    }
}
