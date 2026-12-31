<?php

namespace App\Support;

use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent listeners can cancel a write without throwing, even in saveOrFail().
 * Throw so the API reports a failure and the surrounding transaction rolls back.
 */
final class ModelWrite
{
    public static function save(Model $model, string $message = '保存失败'): void
    {
        if (!$model->save()) {
            throw new ApiException($message, 500);
        }
    }

    public static function delete(Model $model, string $message = '删除失败'): void
    {
        if (!$model->delete()) {
            throw new ApiException($message, 500);
        }
    }

    /**
     * Keep firstOrCreate's unique-key handling while checking both write paths.
     *
     * @template T of Model
     * @param class-string<T> $class
     * @return T
     */
    public static function updateOrCreate(string $class, array $keys, array $values): Model
    {
        $model = $class::query()->firstOrCreate($keys, $values);
        if (!$model->exists) {
            throw new ApiException('保存失败', 500);
        }
        if (!$model->wasRecentlyCreated) {
            self::save($model->fill($values));
        }

        return $model;
    }
}
