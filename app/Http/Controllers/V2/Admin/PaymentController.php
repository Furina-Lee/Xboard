<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\AdminSortService;
use App\Services\EpayProtocol;
use App\Services\EpayVerification;
use App\Support\SecretFields;
use App\Support\ModelWrite;
use App\Services\PaymentService;
use App\Utils\Helper;
use Illuminate\Http\Request;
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
        foreach ($payments as $payment) {
            $config = SecretFields::mask($payment->configuration() ?? []);
            if (in_array($payment->payment, ['EPay', 'EPays'], true)) {
                unset($config['merchant_private_key']);
            }
            $payment->config = $config;
            $payment['notify_url'] = PaymentService::notificationUrl($payment->payment, $payment->uuid, $payment->notify_domain);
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
        if (!$payment->enable && !$payment->hasValidFees()) {
            return $this->fail([400, '手续费配置无效，请核对固定手续费和费率后再启用。']);
        }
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
            'handling_fee_fixed' => 'nullable|integer|between:0,2147483647',
            'handling_fee_percent' => 'nullable|numeric|between:0,99.99|decimal:0,2'
        ], [
            'name.required' => '显示名称不能为空',
            'payment.required' => '网关参数不能为空',
            'config.required' => '配置参数不能为空',
            'notify_domain.url' => '自定义通知域名格式有误',
            'handling_fee_fixed.integer' => '固定手续费格式有误',
            'handling_fee_fixed.between' => '固定手续费须为 0 至 2147483647 分',
            'handling_fee_percent.between' => '百分比手续费须为 0 至 99.99',
            'handling_fee_percent.decimal' => '百分比手续费最多保留两位小数'
        ]);
        $payment = null;
        if ($request->input('id')) {
            $payment = Payment::find($request->input('id'));
            if (!$payment)
                return $this->fail([400202, '支付方式不存在']);
        }
        $epay = in_array($params['payment'], ['EPay', 'EPays'], true);
        $saved = $payment && $payment->payment === $params['payment']
            ? ($payment->configuration() ?? []) : [];
        if (is_array($params['config'])) {
            $config = $params['config'];
            $retain = $saved;
            if ($epay) {
                // V2 private keys remain exclusively under EpayProtocol's encrypted storage rules.
                unset($retain['merchant_private_key']);
                if (($config['merchant_private_key'] ?? null) === SecretFields::MASK) {
                    $config['merchant_private_key'] = '';
                }
                $reuseKey = ($config['key'] ?? null) === SecretFields::MASK || blank($config['key'] ?? null);
                if ($reuseKey && isset($retain['key']) && ((string) ($retain['pid'] ?? '') !== trim((string) ($config['pid'] ?? ''))
                    || EpayVerification::gateway($retain['url'] ?? '') !== EpayVerification::gateway($config['url'] ?? ''))) {
                    $retain = [];
                }
            }
            $params['config'] = SecretFields::restore($config, $retain, true);
        }
        if ($epay) {
            if (!is_array($params['config'])) {
                throw new ApiException('易支付配置格式错误。');
            }
            $params['config'] = EpayProtocol::forStorage($params['config'], $saved);
        }
        try {
            if (!$payment) {
                $payment = new Payment();
                $params['uuid'] = Helper::randomChar(8);
            }
            $payment->fill($params);
            if (!$payment->hasValidFees()) {
                return $this->fail([422, '手续费超出可用范围，请核对固定手续费和费率。']);
            }
            if (!$payment->save()) {
                return $this->fail([500, '保存失败']);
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
        ModelWrite::delete($payment);
        return $this->success(true);
    }


    public function sort(Request $request)
    {
        AdminSortService::byIds(Payment::class, $request->input('ids'));
        return $this->success(true);
    }
}
