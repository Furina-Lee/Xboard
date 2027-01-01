<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CouponGenerate;
use App\Models\Coupon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
            ->orderBy('id', 'desc')
            ->paginate($pageSize, ["*"], 'page', $current);
        return $this->paginate($coupons);
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|min:1',
            'show' => 'required_without:code|boolean',
            'code' => 'sometimes|required|string|max:255',
            'original_code' => 'sometimes|required|string|max:255',
        ], [
            'id.required' => '优惠券ID不能为空',
            'id.integer' => '优惠券ID必须为数字',
            'show.required_without' => '请填写新券码或指定启用状态',
            'code.required' => '修改时券码不能为空',
            'code.string' => '券码必须为文本',
            'code.max' => '券码不能超过 255 个字符',
        ]);
        return $this->saveCoupon($params);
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
        return $this->saveCoupon($request->validated());
    }

    private function saveCoupon(array $params)
    {
        $write = function () use ($params) {
            $id = $params['id'] ?? null;
            $original = $params['original_code'] ?? null;
            $count = (int) ($params['generate_count'] ?? 0);
            unset($params['id'], $params['original_code'], $params['generate_count']);

            // Custom codes always represent one coupon, including when the form sends quantity 1.
            if ($count && !isset($params['code'])) {
                return $this->multiGenerate($params, $count);
            }

            $coupon = $id ? Coupon::lockForUpdate()->find($id) : new Coupon();
            if (!$coupon) {
                return $this->fail([404, '优惠券不存在']);
            }
            if ($original !== null && $original !== $coupon->code) {
                return $this->fail([409, '券码已被修改，请刷新列表后重试']);
            }
            if (isset($params['code']) && $params['code'] !== $coupon->code
                && Coupon::where('code', $params['code'])->exists()) {
                throw ValidationException::withMessages(['code' => '券码已存在，请换一个券码']);
            }
            if (!$id) {
                $params['code'] ??= $this->randomCodes(1)[0];
                $params['show'] = false;
            }
            if (!$coupon->fill($params)->save()) {
                return $this->fail([500, $id ? '保存失败' : '创建失败']);
            }
            return $this->success(true);
        };

        try {
            // Older installations have no unique index on code. Serialize allocations
            // through commit without changing existing coupons or locking redemptions.
            if (isset($params['id']) && !isset($params['code'])) {
                return DB::transaction($write);
            }
            return Cache::lock('admin:coupon:codes', 30)->block(3, fn () => DB::transaction($write));
        } catch (LockTimeoutException) {
            return $this->fail([409, '其他管理员正在保存优惠券，请稍后重试']);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => '券码已存在，请换一个券码']);
        } catch (QueryException $e) {
            report($e);
            return $this->fail([500, '优惠券写入数据库失败，请检查表结构和服务端日志']);
        }
    }

    /** @return list<string> */
    private function randomCodes(int $count): array
    {
        $codes = [];
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $needed = $count - count($codes);
            for ($i = 0; $i < $needed; $i++) {
                $code = Str::random(8);
                $codes[strtolower($code)] = $code;
            }
            foreach (Coupon::whereIn('code', array_values($codes))->pluck('code') as $existing) {
                unset($codes[strtolower($existing)]);
            }
            if (count($codes) === $count) {
                return array_values($codes);
            }
        }
        throw ValidationException::withMessages(['code' => '生成的券码重复，请重新生成']);
    }

    private function multiGenerate(array $coupon, int $count)
    {
        $coupon['created_at'] = $coupon['updated_at'] = time();
        $coupon['show'] = true;
        $planIds = empty($coupon['limit_plan_ids']) ? '不限制' : implode('/', $coupon['limit_plan_ids']);
        foreach (['limit_plan_ids', 'limit_period'] as $field) {
            if (isset($coupon[$field])) {
                $coupon[$field] = json_encode($coupon[$field], JSON_THROW_ON_ERROR);
            }
        }

        $coupons = [];
        foreach ($this->randomCodes($count) as $code) {
            $coupon['code'] = $code;
            $coupons[] = $coupon;
        }
        // Bound the number of placeholders for drivers with small statement limits.
        foreach (array_chunk($coupons, 50) as $batch) {
            if (!Coupon::insert($batch)) {
                throw ValidationException::withMessages(['generate_count' => '批量生成优惠券失败']);
            }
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
