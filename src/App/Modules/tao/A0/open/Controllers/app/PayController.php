<?php

namespace App\Modules\tao\A0\open\Controllers\app;

use App\Modules\tao\A0\open\BaseOpenAppController;
use App\Modules\tao\A0\open\Logic\WepayOrderLogic;
use App\Modules\tao\A0\open\Models\OpenOrder;
use App\Modules\tao\A0\open\Service\OpenAppService;
use App\Modules\tao\A0\open\Service\OpenGoodsService;
use App\Modules\tao\A0\open\Service\OpenOrderService;
use App\Modules\tao\TaoAppService;
use Phax\Support\Exception\BusinessException;
use Phax\Support\Validate;

/**
 * 开放平台移动应用（APP）微信支付
 *
 * 端点示例：
 * - POST /api/m/tao.open/app.pay/prepay?appid=xxx
 * - POST /api/m/tao.open/app.pay/query?appid=xxx&out_trade_no=xxx
 * - POST /api/m/tao.open/app.pay/notify/<appid>/<mchid>  （微信回调）
 */
class PayController extends BaseOpenAppController
{
    protected array|string $openActions = '*';

    /**
     * 创建 APP 支付订单，返回客户端调起支付所需参数
     * @method POST
     * @query {appid:开放平台移动应用 appid}
     * @body {product_id:商品 ID} 金额与描述由服务端按 product_id 解析，不接收客户端金额
     * @throws \Exception
     */
    public function prepayAction(): array
    {
        $this->mustPostMethod();

        Validate::checkData($this->requestData, [
            'product_id|商品 ID' => 'required',
        ]);

        $appid = $this->getAppid();
        if (!OpenAppService::kindCompare($appid, 'app')) {
            throw new BusinessException('appid 不是开放平台移动应用');
        }

        // 多 App / 多 SKU：服务端定价，禁止客户端传 amount
        $product = OpenGoodsService::mustGet($appid, $this->requestData['product_id']);
        $amount = $product['amount'];
        $metadata = [
            'product_id' => $product['product_id'],
            'name' => $product['name'],
            'period' => $product['period'],
            'description' => $product['description'],
        ];

        $user = $this->loginUser();
        $prepay = TaoAppService::wepayHelper()->appPrepay($appid);
        $order = $prepay->createOrder($amount, $metadata);
        $order->user_id = $user->id;
        $payParams = $prepay->setNotifyUrl(
            TaoAppService::openUrlHelper()->appNotifyURL($appid, $prepay->mchid)
        )->prepay($order, $metadata);

        return [
            'order_id' => $prepay->order->id,
            'out_trade_no' => $prepay->order->getOutTradeNo(),
            'pay_params' => $payParams,
        ];
    }

    /**
     * 查询订单支付结果（供 App 支付后主动确认，不能只依赖客户端回调）
     * @method POST
     * @query {appid:开放平台移动应用 appid}
     * @body {out_trade_no:商户订单号}
     * @throws \Exception
     */
    public function queryAction(): array
    {
        $this->mustPostMethod();
        Validate::checkData($this->requestData, [
            'out_trade_no|商户订单号' => 'required',
        ]);
        $appid = $this->getAppid();
        $order = OpenOrderService::fromOutTradeNo($this->requestData['out_trade_no']);
        if ($order->appid != $appid || $order->user_id != $this->loginUser()->id) {
            throw new BusinessException('订单不存在或没有权限查看');
        }

        $logic = WepayOrderLogic::createWithOrder($order);
        if ($data = $logic->query()) {
            $logic->payResponse($data, true);
        }
        return [
            'order_id' => $order->id,
            'out_trade_no' => $order->getOutTradeNo(),
            'status' => $order->status,
            'paid' => $order->isPaySuccess(),
            'transaction_id' => $order->transaction_id,
        ];
    }

    /**
     * 恢复购买：返回当前用户在该应用下所有已支付且未退款的 APP 订单。
     * 客户端重装后本地权益丢失时，可用此接口重新发放。
     * @method POST
     * @query {appid:开放平台移动应用 appid}
     * @return array{orders:array}
     * @throws \Exception
     */
    public function restoreAction(): array
    {
        $this->mustPostMethod();
        $appid = $this->getAppid();
        $user = $this->loginUser();

        $rows = OpenOrder::queryBuilder($this->getDI())
            ->where('appid', $appid)
            ->int('user_id', $user->id)
            ->int('trade_type', OpenOrder::TradeTypeApp)
            ->int('status', OpenOrder::StatusSuccess)
            ->orderBy('id desc')
            ->findColumn([
                'id',
                'created_at',
                'rndcode',
                'amount',
                'metadata',
                'success_time',
                'transaction_id',
                'refund_at',
                'refund_status',
                'refund_time',
            ]);

        $orders = [];
        foreach ($rows as $row) {
            // 已退款的订单不能用于恢复权益
            if (!empty($row['refund_at']) || !empty($row['refund_time'])) {
                continue;
            }
            if ((int)($row['refund_status'] ?? 0) === OpenOrder::RefundStatusSuccess) {
                continue;
            }
            $meta = json_decode((string)($row['metadata'] ?? ''), true);
            if (!is_array($meta)) {
                $meta = [];
            }
            $orders[] = [
                'out_trade_no' => implode('_', [
                    $row['id'], $row['created_at'], $row['rndcode'],
                ]),
                'product_id' => (string)($meta['product_id'] ?? ''),
                'name' => (string)($meta['name'] ?? ''),
                'period' => (string)($meta['period'] ?? 'P1M'),
                'amount' => (int)$row['amount'],
                'success_time' => (int)$row['success_time'],
                'transaction_id' => (string)$row['transaction_id'],
            ];
        }
        return ['orders' => $orders];
    }

    /**
     * 微信支付结果通知
     * @param string $appid
     * @param string $mchid
     * @throws \Exception
     */
    public function notifyAction(string $appid, string $mchid): mixed
    {
        $this->autoResponse = false;
        return TaoAppService::wepayHelper()->notify($appid, $mchid)->response();
    }
}
