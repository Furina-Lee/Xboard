<?php

namespace App\Services;

use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class AdminSortService
{
    /** @param class-string<Model> $model */
    public static function byIds(string $model, mixed $ids, bool $timestamps = true): void
    {
        validator(['ids' => $ids], [
            'ids' => 'required|array|list',
            'ids.*' => 'required|integer|min:1|distinct',
        ])->validate();
        self::savePositions($model, array_combine($ids, range(1, count($ids))), $timestamps);
    }

    /**
     * Lock in primary key order even when two editors submit opposite sequences.
     * A deleted row invalidates the ordering before any of the other rows change.
     *
     * @param class-string<Model> $model
     * @param array<int, int> $positions
     */
    public static function savePositions(string $model, array $positions, bool $timestamps = true): void
    {
        DB::transaction(function () use ($model, $positions, $timestamps) {
            $rows = $model::query()->whereKey(array_keys($positions))->orderBy('id')->lockForUpdate()->get();
            if ($rows->count() !== count($positions)) {
                throw new ApiException('列表中有记录已删除，请刷新后重新排序', 409);
            }
            foreach ($rows as $row) {
                $row->timestamps = $timestamps;
                $row->setAttribute('sort', (int) $positions[$row->getKey()]);
                if ($row->isDirty('sort') && !$row->save()) {
                    throw new ApiException('排序保存失败', 500);
                }
            }
        });
    }
}
