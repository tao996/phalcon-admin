<?php

namespace App\Modules\tao\A0\open\Helper\Libs;

use App\Modules\tao\TaoAppService;
use EasyWeChat\Pay\Message;
use Phax\Support\Exception\BusinessException;
use Phax\Support\Exception\LogException;
use Phax\Support\Logger;

/**
 * 微信支付服务（负责与微信服务器交互）
 * 此文件通常不需要测试
 */
class WepayServer implements WepayServerInterface
{
    public \EasyWeChat\Pay\Application $app;

    public function __construct(public string $appid, public string $mchid)
    {
        if (empty($this->appid)) {
            throw new BusinessException('wechat pay helper appid is empty');
        }
        if (empty($this->mchid)) {
            throw new BusinessException('wechat pay helper mchid is empty');
        }
    }

    private function getApplication(): \EasyWeChat\Pay\Application
    {
        if (empty($this->app)) {
            $this->app = TaoAppService::applicationHelper()->getPay($this->appid, $this->mchid);
        }
        return $this->app;
    }

    private function checkClientResponseData(string $title, array $responseData, mixed $postData): void
    {
        if (!empty($responseData['code']) && !empty($responseData['message'])) {
            throw new BusinessException($responseData['message']);
        } elseif (IS_DEBUG) {
            Logger::debug($title, $postData, $responseData);
        }
    }

    /**
     * 创建 JSAPI 订单
     * @link https://pay.weixin.qq.com/docs/merchant/apis/jsapi-payment/direct-merchant/create.html
     * @param array $postData
     * @return array{prepay_id:string} 需要再次调用 repay 方法
     * @throws \Exception
     */
    public function prepay(array $postData): array
    {
        return $this->requestPrepay('/v3/pay/transactions/jsapi', $postData, '微信创建订单', 'jsapi');
    }

    /**
     * 创建 APP 订单
     * @link https://pay.weixin.qq.com/docs/merchant/apis/app-payment/direct-merchant/create.html
     * @param array $postData APP 支付不需要 payer.openid
     * @return array{prepay_id:string} 需要再次调用 appPayParams 方法
     * @throws \Exception
     */
    public function appPrepay(array $postData): array
    {
        return $this->requestPrepay('/v3/pay/transactions/app', $postData, '微信 APP 创建订单', 'APP');
    }

    /**
     * 下单请求的公共实现：发起请求 + 验签 + 校验 prepay_id
     * @throws \Exception
     */
    private function requestPrepay(string $endpoint, array $postData, string $title, string $scene): array
    {
        $app = $this->getApplication();
        $response = $app->getClient()->postJson($endpoint, $postData);
        $data = $response->toArray(false); // Array
        $this->checkClientResponseData($title, $data, $postData);
        try {
            // 验证返回值签名
            $app->getValidator()->validate($response->toPsrResponse());
        } catch (\Exception $e) {
            throw new LogException("微信 {$scene} 支付签名验证失败", [
                'app' => $app->getConfig()->all(),
                'postData' => $postData,
                'data' => $data
            ], previous: $e);
        }
        if (!isset($data['prepay_id'])) {
            throw new LogException('创建订单时生成 prepayId 错误',
                [
                    'app' => $app->getConfig()->all(), 'postData' => $postData, 'data' => $data,
                ]);

        }
        return $data;
    }

    /**
     * 生成 APP 调起支付参数
     * @link https://pay.weixin.qq.com/docs/merchant/apis/app-payment/app-payment.html
     * @return array{appid:string,partnerid:string,prepayid:string,noncestr:string,timestamp:int,package:string,sign:string}
     * @throws \Exception
     */
    public function appPayParams(string $prepayId): array
    {
        $app = $this->getApplication();
        return $app->getUtils()->buildAppConfig($prepayId, $app->getConfig()->get('app_id'));
    }

    /**
     * 订单支付回调
     * @param callable(array):void $callback
     * @return \Phalcon\Http\ResponseInterface
     * @throws \Exception
     */
    public function notify(callable $callback)
    {
        $app = $this->getApplication();
        $server = $app->getserver();
        // https://easywechat.com/6.x/pay/index.html#签名验证
        $server->handlePaid(function (Message $message, \Closure $next) use ($callback, $app) {
            /**
             * @var array{mchid:string,appid:string,out_trade_no:string,transaction_id:string,trade_type:string,trade_state:string,trade_state_desc:string,bank_type:string,attach:string,success_time:string,payer:array{openid:string},amount:array{total:int,payer_total:int,currency:string,payer_currency:string}} $data
             */
            $data = $message->toArray();
            /* Array (
                [mchid] => 123456789
                [appid] => wx123456789
                [out_trade_no] => xxx
                [transaction_id] => xxx
                [trade_type] => JSAPI
                [trade_state] => SUCCESS
                [trade_state_desc] => 支付成功
                [bank_type] => OTHERS
                [attach] =>
                [success_time] => 2024-08-29T23:40:38+08:00
                [payer] => Array
                    (
                        [openid] => xxx
                    )

                [amount] => Array
                    (
                        [total] => 10
                        [payer_total] => 10
                        [currency] => CNY
                        [payer_currency] => CNY
                    )

            )
             */
            try {
                // 推送消息签名验证
                $app->getValidator()->validate($app->getRequest());
                // 验证通过，其它业务
                $callback($data);
            } catch (\Exception $e) {
                Logger::error('微信支付推送消息通知验证失败', [
                    'data' => $data,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTrace(),
                ]);
            }
            return $next($message);
        });
        return TaoAppService::wechatHelper()->response($server->serve());
    }

    /**
     * 退款回调
     * https://easywechat.com/6.x/pay/server.html#%E9%80%80%E6%AC%BE%E6%88%90%E5%8A%9F%E4%BA%8B%E4%BB%B6
     * @param callable $callback
     * @return \Phalcon\Http\ResponseInterface
     * @throws \Exception
     */
    public function refundNotify(callable $callback)
    {
        if (IS_DEBUG) {
            Logger::debug('准备处理微信退款通知');
        }
        $app = $this->getApplication();
        $server = $app->getserver();
        $server->handleRefunded(function (Message $message, \Closure $next) use ($callback, $app) {
            $data = $message->toArray();
            try {
                $app->getValidator()->validate($app->getRequest());
                $callback($data);
            } catch (\Exception $e) {
                Logger::error('退款回调验证失败', [
                    'data' => $data,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTrace(),
                ]);
            }
            // $message->out_trade_no 获取商户订单号
            // $message->payer['openid'] 获取支付者 openid
            return $next($message);
        });

// 默认返回 ['code' => 'SUCCESS', 'message' => '成功']
        return TaoAppService::wechatHelper()->response($server->serve());
    }

    /**
     * 生成重新支付参数
     * @param string $prepayId
     * @return array
     */
    public function repay(string $prepayId)
    {
        $app = $this->getApplication();
        $utils = $app->getUtils();
        return $utils->buildBridgeConfig($prepayId, $app->getConfig()->get('app_id'));
    }

    /**
     * 订单查询
     * @param string $outTradeNo
     * @return mixed
     */
    public function queryByOutTradeNo(string $outTradeNo)
    {
        if (empty($outTradeNo)) {
            throw new BusinessException('订单号查询时 out_trade_no is empty');
        }
        $app = $this->getApplication();
        $response = $app->getClient()->get("/v3/pay/transactions/out-trade-no/{$outTradeNo}", [
            'mchid' => $this->mchid,
        ]);
        $data = $response->toArray(false);
        $this->checkClientResponseData('订单商户号查询:', $data, ['out_trade_no' => $outTradeNo]);
        try {
            /**
             * @var \EasyWeChat\Kernel\HttpClient\Response $response
             */
            $app->getValidator()->validate($response->toPsrResponse());
        } catch (\Exception $e) {
            throw new LogException('查询订单时验证签名失败', [
                'mch' => $this->mchid, 'out_trade_no' => $outTradeNo,
                'data' => $data
            ], previous: $e);
        }
        return $data;
    }

    /**
     * 订单查询
     * @param string $transactionId
     * @return mixed
     * @throws \Exception
     */
    public function queryByTransactionId(string $transactionId)
    {
        if (empty($transactionId)) {
            throw new BusinessException('订单号查询时 transaction_id is empty');
        }
        $app = $this->getApplication();
        $response = $app->getClient()->get("/v3/pay/transactions/id/{$transactionId}", [
            'mchid' => $this->mchid,
        ]);
        $data = $response->toArray(false);
        $this->checkClientResponseData('订单订单号查询:', $data, ['transaction_id' => $transactionId]);
        try {
            /**
             * @var \EasyWeChat\Kernel\HttpClient\Response $response
             */
            $app->getValidator()->validate($response->toPsrResponse());
        } catch (\Exception $e) {
            throw new LogException('查询订单时验证签名失败', [
                'mch' => $this->mchid, 'transaction_id' => $transactionId,
                'data' => $data
            ], previous: $e);
        }
        return $data;
    }

    /**
     * 退款订单查询
     * @param string $outRefundNo
     * @return mixed
     * @throws \Exception
     */
    public function refundQuery(string $outRefundNo)
    {
        if (empty($outRefundNo)) {
            throw new BusinessException('退款单号查询时 out_refund_no is empty');
        }
        $app = $this->getApplication();
        $response = $app->getClient()->get("/v3/refund/domestic/refunds/{$outRefundNo}");
        $data = $response->toArray(false);
        $this->checkClientResponseData('退款单号查询:', $data, ['out_refund_no' => $outRefundNo]);
        try {
            /**
             * @var \EasyWeChat\Kernel\HttpClient\Response $response
             */
            $app->getValidator()->validate($response->toPsrResponse());
        } catch (\Exception $e) {
            throw new LogException('查询退款时验证签名失败', [
                'mch' => $this->mchid, 'out_refund_no' => $outRefundNo,
                'data' => $data
            ], previous: $e);
        }
        return $data;
    }

    /**
     * 退款，注意退款金额 amount 和 退款账号
     * @link https://pay.weixin.qq.com/docs/merchant/apis/mini-program-payment/create.html
     * @param array{transaction_id:string,out_trade_no:string,out_refund_no:string,reason:string,notify_url:string,amount:array{refund:int,total:int,currency:string} $postData
     * @return array
     */
    public function refund(array $postData)
    {
        if (empty($postData['transaction_id']) || empty($postData['out_trade_no'])) {
            throw new BusinessException('退款时订单号和交易单号不能同时为空');
        }
        if (empty($postData['out_refund_no'])) {
            throw new BusinessException('退款单号不能为空');
        }
        if (empty($postData['amount'])) {
            throw new BusinessException('退款金额配置项为空');
        }
        if (empty($postData['amount']['refund'])) {
            throw new BusinessException('退款金额不能为空');
        }
        if (empty($postData['amount']['total'])) {
            throw new BusinessException('订单总金额不能为空');
        }
        if (empty($postData['notify_url'])) {
            $postData['notify_url'] = TaoAppService::openUrlHelper()->refundNotifyDemoURL($postData['out_trade_no']);
        }
//        if (empty($postData['funds_account'])) {
//            $postData['funds_account'] = 'AVAILABLE';
//        }

        $app = $this->getApplication();
        $response = $app->getClient()->postJson("/v3/refund/domestic/refunds", $postData);
        $data = $response->toArray(false);
        $this->checkClientResponseData('退款申请:', $data, $postData);
        try {
            $app->getValidator()->validate($response->toPsrResponse());
        } catch (\Exception $e) {
            throw new LogException('退款申请时验证签名失败', [
                'mch' => $this->mchid, 'postData' => $postData,
                'data' => $data
            ], previous: $e);
        }
        return $data;
    }

    /**
     * 关闭订单
     * @param string $outTradeNo
     * @return void
     * @throws \Exception
     */
    public function close(string $outTradeNo): void
    {
        if (empty($outTradeNo)) {
            throw new BusinessException('关闭订单时订单号不能为空');
        }
        $app = $this->getApplication();
        $app->getClient()->postJson("/v3/pay/transactions/out-trade-no/{$outTradeNo}/close", [
            'mchid' => $this->mchid,
        ]);
        // Response body is empty 不需要 toArray
    }
}