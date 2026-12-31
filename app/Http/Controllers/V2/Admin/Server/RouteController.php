<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\ServerRoute;
use App\Support\ModelWrite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RouteController extends Controller
{
    private static function matchLines(mixed $lines): array
    {
        // An older editor removed empty lines without reindexing, so the JSON can be an object.
        return collect($lines)
            ->filter(fn ($line) => is_scalar($line) && trim((string) $line) !== '')
            ->map(fn ($line) => (string) $line)
            ->values()->all();
    }

    public function fetch(Request $request)
    {
        $routes = ServerRoute::get()->each(function (ServerRoute $route) {
            $route->match = self::matchLines($route->match);
        });
        return [
            'data' => $routes
        ];
    }

    public function save(Request $request)
    {
        $params = $request->validate([
            'remarks' => 'required',
            'match' => 'required|array',
            'action' => 'required|in:block,direct,dns,proxy',
            'action_value' => 'nullable'
        ], [
            'remarks.required' => '备注不能为空',
            'match.required' => '匹配值不能为空',
            'action.required' => '动作类型不能为空',
            'action.in' => '动作类型参数有误'
        ]);
        $params['match'] = self::matchLines($params['match']);
        if (!$params['match']) {
            return $this->fail([422, '请至少填写一条匹配规则']);
        }
        if ($request->input('id')) {
            try {
                $route = ServerRoute::find($request->input('id'));
                if (!$route) {
                    return $this->fail([404, '路由已删除或不存在']);
                }
                ModelWrite::save($route->fill($params));
                return $this->success(true);
            } catch (\Exception $e) {
                Log::error($e);
                return $this->fail([500,'保存失败']);
            }
        }
        try{
            ModelWrite::save(new ServerRoute($params), '创建失败');
            return $this->success(true);
        }catch(\Exception $e){
            Log::error($e);
            return $this->fail([500,'创建失败']);
        }
    }

    public function drop(Request $request)
    {
        $route = ServerRoute::find($request->input('id'));
        if (!$route) throw new ApiException('路由不存在');
        if (!$route->delete()) throw new ApiException('删除失败');
        return [
            'data' => true
        ];
    }
}
