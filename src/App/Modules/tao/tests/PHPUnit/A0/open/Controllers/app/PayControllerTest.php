<?php

namespace App\Modules\tao\tests\PHPUnit\A0\open\Controllers\app;

use App\Modules\tao\A0\open\Controllers\app\PayController;
use App\Modules\tao\A0\open\Helper\GooglePlayHelper;
use App\Modules\tao\A0\open\Helper\GoogleRtdnHelper;
use App\Modules\tao\A0\open\Models\OpenOrder;
use App\Modules\tao\A0\open\Service\OpenAppService;
use App\Modules\tao\tests\Helper\MyTestTaoControllerHelper;
use App\Modules\tao\tests\Helper\RtdnTestKey;
use Phax\Foundation\AppService;
use PHPUnit\Framework\TestCase;

class PayControllerTest extends TestCase
{
    private string $oidcPrivateKey = '';

    protected function setUp(): void
    {
        $this->oidcPrivateKey = RtdnTestKey::PRIVATE_KEY;
        GoogleRtdnHelper::$certsOverride = [
            RtdnTestKey::KID => RtdnTestKey::PUBLIC_KEY,
        ];
    }

    protected function tearDown(): void
    {
        GoogleRtdnHelper::$certsOverride = null;
    }

    /**
     * 构造与 config.php 中 RTDN audience/email 一致的 OIDC Token。
     */
    private function oidcAuthorization(): string
    {
        $config = OpenAppService::googleConfig('wx5cafcf44cbde0db9');
        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => RtdnTestKey::KID];
        $payload = [
            'iss' => 'https://accounts.google.com',
            'aud' => (string)($config['rtdn_oidc_audience'] ?? ''),
            'email' => (string)($config['rtdn_oidc_email'] ?? ''),
            'exp' => time() + 600,
            'iat' => time(),
        ];
        $encode = static fn(string $value): string => rtrim(
            strtr(base64_encode($value), '+/', '-_'),
            '='
        );
        $h = $encode(json_encode($header));
        $p = $encode(json_encode($payload));
        openssl_sign($h . '.' . $p, $signature, $this->oidcPrivateKey, OPENSSL_ALGO_SHA256);
        return 'Bearer ' . $h . '.' . $p . '.' . $encode($signature);
    }

    /**
     * @throws \Exception
     */
    public function testRestoreReturnsPaidOrders()
    {
        $order = new OpenOrder();
        $order->assign([
            'appid' => 'wx5cafcf44cbde0db9',
            'mchid' => '1584129731',
            'user_id' => 1000,
            'channel' => OpenOrder::ChannelWepay,
            'trade_type' => OpenOrder::TradeTypeApp,
            'amount' => 1,
            'metadata' => json_encode([
                'product_id' => 'vip_test_cent',
                'name' => '测试商品',
                'period' => 'P1M',
                'description' => '',
            ]),
            'status' => OpenOrder::StatusSuccess,
            'success_time' => time(),
            'transaction_id' => 'tx-restore-test',
        ]);
        $this->assertTrue($order->create(), '测试订单创建失败');

        try {
            /**
             * @var PayController $cc
             */
            list($tc, $cc) = MyTestTaoControllerHelper::with(PayController::class);
            $tc->login()->initialize()
                ->setQueryData(['appid' => 'wx5cafcf44cbde0db9'])
                ->setPostMethod();

            $result = $cc->restoreAction();

            $this->assertNotEmpty($result['orders']);
            $found = null;
            foreach ($result['orders'] as $item) {
                if ($item['out_trade_no'] === $order->getOutTradeNo()) {
                    $found = $item;
                    break;
                }
            }
            $this->assertNotNull($found, '未找到测试订单');
            $this->assertSame('vip_test_cent', $found['product_id']);
            $this->assertSame('P1M', $found['period']);
        }finally {
            $order->delete();
        }
    }

    /**
     * @throws \Exception
     */
    public function testRestoreReturnsGoogleChannelAndExpiresAt()
    {
        $order = new OpenOrder();
        $order->assign([
            'appid' => 'wx5cafcf44cbde0db9',
            'mchid' => '',
            'user_id' => 1000,
            'channel' => OpenOrder::ChannelGooglePlay,
            'trade_type' => OpenOrder::TradeTypeApp,
            'amount' => 1990,
            'metadata' => json_encode([
                'product_id' => 'jbook_vip_monthly_plan',
                'name' => 'Google VIP',
                'period' => 'P1M',
                'description' => '',
            ]),
            'response' => json_encode(['expires_at' => 1800000000]),
            'status' => OpenOrder::StatusSuccess,
            'success_time' => time(),
            'transaction_id' => 'GPA.google-test',
        ]);
        $this->assertTrue($order->create());

        try {
            /**
             * @var PayController $cc
             */
            list($tc, $cc) = MyTestTaoControllerHelper::with(PayController::class);
            $tc->login()->initialize()
                ->setQueryData(['appid' => 'wx5cafcf44cbde0db9'])
                ->setPostMethod();

            $result = $cc->restoreAction();

            $found = null;
            foreach ($result['orders'] as $item) {
                if ($item['out_trade_no'] === $order->getOutTradeNo()) {
                    $found = $item;
                    break;
                }
            }
            $this->assertNotNull($found);
            $this->assertSame('googlePlay', $found['channel']);
            $this->assertSame(1800000000, $found['expires_at']);
        } finally {
            $order->delete();
        }
    }

    /**
     * 创建一笔带购买凭证的 Google Play 订单（RTDN 测试用）。
     */
    private function createGoogleOrder(string $purchaseToken, array $overrides = []): OpenOrder
    {
        $order = new OpenOrder();
        $order->assign(array_merge([
            'appid' => 'wx5cafcf44cbde0db9',
            'mchid' => '',
            'user_id' => 1000,
            'channel' => OpenOrder::ChannelGooglePlay,
            'trade_type' => OpenOrder::TradeTypeApp,
            'amount' => 300,
            'metadata' => json_encode([
                'product_id' => 'jbook_pro',
                'name' => 'jBook 专业版',
                'period' => 'P7D',
                'description' => '',
                'base_plan_id' => 'plan-7d',
            ]),
            'response' => json_encode(['expires_at' => time() + 3600, 'state' => 'SUBSCRIPTION_STATE_ACTIVE']),
            'status' => OpenOrder::StatusSuccess,
            'success_time' => time(),
            'transaction_id' => 'GPA.rtdn-' . $purchaseToken,
            'purchase_token' => $purchaseToken,
        ], $overrides));
        $this->assertTrue($order->create(), '测试订单创建失败');
        return $order;
    }

    /**
     * @return string RTDN 校验密钥；未配置时跳过测试
     */
    private function rtdnSecret(): string
    {
        $secret = (string)(OpenAppService::googleConfig('wx5cafcf44cbde0db9')['rtdn_secret'] ?? '');
        if ($secret === '') {
            $this->markTestSkipped('未配置 androidapp.apps[appid].rtdn_secret');
        }
        return $secret;
    }

    /**
     * @throws \Exception
     */
    public function testGoogleNotifyRejectsInvalidSecret()
    {
        $this->expectException(\Exception::class);
        /**
         * @var PayController $cc
         */
        list($tc, $cc) = MyTestTaoControllerHelper::with(PayController::class);
        $tc->initialize()
            ->setQueryData(['appid' => 'wx5cafcf44cbde0db9', 'token' => 'bad-secret'])
            ->setPostMethod();
        $cc->requestData = ['message' => ['data' => base64_encode('{}')]];
        $cc->googleNotifyAction();
    }

    /**
     * @throws \Exception
     */
    public function testGoogleNotifyTestNotificationReturnsOk()
    {
        $secret = $this->rtdnSecret();
        $data = ['version' => '1.0', 'packageName' => 'cn.gu19.jbook', 'testNotification' => ['version' => '1.0']];
        /**
         * @var PayController $cc
         */
        list($tc, $cc) = MyTestTaoControllerHelper::with(PayController::class);
        $tc->initialize()
            ->setQueryData(['appid' => 'wx5cafcf44cbde0db9', 'token' => $secret])
            ->setPostMethod();
        $tc->request->data['getHeaders']['Authorization'] = $this->oidcAuthorization();
        $cc->requestData = ['message' => ['data' => base64_encode(json_encode($data))]];
        $this->assertSame(['ok' => true], $cc->googleNotifyAction());
    }

    /**
     * @throws \Exception
     */
    public function testGoogleNotifyRenewalUpdatesExpiresAt()
    {
        $secret = $this->rtdnSecret();
        $token = 'rtdn-renew-' . time();
        $order = $this->createGoogleOrder($token);
        $newExpires = time() + 7 * 86400;

        $helper = \Mockery::mock(GooglePlayHelper::class);
        $helper->shouldReceive('verifySubscription')
            ->andReturn([
                'expires_at' => $newExpires,
                'order_id' => 'GPA.renewed',
                'product_id' => 'jbook_pro',
                'base_plan_id' => 'plan-7d',
                'state' => 'SUBSCRIPTION_STATE_ACTIVE',
                'raw' => [],
            ]);
        AppService::getDi()->setShared('tao.googlePlayHelper', fn() => $helper);

        try {
            $data = [
                'version' => '1.0',
                'packageName' => 'cn.gu19.jbook',
                'subscriptionNotification' => [
                    'version' => '1.0',
                    'notificationType' => 2, // SUBSCRIPTION_RENEWED
                    'purchaseToken' => $token,
                    'subscriptionId' => 'jbook_pro',
                ],
            ];
            /**
             * @var PayController $cc
             */
            list($tc, $cc) = MyTestTaoControllerHelper::with(PayController::class);
            $tc->initialize()
                ->setQueryData(['appid' => 'wx5cafcf44cbde0db9', 'token' => $secret])
                ->setPostMethod();
        $tc->request->data['getHeaders']['Authorization'] = $this->oidcAuthorization();
            $cc->requestData = ['message' => ['data' => base64_encode(json_encode($data))]];
            $this->assertSame(['ok' => true], $cc->googleNotifyAction());

            $fresh = OpenOrder::queryBuilder()->int("id", $order->id)->findFirstModel();
            $response = $fresh->getResponse();
            $this->assertSame($newExpires, (int)$response['expires_at']);
            $this->assertSame('SUBSCRIPTION_STATE_ACTIVE', $response['state']);
        } finally {
            $order->delete();
        }
    }

    /**
     * @throws \Exception
     */
    public function testGoogleNotifyRevokedMarksRefunded()
    {
        $secret = $this->rtdnSecret();
        $token = 'rtdn-revoke-' . time();
        $order = $this->createGoogleOrder($token);

        try {
            $data = [
                'version' => '1.0',
                'packageName' => 'cn.gu19.jbook',
                'subscriptionNotification' => [
                    'version' => '1.0',
                    'notificationType' => 12, // SUBSCRIPTION_REVOKED
                    'purchaseToken' => $token,
                    'subscriptionId' => 'jbook_pro',
                ],
            ];
            /**
             * @var PayController $cc
             */
            list($tc, $cc) = MyTestTaoControllerHelper::with(PayController::class);
            $tc->initialize()
                ->setQueryData(['appid' => 'wx5cafcf44cbde0db9', 'token' => $secret])
                ->setPostMethod();
        $tc->request->data['getHeaders']['Authorization'] = $this->oidcAuthorization();
            $cc->requestData = ['message' => ['data' => base64_encode(json_encode($data))]];
            $this->assertSame(['ok' => true], $cc->googleNotifyAction());

            $fresh = OpenOrder::queryBuilder()->int("id", $order->id)->findFirstModel();
            $this->assertGreaterThan(0, $fresh->refund_time);
            $this->assertSame(OpenOrder::RefundStatusSuccess, $fresh->refund_status);
            $this->assertFalse($fresh->isPaySuccess());
            $response = $fresh->getResponse();
            $this->assertSame(0, (int)$response['expires_at']);
        } finally {
            $order->delete();
        }
    }

    /**
     * @throws \Exception
     */
    public function testGoogleNotifyVoidedPurchaseMarksRefunded()
    {
        $secret = $this->rtdnSecret();
        $token = 'rtdn-voided-' . time();
        $order = $this->createGoogleOrder($token);

        try {
            $data = [
                'version' => '1.0',
                'packageName' => 'cn.gu19.jbook',
                'voidedPurchaseNotification' => [
                    'purchaseToken' => $token,
                    'orderId' => 'GPA.voided',
                    'productType' => 1,
                    'refundType' => 2,
                ],
            ];
            /**
             * @var PayController $cc
             */
            list($tc, $cc) = MyTestTaoControllerHelper::with(PayController::class);
            $tc->initialize()
                ->setQueryData(['appid' => 'wx5cafcf44cbde0db9', 'token' => $secret])
                ->setPostMethod();
        $tc->request->data['getHeaders']['Authorization'] = $this->oidcAuthorization();
            $cc->requestData = ['message' => ['data' => base64_encode(json_encode($data))]];
            $this->assertSame(['ok' => true], $cc->googleNotifyAction());

            $fresh = OpenOrder::queryBuilder()->int("id", $order->id)->findFirstModel();
            $this->assertGreaterThan(0, $fresh->refund_time);
            $this->assertSame(OpenOrder::RefundStatusSuccess, $fresh->refund_status);
        } finally {
            $order->delete();
        }
    }
}
