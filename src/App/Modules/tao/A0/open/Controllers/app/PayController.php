<?php

namespace App\Modules\tao\A0\open\Controllers\app;

use App\Modules\tao\A0\open\BaseOpenAppController;
use App\Modules\tao\A0\open\Helper\GoogleRtdnHelper;
use App\Modules\tao\A0\open\Logic\WepayOrderLogic;
use App\Modules\tao\A0\open\Models\OpenOrder;
use App\Modules\tao\A0\open\Service\OpenAppService;
use App\Modules\tao\A0\open\Service\OpenGoodsService;
use App\Modules\tao\A0\open\Service\OpenOrderService;
use App\Modules\tao\TaoAppService;
use Phax\Support\Exception\BusinessException;
use Phax\Support\Logger;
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

    /** RTDN subscriptionNotification.notificationType：订阅已撤销（退款） */
    private const int GoogleNotifyRevoked = 12;
    /** RTDN subscriptionNotification.notificationType：订阅已过期 */
    private const int GoogleNotifyExpired = 13;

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
     * Google Play 购买上报：服务端校验订阅并记录订单。
     * @method POST
     * @query {appid:开放平台移动应用 appid}
     * @body {product_id,purchase_token,order_id?,base_plan_id?}
     * @throws \Exception
     */
    public function googleAction(): array
    {
        $this->mustPostMethod();
        Validate::checkData($this->requestData, [
            'product_id|商品 ID' => 'required',
            'purchase_token|购买凭证' => 'required',
        ]);
        $appid = $this->getAppid();
        if (!OpenAppService::kindCompare($appid, 'app')) {
            throw new BusinessException('appid 不是开放平台移动应用');
        }
        $user = $this->loginUser();
        $googleProductId = (string)$this->requestData['product_id'];
        $basePlanId = (string)($this->requestData['base_plan_id'] ?? '');
        $purchaseToken = (string)$this->requestData['purchase_token'];

        $appConfig = OpenAppService::googleConfig($appid);
        $playStore = is_array($appConfig['play_store'] ?? null)
            ? $appConfig['play_store']
            : [];
        $planConfig = $playStore[$googleProductId] ?? [];
        if (is_array($planConfig)) {
            $allowedPlans = array_is_list($planConfig)
                ? $planConfig
                : array_keys($planConfig);
            if (!empty($allowedPlans) && $basePlanId !== ''
                && !in_array($basePlanId, $allowedPlans, true)
            ) {
                throw new BusinessException('Google Play 基础方案不受支持');
            }
        }
        $period = self::periodFromPlan($basePlanId);
        if (is_array($planConfig) && !array_is_list($planConfig)
            && is_array($planConfig[$basePlanId] ?? null)
            && !empty($planConfig[$basePlanId]['period'])
        ) {
            $period = (string)$planConfig[$basePlanId]['period'];
        }

        // 若 Google 商品 ID 未在 tao_open_goods 中配置，则金额为 0，
        // 权益以 Google 返回的到期时间为准。
        $amount = 0;
        $name = $googleProductId;
        $description = '';
        try {
            $goods = OpenGoodsService::mustGet($appid, $googleProductId);
            $amount = $goods['amount'];
            $name = $goods['name'];
            $description = $goods['description'];
        } catch (\Exception) {
            // 忽略：Google 订阅不依赖通用商品价格
        }

        $verified = TaoAppService::googlePlayHelper()->verifySubscription(
            $appid,
            $googleProductId,
            $purchaseToken
        );
        if (($verified['base_plan_id'] ?? '') !== '') {
            $basePlanId = (string)$verified['base_plan_id'];
            $period = self::periodFromPlan($basePlanId) ?: $period;
        }
        $transactionId = $verified['order_id'] !== ''
            ? $verified['order_id']
            : md5($purchaseToken);

        // 幂等：同一交易号只记录一次
        $existing = OpenOrder::queryBuilder($this->getDI())
            ->string('appid', $appid)
            ->string('transaction_id', $transactionId)
            ->findFirstModel();
        if ($existing) {
            // 兼容历史订单：补写购买凭证，供 RTDN 定位
            if ($existing->purchase_token === '' && $purchaseToken !== '') {
                $existing->purchase_token = $purchaseToken;
                $existing->save();
            }
            $response = $existing->getResponse();
            return [
                'paid' => true,
                'order_id' => $existing->id,
                'out_trade_no' => $existing->getOutTradeNo(),
                'expires_at' => (int)($response['expires_at'] ?? 0),
            ];
        }

        $order = new OpenOrder();
        $order->appid = $appid;
        $order->channel = OpenOrder::ChannelGooglePlay;
        $order->trade_type = OpenOrder::TradeTypeApp;
        $order->user_id = $user->id;
        $order->amount = $amount;
        $order->currency = 1;
        $order->metadata = json_encode([
            'product_id' => $googleProductId,
            'name' => $name,
            'period' => $period,
            'description' => $description,
            'base_plan_id' => $basePlanId,
        ]);
        $order->status = OpenOrder::StatusSuccess;
        $order->transaction_id = $transactionId;
        $order->purchase_token = $purchaseToken;
        $order->success_time = time();
        $order->response = json_encode([
            'expires_at' => $verified['expires_at'],
            'state' => $verified['state'],
        ]);
        if (!$order->create()) {
            throw new BusinessException('保存 Google 订单失败');
        }

        return [
            'paid' => true,
            'order_id' => $order->id,
            'out_trade_no' => $order->getOutTradeNo(),
            'expires_at' => $verified['expires_at'],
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
                'response',
                'channel',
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
            $response = json_decode((string)($row['response'] ?? ''), true);
            if (!is_array($response)) {
                $response = [];
            }
            $channel = (int)($row['channel'] ?? 0);
            $orders[] = [
                'out_trade_no' => implode('_', [
                    $row['id'], $row['created_at'], $row['rndcode'],
                ]),
                'product_id' => (string)($meta['product_id'] ?? ''),
                'name' => (string)($meta['name'] ?? ''),
                'period' => (string)($meta['period'] ?? 'P1M'),
                'amount' => (int)$row['amount'],
                'success_time' => (int)$row['success_time'],
                'expires_at' => (int)($response['expires_at'] ?? 0),
                'transaction_id' => (string)$row['transaction_id'],
                'channel' => $channel === OpenOrder::ChannelGooglePlay
                    ? 'googlePlay'
                    : ($channel === OpenOrder::ChannelWepay ? 'wechat' : ''),
            ];
        }
        return ['orders' => $orders];
    }

    /**
     * Google Play 实时开发者通知（RTDN，经 Cloud Pub/Sub 推送）。
     *
     * 配置方式（Play Console -> 获利设置 -> 实时开发者通知）：
     * 1. 创建 Pub/Sub 主题，编写推送订阅；
     * 2. 推送地址填：`https://<域名>/api/m/tao.open/app.pay/google-notify?appid=<appid>&token=<rtdn_secret>`
     * 3. `rtdn_secret` 配置在 config.php 的 `androidapp.apps[appid]['rtdn_secret']`
     *    （或全局 `androidapp.rtdn_secret`）。
     *
     * 处理内容：
     * - 续费/恢复/宽限期：重新向 Google 校验并更新订单 `expires_at`；
     * - 撤销/退款（voidedPurchase / REVOKED）：把订单标记为已退款，恢复购买时跳过；
     * - 过期（EXPIRED）：把 `expires_at` 置为当前时间；
     * - testNotification：直接返回成功。
     *
     * @method POST
     * @query {appid:开放平台移动应用 appid}
     * @query {token:RTDN 推送校验密钥}
     * @body {message:Pub/Sub 消息体，data 为 base64 编码的 JSON}
     * @return array
     * @throws \Exception
     */
    public function googleNotifyAction(): array
    {
        $this->mustPostMethod();
        $appid = $this->getAppid();
        $config = OpenAppService::googleConfig($appid);
        $secret = (string)($config['rtdn_secret'] ?? '');
        if ($secret === '') {
            $secret = (string)(OpenAppService::googleInfra()['rtdn_secret'] ?? '');
        }
        $token = (string)$this->request->getQuery('token', 'string', '');
        if ($secret === '' || $token === '' || !hash_equals($secret, $token)) {
            throw new BusinessException('RTDN 推送校验失败');
        }
        if (!empty($config['rtdn_oidc'])) {
            GoogleRtdnHelper::verify(
                (string)$this->request->getHeader('Authorization'),
                $this->request->getScheme()
                    . '://' . $this->request->getHttpHost()
                    . $this->request->getURI(),
                (string)($config['rtdn_oidc_audience'] ?? ''),
                (string)($config['rtdn_oidc_email'] ?? '')
            );
        }

        $rawData = $this->requestData['message']['data'] ?? '';
        $json = base64_decode((string)$rawData, true);
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data)) {
            Logger::warning('Google RTDN 数据格式错误', ['appid' => $appid]);
            return ['ok' => true];
        }

        $package = (string)($data['packageName'] ?? '');
        $expectedPackage = (string)($config['package_name'] ?? '');
        if ($package !== '' && $expectedPackage !== '' && $package !== $expectedPackage) {
            Logger::warning('Google RTDN 包名不匹配', [
                'appid' => $appid,
                'package' => $package,
            ]);
            return ['ok' => true];
        }

        if (!empty($data['testNotification'])) {
            Logger::debug('Google RTDN 测试通知', ['appid' => $appid]);
            return ['ok' => true];
        }

        if (is_array($data['voidedPurchaseNotification'] ?? null)) {
            $purchaseToken = (string)($data['voidedPurchaseNotification']['purchaseToken'] ?? '');
            $order = $this->findGoogleOrder($purchaseToken);
            if ($order) {
                $this->markGoogleOrderRefunded($order, 'VOIDED');
            }
            return ['ok' => true];
        }

        $notification = $data['subscriptionNotification'] ?? null;
        if (!is_array($notification)) {
            return ['ok' => true];
        }
        $purchaseToken = (string)($notification['purchaseToken'] ?? '');
        $type = (int)($notification['notificationType'] ?? 0);
        $order = $this->findGoogleOrder($purchaseToken);
        if (!$order) {
            Logger::debug('Google RTDN 未找到订单', [
                'appid' => $appid,
                'type' => $type,
            ]);
            return ['ok' => true];
        }

        if ($type === self::GoogleNotifyRevoked) {
            $this->markGoogleOrderRefunded($order, 'REVOKED');
            return ['ok' => true];
        }
        if ($type === self::GoogleNotifyExpired) {
            $response = $order->getResponse();
            $response['expires_at'] = time();
            $response['state'] = 'EXPIRED';
            $order->response = json_encode($response);
            $order->save();
            return ['ok' => true];
        }

        // 续费 / 恢复 / 宽限期等：以 Google 最新订阅状态为准
        $metadata = $order->getMetadata();
        try {
            $verified = TaoAppService::googlePlayHelper()->verifySubscription(
                $appid,
                (string)($metadata['product_id'] ?? ''),
                $purchaseToken
            );
            $order->response = json_encode([
                'expires_at' => $verified['expires_at'],
                'state' => $verified['state'],
            ]);
            $order->save();
        } catch (\Exception $e) {
            // 校验失败时保留旧到期时间，返回 200 避免 Pub/Sub 无限重试
            Logger::warning('Google RTDN 校验失败', [
                'order_id' => $order->id,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
        return ['ok' => true];
    }

    /**
     * 按购买凭证定位 Google Play 订单。
     */
    private function findGoogleOrder(string $purchaseToken): ?OpenOrder
    {
        if ($purchaseToken === '') {
            return null;
        }
        return OpenOrder::queryBuilder($this->getDI())
            ->string('purchase_token', $purchaseToken)
            ->findFirstModel();
    }

    /**
     * 标记订单已撤销/退款，恢复购买时不再发放。
     */
    private function markGoogleOrderRefunded(OpenOrder $order, string $state): void
    {
        $now = time();
        $order->refund_at = $now;
        $order->refund_status = OpenOrder::RefundStatusSuccess;
        $order->refund_time = $now;
        $order->refund_amount = $order->amount;
        $order->response = json_encode(['expires_at' => 0, 'state' => $state]);
        $order->save();
    }

    /**
     * 从 Google 基础方案 ID 推断权益周期（plan-7d / plan-1m / plan-1y）。
     */
    private static function periodFromPlan(string $basePlanId): string
    {
        if (preg_match('/plan-(\d+)([dwmy])/i', $basePlanId, $matches)) {
            $count = (int)$matches[1];
            return match (strtolower($matches[2])) {
                'd' => 'P' . $count . 'D',
                'm' => 'P' . $count . 'M',
                'y' => 'P' . $count . 'Y',
                'w' => 'P' . ($count * 7) . 'D',
                default => 'P1M',
            };
        }
        return 'P1M';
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
