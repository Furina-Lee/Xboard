<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NoticeSave;
use App\Models\Notice;
use App\Services\AdminSortService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class NoticeController extends Controller
{
    public function fetch(Request $request)
    {
        return $this->success(
            Notice::orderBy('sort', 'ASC')
                ->orderBy('id', 'DESC')
                ->get()
        );
    }

    public function save(NoticeSave $request)
    {
        $data = $request->safe()->except('id');
        if (array_key_exists('popup', $data) && !Schema::hasColumn((new Notice())->getTable(), 'popup')) {
            unset($data['popup']);
        }
        if (!$request->input('id')) {
            if (!(new Notice($data))->save()) {
                return $this->fail([500, '保存失败']);
            }
        } else {
            $notice = Notice::find($request->input('id'));
            if (!$notice) {
                return $this->fail([404, '公告已删除或不存在']);
            }
            if (!$notice->update($data)) {
                return $this->fail([500, '保存失败']);
            }
        }
        return $this->success(true);
    }

    public function update(NoticeSave $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        return $this->save($request);
    }

    public function show(Request $request)
    {
        if (empty($request->input('id'))) {
            return $this->fail([500, '公告ID不能为空']);
        }
        $notice = Notice::find($request->input('id'));
        if (!$notice) {
            return $this->fail([400202, '公告不存在']);
        }
        $notice->show = $notice->show ? 0 : 1;
        if (!$notice->save()) {
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    public function drop(Request $request)
    {
        if (empty($request->input('id'))) {
            return $this->fail([422, '公告ID不能为空']);
        }
        $notice = Notice::find($request->input('id'));
        if (!$notice) {
            return $this->fail([400202, '公告不存在']);
        }
        if (!$notice->delete()) {
            return $this->fail([500, '删除失败']);
        }
        return $this->success(true);
    }

    public function sort(Request $request)
    {
        AdminSortService::byIds(Notice::class, $request->input('ids'));
        return $this->success(true);
    }
}
