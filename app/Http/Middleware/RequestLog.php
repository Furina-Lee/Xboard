<?php

namespace App\Http\Middleware;

use App\Models\AdminAuditLog;
use App\Support\AuditLogRedactor;
use App\Support\ExperimentalFeatures;
use Closure;

class RequestLog
{
    private const SENSITIVE_KEYS = ['password', 'token', 'secret', 'key', 'api_key'];

    public function handle($request, Closure $next)
    {
        if ($request->method() !== 'POST') {
            return $next($request);
        }

        $response = $next($request);

        try {
            $admin = $request->user();
            if (!$admin || !$admin->is_admin) {
                return $response;
            }

            $action = $this->resolveAction($request->path());
            $data = collect($request->all())->except(self::SENSITIVE_KEYS)->toArray();

            $experimental = ExperimentalFeatures::enabled();
            if ($experimental) {
                if ($action === 'user.batchUpdate' && (!$request->filled('confirmation') || !$response->isSuccessful())) {
                    return $response;
                }
                unset($data['confirmation']);
                $data = AuditLogRedactor::redact($data);
                if (str_starts_with($action, 'vps.')) {
                    // Notes and supplier links are free text. Keep only the asset reference.
                    $data = array_intersect_key($data, array_flip(['id', 'name', 'provider', 'status', 'USD', 'JPY']));
                }
            }

            $paymentSave = $request->is('*/payment/save');
            if ($paymentSave) {
                unset($data['config']);
            }

            AdminAuditLog::insert([
                'admin_id' => $admin->id,
                'action' => $action,
                'method' => $request->method(),
                'uri' => ($paymentSave || $experimental) ? $request->getPathInfo() : $request->getRequestUri(),
                'request_data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'ip' => $request->getClientIp(),
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Audit log write failed', ['exception' => $e::class]);
        }

        return $response;
    }

    private function resolveAction(string $path): string
    {
        // api/v2/{secure_path}/user/update → user.update
        $path = preg_replace('#^api/v[12]/[^/]+/#', '', $path);
        // gift-card/create-template → gift_card.create_template
        $path = str_replace('-', '_', $path);
        // user/update → user.update, server/manage/sort → server_manage.sort
        $segments = explode('/', $path);
        $method = array_pop($segments);
        $resource = implode('_', $segments);

        return $resource . '.' . $method;
    }
}
