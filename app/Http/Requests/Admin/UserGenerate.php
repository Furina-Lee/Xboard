<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;

class UserGenerate extends FormRequest
{
    protected function prepareForValidation(): void
    {
        // Older forms sent zero for no plan or for the single-user mode.
        if (in_array($this->input('plan_id'), [0, '0'], true)) {
            $this->merge(['plan_id' => null]);
        }
        if ($this->filled('email_prefix') && in_array($this->input('generate_count'), [0, '0'], true)) {
            $this->merge(['generate_count' => null]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'generate_count' => 'nullable|integer|between:1,500',
            'expired_at' => 'nullable|integer',
            'plan_id' => 'nullable|integer|exists:v2_plan,id',
            'email_prefix' => 'required_without:generate_count|nullable|string',
            'email_suffix' => 'required|string',
            'password' => 'nullable'
        ];
    }

    protected function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $prefix = $this->input('email_prefix');
            $count = (int) $this->input('generate_count', 0);
            $prefix = $this->filled('email_prefix')
                ? $prefix . ($count ? '_' . $count : '')
                : 'xxxxxx';

            $email = User::normalizeEmail($prefix . '@' . $this->input('email_suffix'));
            if (Validator::make(['email' => $email], ['email' => 'required|email:strict|max:64'])->fails()) {
                $validator->errors()->add('email_suffix', '生成邮箱格式无效或规范化后长度超过64个字符');
            }
        });
    }

    public function messages()
    {
        return [
            'generate_count.integer' => '生成数量必须为数字',
            'generate_count.between' => '生成数量必须在 1 到 500 之间',
            'email_prefix.required_without' => '单个创建时请填写邮箱账号',
            'plan_id.exists' => '套餐已删除，请刷新后重新选择',
        ];
    }
}
