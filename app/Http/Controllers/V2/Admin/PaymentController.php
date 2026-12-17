<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\EpayProtocol;
use App\Services\EpayVerification;
use App\Support\ExperimentalFeatures;
use App\Support\SecretFields;
use App\Services\PaymentService;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function getPaymentMethods()
    {
        $methods = [];

        $pluginMethods = PaymentService::getAllPaymentMethodNames();
        $methods = array_merge($methods, $pluginMethods);

        return $this->success(array_unique($methods));
    }

    public function fetch()
    {
        $payments = Payment::orderBy('sort', 'ASC')->get()->makeVisible('config');
        $experimental = ExperimentalFeatures::enabled();
        foreach ($payments as $k => $v) {
            if ($experimental && is_array($v->config)) {
                $v->config = SecretFields::mask($v->config);
            }
            $notifyUrl = url("/api/v1/guest/payment/notify/{$v->payment}/{$v->uuid}");
            if ($v->notify_domain) {
                $parseUrl = parse_url($notifyUrl);
                $notifyUrl = $v->notify_domain . $parseUrl['path'];
            }
            if (in_array($v->payment, ['EPay', 'EPays'], true) && is_array($v->config)) {
                $config = $v->config;
                unset($config['merchant_private_key']);
                $v->config = $config;
            }
            $payments[$k]['notify_url'] = $notifyUrl;
        }
        return $this->success($payments);
    }

    public function getPaymentForm(Request $request)
    {
        try {
            $paymentService = new PaymentService($request->input('payment'), $request->input('id'));
            return $this->success(collect($paymentService->form()));
        } catch (\Exception $e) {
            return $this->fail([400, '支付方式不存在或未启用']);
        }
    }

    public function show(Request $request)
    {
        $payment = Payment::find($request->input('id'));
        if (!$payment)
            return $this->fail([400202, '支付方式不存在']);
        $payment->enable = !$payment->enable;
        if (!$payment->save())
            return $this->fail([500, '保存失败']);
        return $this->success(true);
    }

    public function save(Request $request)
    {
        if (!admin_setting('app_url')) {
            return $this->fail([400, '请在站点配置中配置站点地址']);
        }
        $params = $request->validate([
            'name' => 'required',
            'icon' => 'nullable',
            'payment' => 'required',
            'config' => 'required',
            'notify_domain' => 'nullable|url',
            'handling_fee_fixed' => 'nullable|integer',
            'handling_fee_percent' => 'nullable|numeric|between:0,100'
        ], [
            'name.required' => '显示名称不能为空',
            'payment.required' => '网关参数不能为空',
            'config.required' => '配置参数不能为空',
            'notify_domain.url' => '自定义通知域名格式有误',
            'handling_fee_fixed.integer' => '固定手续费格式有误',
            'handling_fee_percent.between' => '百分比手续费范围须在0-100之间'
        ]);
        $payment = null;
        if ($request->input('id')) {
            $payment = Payment::find($request->input('id'));
            if (!$payment)
                return $this->fail([400202, '支付方式不存在']);
        }
        $epay = in_array($params['payment'], ['EPay', 'EPays'], true);
        $saved = $payment && $payment->payment === $params['payment'] && is_array($payment->config)
            ? $payment->config : [];
        if (is_array($params['config'])) {
            $config = $params['config'];
            $experimental = ExperimentalFeatures::enabled();
            $retain = $saved;
            if ($epay) {
                // V2 private keys remain exclusively under EpayProtocol's encrypted storage rules.
                unset($retain['merchant_private_key']);
                if (($config['merchant_private_key'] ?? null) === SecretFields::MASK) {
                    $config['merchant_private_key'] = '';
                }
                $reuseKey = ($config['key'] ?? null) === SecretFields::MASK || ($experimental && blank($config['key'] ?? null));
                if ($reuseKey && isset($retain['key']) && ((string) ($retain['pid'] ?? '') !== trim((string) ($config['pid'] ?? ''))
                    || EpayVerification::gateway($retain['url'] ?? '') !== EpayVerification::gateway($config['url'] ?? ''))) {
                    $retain = [];
                }
            }
            $params['config'] = SecretFields::restore($config, $retain, $experimental);
        }
        if ($epay) {
            if (!is_array($params['config'])) {
                throw new ApiException('易支付配置格式错误。');
            }
            $params['config'] = EpayProtocol::forStorage($params['config'], $saved);
        }
        try {
            if ($payment) {
                $payment->update($params);
            } else {
                $params['uuid'] = Helper::randomChar(8);
                Payment::create($params);
            }
        } catch (\Exception $e) {
            // SQL exception messages may include the full payment configuration.
            Log::error('Payment configuration save failed', ['exception' => $e::class]);
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }

    public function drop(Request $request)
    {
        $payment = Payment::find($request->input('id'));
        if (!$payment)
            return $this->fail([400202, '支付方式不存在']);
        return $this->success($payment->delete());
    }


    public function sort(Request $request)
    {
        $request->validate([
            'ids' => 'required|array'
        ], [
            'ids.required' => '参数有误',
            'ids.array' => '参数有误'
        ]);
        try {
            DB::beginTransaction();
            foreach ($request->input('ids') as $k => $v) {
                if (!Payment::find($v)->update(['sort' => $k + 1])) {
                    throw new \Exception();
                }
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }
}
