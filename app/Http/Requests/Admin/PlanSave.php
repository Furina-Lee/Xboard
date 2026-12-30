<?php

namespace App\Http\Requests\Admin;

use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class PlanSave extends FormRequest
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
     */
    public function rules(): array
    {
        return [
            'id' => 'nullable|integer',
            'name' => 'required|string|max:255',
            'content' => 'nullable|string',
            'reset_traffic_method' => ['nullable', 'integer', Rule::in(array_keys(Plan::getResetTrafficMethods()))],
            'transfer_enable' => 'integer|required|min:1|max:2147483647',
            'prices' => 'nullable|array',
            'prices.*' => 'bail|nullable|numeric|min:0|max:21474836.47|decimal:0,2',
            'group_id' => 'integer|nullable',
            'speed_limit' => 'integer|nullable|min:0|max:2147483647',
            'device_limit' => 'integer|nullable|min:0|max:2147483647',
            'capacity_limit' => 'integer|nullable|min:0|max:2147483647',
            'tags' => 'array|nullable',
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $this->validatePrices($validator);
        });
    }

    /**
     * 验证价格配置
     */
    protected function validatePrices(Validator $validator): void
    {
        $prices = $this->input('prices', []);
        
        if (!is_array($prices) || $prices === []) {
            return;
        }

        // 价格本身由 prices.* 校验，这里只校验动态键名。
        $validPeriods = array_keys(Plan::getAvailablePeriods());
        foreach (array_keys($prices) as $period) {
            if (!in_array($period, $validPeriods, true)) {
                $validator->errors()->add("prices.{$period}", "不支持的订阅周期: {$period}");
            }
        }
    }

    /** 不传价格时保留原值，留空停售，明确的 0 元仍然有效。 */
    public function planAttributes(): array
    {
        $values = $this->validated();
        if (array_key_exists('prices', $values)) {
            $values['prices'] = array_map(
                static fn ($price) => (float) $price,
                array_filter($values['prices'] ?? [], static fn ($price) => $price !== null && $price !== '')
            );
        }
        return $values;
    }

    /**
     * Get custom error messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'name.required' => '套餐名称不能为空',
            'name.max' => '套餐名称不能超过 255 个字符',
            'transfer_enable.required' => '流量配额不能为空',
            'transfer_enable.integer' => '流量配额必须是整数',
            'transfer_enable.min' => '流量配额必须大于 0',
            'reset_traffic_method.in' => '请选择有效的流量重置方式',
            'prices.array' => '价格配置格式错误',
            'prices.*.numeric' => '价格必须是数字',
            'prices.*.min' => '价格不能为负数',
            'prices.*.max' => '价格不能超过 21474836.47 元',
            'prices.*.decimal' => '套餐价格最多保留两位小数',
            'group_id.integer' => '权限组ID必须是整数',
            'speed_limit.integer' => '速度限制必须是整数',
            'speed_limit.min' => '速度限制不能为负数',
            'device_limit.integer' => '设备限制必须是整数',
            'device_limit.min' => '设备限制不能为负数',
            'capacity_limit.integer' => '容量限制必须是整数',
            'capacity_limit.min' => '容量限制不能为负数',
            'tags.array' => '标签格式必须是数组',
        ];
    }

    /**
     * Handle a failed validation attempt.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'data' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors()->toArray()
            ], 422)
        );
    }
}
