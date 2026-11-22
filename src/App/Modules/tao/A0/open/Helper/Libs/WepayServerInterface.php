<?php

namespace App\Modules\tao\A0\open\Helper\Libs;

/**
 * 微信支付服务接口（用于测试注入 mock）
 * @see WepayServer 生产实现
 */
interface WepayServerInterface
{
    public function prepay(array $postData): array;

    public function repay(string $prepayId);

    /**
     * APP 支付下单：POST /v3/pay/transactions/app
     * @param array $postData 不含 payer 字段
     * @return array{prepay_id:string}
     */
    public function appPrepay(array $postData): array;

    /**
     * 生成 APP 调起支付所需参数（含 sign）
     * @return array{appid:string,partnerid:string,prepayid:string,noncestr:string,timestamp:int,package:string,sign:string}
     */
    public function appPayParams(string $prepayId): array;

    public function notify(callable $callback);

    public function refundNotify(callable $callback);

    public function queryByOutTradeNo(string $outTradeNo);

    public function queryByTransactionId(string $transactionId);

    public function refundQuery(string $outRefundNo);

    public function refund(array $postData);

    public function close(string $outTradeNo): void;
}
