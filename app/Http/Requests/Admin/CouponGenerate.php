<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CouponGenerate extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $editing = $this->filled('id');
        $fitsColumn = static function (string $attribute, mixed $value, \Closure $fail): void {
            if (strlen(json_encode($value, JSON_THROW_ON_ERROR)) > 255) {
                $fail($attribute === 'limit_plan_ids' ? '指定的套餐过多，请减少选择' : '指定的周期过多，请减少选择');
            }
        };

        return [
            'id' => 'nullable|integer|min:1',
            'generate_count' => ['bail', 'nullable', Rule::prohibitedIf($editing), 'integer', 'min:1', 'max:500'],
            'name' => 'required|string|max:255',
            'type' => 'required|in:1,2',
            'value' => $this->input('type') == 2 ? 'required|integer|between:1,100' : 'required|integer|min:1|max:2147483647',
            'started_at' => 'required|integer|between:0,2147483647',
            'ended_at' => 'required|integer|between:0,2147483647|gt:started_at',
            'limit_use' => 'nullable|integer|min:0|max:2147483647',
            'limit_use_with_user' => 'nullable|integer|min:0|max:2147483647',
            'limit_plan_ids' => ['bail', 'nullable', 'array', $fitsColumn],
            'limit_plan_ids.*' => 'integer|min:1',
            'limit_period' => ['bail', 'nullable', 'array', $fitsColumn],
            'limit_period.*' => 'required|string',
            'code' => ['bail', ...($editing ? ['sometimes', 'required'] : ['nullable']),
                Rule::prohibitedIf($this->integer('generate_count') > 1), 'string', 'max:255'],
            'original_code' => ['nullable', Rule::prohibitedIf(!$editing), 'string', 'max:255'],
        ];
    }

    public function messages()
    {
        return [
            'generate_count.integer' => '生成数量必须为数字',
            'generate_count.min' => '生成数量至少为 1',
            'generate_count.max' => '生成数量最大为500个',
            'generate_count.prohibited' => '编辑优惠券时不能批量生成',
            'name.required' => '名称不能为空',
            'name.max' => '优惠券名称不能超过 255 个字符',
            'code.required' => '修改时券码不能为空',
            'code.string' => '券码必须为文本',
            'code.max' => '券码不能超过 255 个字符',
            'code.prohibited' => '自定义券码只能生成一张，请清空批量数量或填写 1',
            'type.required' => '类型不能为空',
            'type.in' => '类型格式有误',
            'value.required' => '金额或比例不能为空',
            'value.integer' => '金额或比例格式有误',
            'value.min' => '优惠金额必须大于零',
            'value.max' => '优惠金额不能超过 21474836.47 元',
            'value.between' => '优惠比例应为 1 到 100 的整数',
            'ended_at.gt' => '结束时间必须晚于开始时间',
            'started_at.required' => '开始时间不能为空',
            'started_at.integer' => '开始时间格式有误',
            'started_at.between' => '开始时间超出系统支持的时间范围',
            'ended_at.required' => '结束时间不能为空',
            'ended_at.integer' => '结束时间格式有误',
            'ended_at.between' => '结束时间超出系统支持的时间范围，请选择 2038 年前的日期',
            'limit_use.integer' => '最大使用次数格式有误',
            'limit_use.min' => '最大使用次数不能为负数',
            'limit_use.max' => '最大使用次数不能超过 2147483647',
            'limit_use_with_user.integer' => '限制用户使用次数格式有误',
            'limit_use_with_user.min' => '每个用户可用次数不能为负数',
            'limit_use_with_user.max' => '每个用户可用次数不能超过 2147483647',
            'limit_plan_ids.array' => '指定订阅格式有误',
            'limit_plan_ids.*.*' => '指定的套餐编号无效',
            'limit_period.array' => '指定周期格式有误',
            'limit_period.*.*' => '指定的周期格式有误',
        ];
    }
}
