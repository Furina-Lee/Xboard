<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CouponGenerate;
use App\Http\Requests\Admin\CouponSave;
use App\Models\Coupon;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CouponController extends Controller
{
    private function applyFiltersAndSorts(Request $request, $builder)
    {
        if ($request->has('filter')) {
            collect($request->input('filter'))->each(function ($filter) use ($builder) {
                $key = $filter['id'];
                $value = $filter['value'];
                $builder->where(function ($query) use ($key, $value) {
                    if (is_array($value)) {
                        $query->whereIn($key, $value);
                    } else {
                        $query->where($key, 'like', "%{$value}%");
                    }
                });
            });
        }

        if ($request->has('sort')) {
            collect($request->input('sort'))->each(function ($sort) use ($builder) {
                $key = $sort['id'];
                $value = $sort['desc'] ? 'DESC' : 'ASC';
                $builder->orderBy($key, $value);
            });
        }
    }
    public function fetch(Request $request)
    {
        $current = $request->input('current', 1);
        $pageSize = $request->input('pageSize', 10);
        $builder = Coupon::query();
        $this->applyFiltersAndSorts($request, $builder);
        $coupons = $builder
            ->orderBy('created_at', 'desc')
            ->paginate($pageSize, ["*"], 'page', $current);
        return $this->paginate($coupons);
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|numeric',
            'show' => 'required|boolean'
        ], [
            'id.required' => '优惠券ID不能为空',
            'id.numeric' => '优惠券ID必须为数字'
        ]);
        $coupon = Coupon::find($params['id']);
        if (!$coupon) {
            return $this->fail([404, '优惠券不存在']);
        }
        if (!$coupon->update(['show' => $params['show']])) {
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }

    public function show(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '优惠券ID不能为空',
            'id.numeric' => '优惠券ID必须为数字'
        ]);
        $coupon = Coupon::find($request->input('id'));
        if (!$coupon) {
            return $this->fail([400202, '优惠券不存在']);
        }
        $coupon->show = !$coupon->show;
        if (!$coupon->save()) {
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }

    public function generate(CouponGenerate $request)
    {
        if ($request->input('generate_count')) {
            return $this->multiGenerate($request);
        }

        $params = $request->validated();
        unset($params['generate_count']);
        if (!$request->input('id')) {
            if (!isset($params['code'])) {
                $params['code'] = Helper::randomChar(8);
            }
            if (!(new Coupon($params))->save()) {
                return $this->fail([500, '创建失败']);
            }
        } else {
            $coupon = Coupon::find($request->input('id'));
            if (!$coupon) {
                return $this->fail([404, '优惠券不存在']);
            }
            $params['code'] ??= $coupon->code;
            if (!$coupon->update($params)) {
                return $this->fail([500, '保存失败']);
            }
        }

        return $this->success(true);
    }

    private function multiGenerate(CouponGenerate $request)
    {
        $coupon = $request->validated();
        $count = (int) $coupon['generate_count'];
        unset($coupon['generate_count'], $coupon['id']);
        $coupon['created_at'] = $coupon['updated_at'] = time();
        $coupon['show'] = true;
        $planIds = empty($coupon['limit_plan_ids']) ? '不限制' : implode('/', $coupon['limit_plan_ids']);
        foreach (['limit_plan_ids', 'limit_period'] as $field) {
            if (isset($coupon[$field])) {
                $coupon[$field] = json_encode($coupon[$field], JSON_THROW_ON_ERROR);
            }
        }

        $coupons = [];
        for ($i = 0; $i < $count; $i++) {
            $coupon['code'] = Helper::randomChar(8);
            $coupons[] = $coupon;
        }
        try {
            DB::transaction(function () use ($coupons) {
                // Bound the number of placeholders for drivers with small statement limits.
                foreach (array_chunk($coupons, 50) as $batch) {
                    if (!Coupon::insert($batch)) {
                        throw new \RuntimeException('生成失败');
                    }
                }
            });
        } catch (\Exception $e) {
            report($e);
            return $this->fail([500, '生成失败']);
        }

        return response()->streamDownload(function () use ($coupons, $planIds) {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['名称', '类型', '金额或比例', '开始时间', '结束时间', '可用次数', '可用于订阅', '券码', '生成时间'], ',', '"', '');
            foreach ($coupons as $row) {
                $amount = (int) $row['type'] === 1;
                fputcsv($output, [
                    $row['name'], $amount ? '金额' : '比例', $amount ? $row['value'] / 100 : $row['value'],
                    date('Y-m-d H:i:s', $row['started_at']), date('Y-m-d H:i:s', $row['ended_at']),
                    $row['limit_use'] ?? '不限制', $planIds, $row['code'], date('Y-m-d H:i:s', $row['created_at']),
                ], ',', '"', '');
            }
            fclose($output);
        }, 'coupons.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '优惠券ID不能为空',
            'id.numeric' => '优惠券ID必须为数字'
        ]);
        $coupon = Coupon::find($request->input('id'));
        if (!$coupon) {
            return $this->fail([400202, '优惠券不存在']);
        }
        if (!$coupon->delete()) {
            return $this->fail([500, '删除失败']);
        }

        return $this->success(true);
    }
}
