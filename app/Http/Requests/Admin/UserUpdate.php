<?php

namespace App\Http\Requests\Admin;

use App\Services\Plugin\HookManager;
use App\Http\Requests\Concerns\NormalizesEmail;
use Illuminate\Foundation\Http\FormRequest;

class UserUpdate extends FormRequest
{
    use NormalizesEmail;
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $rules = [
            'id' => 'required|integer',
            'email' => 'email:strict|max:64',
            'invite_user_email' => 'nullable|email:strict|max:64',
            'password' => 'nullable|min:8',
            'transfer_enable' => 'integer|min:0',
            'expired_at' => 'nullable|integer',
            'banned' => 'bool',
            'plan_id' => 'nullable|integer',
            'commission_rate' => 'nullable|integer|min:0|max:100',
            'discount' => 'nullable|integer|min:0|max:100',
            'is_admin' => 'boolean',
            'is_staff' => 'boolean',
            'u' => 'integer|min:0',
            'd' => 'integer|min:0',
            'balance' => 'bail|numeric|between:-21474836.48,21474836.47|decimal:0,2',
            'commission_type' => 'integer|in:0,1,2',
            'commission_balance' => 'bail|numeric|between:-21474836.48,21474836.47|decimal:0,2',
            'remarks' => 'nullable',
            'speed_limit' => 'nullable|integer|min:0|max:2147483647',
            'device_limit' => 'nullable|integer|min:0|max:2147483647'
        ];

        return HookManager::filter('admin.user.update.rules', $rules, $this);
    }

    public function messages()
    {
        $messages = [
            'email.required' => '邮箱不能为空',
            'email.email' => '邮箱格式不正确',
            'invite_user_email.email' => '邀请人邮箱格式不正确',
            'transfer_enable.integer' => '流量格式不正确',
            'expired_at.integer' => '到期时间格式不正确',
            'banned.in' => '是否封禁格式不正确',
            'is_admin.required' => '是否管理员不能为空',
            'is_admin.in' => '是否管理员格式不正确',
            'is_staff.required' => '是否员工不能为空',
            'is_staff.in' => '是否员工格式不正确',
            'plan_id.integer' => '订阅计划格式不正确',
            'commission_rate.integer' => '推荐返利比例格式不正确',
            'commission_rate.nullable' => '推荐返利比例格式不正确',
            'commission_rate.min' => '推荐返利比例最小为0',
            'commission_rate.max' => '推荐返利比例最大为100',
            'discount.integer' => '专属折扣比例格式不正确',
            'discount.nullable' => '专属折扣比例格式不正确',
            'discount.min' => '专属折扣比例最小为0',
            'discount.max' => '专属折扣比例最大为100',
            'u.integer' => '上行流量格式不正确',
            'd.integer' => '下行流量格式不正确',
            'balance.numeric' => '余额格式不正确',
            'commission_balance.numeric' => '佣金格式不正确',
            'balance.decimal' => '余额最多保留两位小数',
            'commission_balance.decimal' => '佣金最多保留两位小数',
            'password.min' => '密码长度最小8位',
            'speed_limit.integer' => '限速格式不正确',
            'device_limit.integer' => '设备数量格式不正确'
        ];

        return HookManager::filter('admin.user.update.messages', $messages, $this);
    }
}
