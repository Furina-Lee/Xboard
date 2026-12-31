<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ServerSave;
use App\Models\Server;
use App\Support\ModelWrite;
use App\Models\ServerGroup;
use App\Services\AdminSortService;
use App\Services\NodeSyncService;
use App\Services\ServerService;
use App\Utils\Helper;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ManageController extends Controller
{
    public function getNodes(Request $request)
    {
        $servers = ServerService::getAllServers();
        $ids = $servers->pluck('group_ids')->flatten(1)->filter()->unique()->values();
        $groups = ServerGroup::whereIn('id', $ids)->get(['name', 'id'])->keyBy('id');
        foreach ($servers as $server) {
            $server->setRelation('groups', $groups->only($server->group_ids ?? [])->values());
        }
        return $this->success($servers);
    }

    public function sort(Request $request)
    {
        $items = $request->validate([
            '*.id' => 'required|integer|min:1|distinct',
            '*.order' => 'required|integer|min:0',
        ]);
        AdminSortService::savePositions(Server::class, array_column($items, 'order', 'id'));
        return $this->success(true);
    }

    public function save(ServerSave $request)
    {
        $params = $request->validated();
        if ($params['type'] === Server::TYPE_MX && data_get($params, 'protocol_settings.network') === 'mc1') {
            $params['protocol_settings'] = Helper::withMc1Defaults($params['protocol_settings']);
        }

        $id = (int) ($params['id'] ?? 0);
        unset($params['id']);
        try {
            DB::transaction(function () use ($params, $id) {
                // Parent and child are locked in the same order as bulk deletion.
                $ids = array_filter([$id, $params['parent_id'] ?? null]);
                $rows = Server::whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $server = $id ? $rows->get($id) : new Server();
                if (!$server) {
                    throw new ApiException('服务器不存在', 404);
                }
                if (!empty($params['parent_id'])) {
                    $parent = $rows->get($params['parent_id']);
                    if (!$parent || $parent->parent_id || $parent->id === $id || $parent->type !== $params['type']) {
                        throw new ApiException('请选择同协议的有效父节点', 422);
                    }
                }
                if ($id && (!empty($params['parent_id']) || $server->type !== $params['type'])
                    && Server::where('parent_id', $id)->exists()) {
                    throw new ApiException('请先解除已有子节点的关联，再更改协议或设置父节点', 422);
                }
                if (!$server->fill($params)->save()) {
                    throw new ApiException('保存失败', 500);
                }
            });
            return $this->success(true);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, $id ? '保存失败' : '创建失败']);
        }
    }

    public function update(Request $request)
    {
        $this->normalizeMachineId($request);
        $params = $request->validate([
            'id' => 'required|integer',
            'show' => 'nullable|integer',
            'machine_id' => 'nullable|integer|exists:v2_server_machine,id',
            'enabled' => 'nullable|boolean',
        ]);

        if (count($params) === 1) {
            return $this->fail([422, '没有可更新的节点字段']);
        }
        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        if (array_key_exists('show', $params)) {
            $server->show = (int) $params['show'];
        }
        if (array_key_exists('machine_id', $params)) {
            $server->machine_id = $params['machine_id'] ?: null;
        }
        if (array_key_exists('enabled', $params)) {
            $server->enabled = (bool) $params['enabled'];
        }

        if (!$server->save()) {
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    /**
     * 删除
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);
        DB::transaction(function () use ($request) {
            $node = Server::whereKey($request->id)->lockForUpdate()->first();
            if (!$node) {
                throw new ApiException('服务器不存在', 404);
            }
            $this->checkRemainingChildren([$node->id]);
            if ($node->delete() === false) {
                throw new ApiException('删除失败', 500);
            }
        });

        return $this->success(true);
    }

    /**
     * 批量删除节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function batchDelete(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $ids = $request->input('ids');
        if (empty($ids)) {
            return $this->fail([400, '请选择要删除的节点']);
        }

        try {
            DB::transaction(function () use ($ids) {
                $nodes = $this->lockBatch($ids, ['id', 'machine_id']);
                $this->checkRemainingChildren($ids);
                $machines = $nodes->pluck('machine_id')->filter()->unique();
                if (Server::whereIn('id', $ids)->delete() !== $nodes->count()) {
                    throw new \RuntimeException('批量删除失败');
                }
                // Bulk deletion skips the model observer. Publish the final list once per machine.
                DB::afterCommit(function () use ($machines) {
                    foreach ($machines as $machineId) {
                        NodeSyncService::notifyMachineNodesChanged($machineId);
                    }
                });
            });
            return $this->success(true);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量删除失败']);
        }
    }

    /**
     * 重置节点流量
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function resetTraffic(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);

        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        try {
            $server->u = 0;
            $server->d = 0;
            ModelWrite::save($server, '重置失败');
            
            Log::info("Server {$server->id} ({$server->name}) traffic reset by admin");
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '重置失败']);
        }
    }

    /**
     * 批量重置节点流量
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function batchResetTraffic(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $ids = $request->input('ids');
        if (empty($ids)) {
            return $this->fail([400, '请选择要重置的节点']);
        }

        try {
            DB::transaction(function () use ($ids) {
                $this->lockBatch($ids, ['id']);
                Server::whereIn('id', $ids)->update(['u' => 0, 'd' => 0]);
            });

            Log::info("Servers " . implode(',', $ids) . " traffic reset by admin");
            return $this->success(true);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量重置失败']);
        }
    }

    /**
     * 批量更新节点属性（show等）
     */
    public function batchUpdate(Request $request)
    {
        $this->normalizeMachineId($request);
        $params = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
            'show' => 'nullable|integer|in:0,1',
            'enabled' => 'nullable|boolean',
            'machine_id' => 'nullable|integer|exists:v2_server_machine,id',
        ]);

        $ids = $params['ids'];
        if (empty($ids)) {
            return $this->fail([400, '请选择要更新的节点']);
        }

        $update = [];
        if (array_key_exists('show', $params) && $params['show'] !== null) {
            $update['show'] = (int) $params['show'];
        }
        if (array_key_exists('enabled', $params) && $params['enabled'] !== null) {
            $update['enabled'] = (bool) $params['enabled'];
        }
        if (array_key_exists('machine_id', $params)) {
            $update['machine_id'] = $params['machine_id'] ?: null;
        }

        if (empty($update)) {
            return $this->fail([400, '没有可更新的字段']);
        }

        try {
            DB::transaction(function () use ($ids, $update) {
                foreach ($this->lockBatch($ids) as $server) {
                    if (!$server->update($update)) {
                        throw new ApiException('批量更新失败', 500);
                    }
                }
            });
            return $this->success(true);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量更新失败']);
        }
    }

    private function normalizeMachineId(Request $request): void
    {
        if (in_array($request->input('machine_id'), [0, '0'], true)) {
            $request->merge(['machine_id' => null]);
        }
    }

    /** @return Collection<int,Server> */
    private function lockBatch(array $ids, array $columns = ['*']): Collection
    {
        $nodes = Server::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get($columns);
        if ($nodes->count() !== count(array_unique($ids))) {
            throw new ApiException('节点列表已变化，请刷新后重试', 409);
        }
        return $nodes;
    }

    private function checkRemainingChildren(array $ids): void
    {
        if (Server::whereIn('parent_id', $ids)->whereNotIn('id', $ids)->exists()) {
            throw new ApiException('仍有子节点使用该父节点，请先解除关联或一并删除', 409);
        }
    }

    /**
     * 复制节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function copy(Request $request)
    {
        $request->validate(['id' => 'required|integer']);
        $server = Server::find($request->input('id'));
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        $copiedServer = $server->replicate();
        if ($server->type === Server::TYPE_MX && data_get($server->protocol_settings, 'network') === 'mc1') {
            $copiedServer->protocol_settings = Helper::withMc1Defaults($server->protocol_settings, newPath: true);
        }
        // A hidden node is still started by the machine. Preserve the binding
        // but wait for the administrator to configure a different listen port.
        $copiedServer->show = false;
        $copiedServer->enabled = false;
        $copiedServer->code = null;
        $copiedServer->u = 0;
        $copiedServer->d = 0;
        ModelWrite::save($copiedServer, '复制节点失败');

        return $this->success(true);
    }

    /**
     * Generate ECH (Encrypted Client Hello) key pair.
     * Returns PEM-encoded ECH key (server-side) and ECH config (client-side).
     */
    public function generateEchKey(Request $request)
    {
        $publicName = $request->input('public_name', 'ech.example.com');
        if (strlen($publicName) < 1 || strlen($publicName) > 253) {
            throw new ApiException('public_name must be a valid domain (1-253 bytes)');
        }

        // Generate X25519 key pair
        $privateKey = random_bytes(32);
        $publicKey = sodium_crypto_scalarmult_base($privateKey);

        $configId = random_int(0, 255);

        // Build ECHConfigContents (draft-ietf-tls-esni-18)
        $contents = '';
        $contents .= pack('C', $configId);                // config_id
        $contents .= pack('n', 0x0020);                   // kem_id: DHKEM(X25519)
        $contents .= pack('n', 32) . $publicKey;          // public_key (length-prefixed)
        // cipher_suites: 2 suites × 4 bytes = 8 bytes
        $contents .= pack('n', 8);                        // cipher_suites byte length
        $contents .= pack('nn', 0x0001, 0x0001);          // HKDF-SHA256 + AES-128-GCM
        $contents .= pack('nn', 0x0001, 0x0003);          // HKDF-SHA256 + ChaCha20Poly1305
        $contents .= pack('C', 0);                        // max_name_length
        $contents .= pack('C', strlen($publicName)) . $publicName;
        $contents .= pack('n', 0);                        // extensions: empty

        // ECHConfig = version(2) + length(2) + contents
        $echConfig = pack('n', 0xfe0d) . pack('n', strlen($contents)) . $contents;

        // ECHConfigList = total_length(2) + configs
        $echConfigList = pack('n', strlen($echConfig)) . $echConfig;

        // ECH Keys = private_key_len(2) + key(32) + config_len(2) + config
        $echKeysPayload = pack('n', 32) . $privateKey . pack('n', strlen($echConfig)) . $echConfig;

        $keyPem = "-----BEGIN ECH KEYS-----\n"
            . chunk_split(base64_encode($echKeysPayload), 64, "\n")
            . "-----END ECH KEYS-----";

        $configPem = "-----BEGIN ECH CONFIGS-----\n"
            . chunk_split(base64_encode($echConfigList), 64, "\n")
            . "-----END ECH CONFIGS-----";

        return $this->success([
            'key' => $keyPem,
            'config' => $configPem,
        ]);
    }
}
