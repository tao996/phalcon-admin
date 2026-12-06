<?php

namespace App\Modules\tao\tests\PHPUnit\A0\open\Controllers\app;

use App\Modules\tao\A0\open\Controllers\app\PayController;
use App\Modules\tao\A0\open\Models\OpenOrder;
use App\Modules\tao\tests\Helper\MyTestTaoControllerHelper;
use PHPUnit\Framework\TestCase;

class PayControllerTest extends TestCase
{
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
}
