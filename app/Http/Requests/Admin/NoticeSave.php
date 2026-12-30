<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class NoticeSave extends FormRequest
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
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'img_url' => 'nullable|url|max:255',
            'tags' => ['nullable', 'array', function ($attribute, $value, $fail) {
                if (strlen(json_encode($value)) > 255) {
                    $fail('标签内容过长，请减少标签或缩短名称');
                }
            }],
            'tags.*' => 'string',
            'show' => 'sometimes|boolean',
            'popup' => 'sometimes|nullable|boolean',
        ];
    }

    public function messages()
    {
        return [
            'title.required' => '标题不能为空',
            'content.required' => '内容不能为空',
            'img_url.url' => '图片URL格式不正确',
            'tags.array' => '标签格式不正确'
        ];
    }
}
