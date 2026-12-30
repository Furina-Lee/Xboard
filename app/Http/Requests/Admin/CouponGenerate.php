<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class CouponGenerate extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'id' => 'nullable|integer|min:1',
            'generate_count' => 'nullable|integer|min:0|max:500',
            'name' => 'required|string',
            'type' => 'required|in:1,2',
            'value' => $this->input('type') == 2 ? 'required|integer|between:1,100' : 'required|integer|min:1',
            'started_at' => 'required|integer',
            'ended_at' => 'required|integer|gt:started_at',
            'limit_use' => 'nullable|integer|min:0',
            'limit_use_with_user' => 'nullable|integer|min:0',
            'limit_plan_ids' => 'nullable|array',
            'limit_period' => 'nullable|array',
            'code' => 'nullable|string'
        ];
    }

    public function messages()
    {
        return [
            'generate_count.integer' => '生成数量必须为数字',
            'generate_count.min' => '生成数量不能为负数',
            'generate_count.max' => '生成数量最大为500个',
            'name.required' => '名称不能为空',
            'type.required' => '类型不能为空',
            'type.in' => '类型格式有误',
            'value.required' => '金额或比例不能为空',
            'value.integer' => '金额或比例格式有误',
            'value.min' => '优惠金额必须大于零',
            'value.between' => '优惠比例应为 1 到 100 的整数',
            'ended_at.gt' => '结束时间必须晚于开始时间',
            'started_at.required' => '开始时间不能为空',
            'started_at.integer' => '开始时间格式有误',
            'ended_at.required' => '结束时间不能为空',
            'ended_at.integer' => '结束时间格式有误',
            'limit_use.integer' => '最大使用次数格式有误',
            'limit_use_with_user.integer' => '限制用户使用次数格式有误',
            'limit_plan_ids.array' => '指定订阅格式有误',
            'limit_period.array' => '指定周期格式有误'
        ];
    }
}
