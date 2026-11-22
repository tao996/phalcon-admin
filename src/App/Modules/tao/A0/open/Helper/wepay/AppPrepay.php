<?php

namespace App\Modules\tao\A0\open\Helper\wepay;

use App\Modules\tao\A0\open\Models\OpenOrder;
use App\Modules\tao\TaoAppService;
use Phax\Support\Exception\BusinessException;
use Phax\Support\Exception\LogException;
use Phax\Support\Validate;

/**
 * 开放平台移动应用（APP）下单服务
 *
 * APP 支付与 JSAPI/小程序支付的区别：
 * - 下单接口为 /v3/pay/transactions/app，且不需要 payer.openid；
 * - 调起支付参数由 Utils::buildAppConfig 生成（package=Sign=WXPay）。
 *
 * @link https://pay.weixin.qq.com/docs/merchant/apis/app-payment/direct-merchant/create.html
 */
class AppPrepay extends AbstractWepay
{
    public OpenOrder $order;
    public string $notify_url = '';

    public function setNotifyUrl(string $notify_url): static
    {
        $this->notify_url = $notify_url;
        return $this;
    }

    /**
     * 创建订单数据（订单未保存）
     * @param int $amount 金额（分）
     * @param array{description:string} $metadata
     */
    public function createOrder(int $amount, array $metadata): OpenOrder
    {
        $order = new OpenOrder();
        $order->appid = $this->appid;
        $order->channel = OpenOrder::ChannelWepay;
        $order->trade_type = OpenOrder::TradeTypeApp;
        $order->mchid = $this->mchid;
        $order->amount = $amount;
        $order->metadata = json_encode($metadata);
        return $order;
    }

    /**
     * 生成 APP 支付参数
     * @param OpenOrder $order
     * @param array{description:string,notify_url?:string} $payData
     * @param bool $demo 测试环境下可使用演示回调地址
     * @return array{appid:string,partnerid:string,prepayid:string,noncestr:string,timestamp:int,package:string,sign:string}
     * @throws \Exception
     */
    public function prepay(OpenOrder $order, array $payData, bool $demo = false): array
    {
        Validate::checkData($payData, [
            'description|商品描述' => 'required',
        ]);
        $notify_url = $this->notify_url;
        if (empty($notify_url)) {
            if (!empty($payData['notify_url'])) {
                $notify_url = $payData['notify_url'];
            } elseif ($demo) {
                $notify_url = TaoAppService::openUrlHelper()
                    ->appNotifyURL($order->appid, $order->mchid);
            }
        }
        if (empty($notify_url)) {
            throw new BusinessException('notify_url 不能为空');
        }
        if ($order->amount < 1) {
            throw new BusinessException('订单金额不能小于1分');
        }
        if (!$order->create()) {
            throw new LogException('创建订单失败', [
                'errors' => $order->getErrors(),
                'order' => $order->toArray(),
                'payData' => $payData,
            ]);
        }

        $postData = [
            'appid' => $order->appid,
            'mchid' => $order->mchid,
            'out_trade_no' => $order->getOutTradeNo(),
            'amount' => [
                'total' => $order->amount,
                'currency' => OpenOrder::CURRENCY[$order->currency] ?? 'CNY',
            ],
            'description' => $payData['description'],
            'notify_url' => $notify_url,
        ];

        $wepayServer = $this->getWechatServer();
        $data = $wepayServer->appPrepay($postData);
        $order->response = json_encode($data);
        if (!$order->save()) {
            throw new LogException('保存订单失败', [
                'errors' => $order->getErrors(),
                'order' => $order->toArray(),
                'data' => $data,
            ]);
        }
        $this->order = $order;
        return $wepayServer->appPayParams($data['prepay_id']);
    }
}
