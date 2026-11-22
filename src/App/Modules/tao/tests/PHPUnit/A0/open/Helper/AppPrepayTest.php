<?php

namespace App\Modules\tao\tests\PHPUnit\A0\open\Helper;

use App\Modules\tao\A0\open\Helper\Libs\WepayServerInterface;
use App\Modules\tao\A0\open\Helper\wepay\AppPrepay;
use App\Modules\tao\A0\open\Models\OpenOrder;
use App\Modules\tao\BaseController;
use App\Modules\tao\tests\Helper\MyTestTaoControllerHelper;
use Phax\Support\Exception\BusinessException;
use PHPUnit\Framework\TestCase;

class AppPrepayTest extends TestCase
{
    protected function tearDown(): void
    {
        \Mockery::close();
    }

    private function prepay(): AppPrepay
    {
        /**
         * @var BaseController $cc
         */
        list($tc, $cc) = MyTestTaoControllerHelper::with(BaseController::class);
        $tc->login()->initialize();

        return new AppPrepay('wx_test_appid', 'mch_test');
    }

    public function testCreateOrderUsesAppTradeTypeWithoutOpenid()
    {
        $order = $this->prepay()->createOrder(100, ['description' => 'test']);

        $this->assertSame(OpenOrder::TradeTypeApp, $order->trade_type);
        $this->assertSame(OpenOrder::ChannelWepay, $order->channel);
        $this->assertSame(100, $order->amount);
        $this->assertSame('', $order->openid);
        $this->assertSame('wx_test_appid', $order->appid);
        $this->assertSame('mch_test', $order->mchid);
    }

    /**
     * @throws \Exception
     */
    public function testPrepayReturnsAppPayParams()
    {
        $prepay = $this->prepay();
        $server = \Mockery::mock(WepayServerInterface::class);
        $prepay->setWechatServer($server);

        $server->shouldReceive('appPrepay')->once()->with(\Mockery::on(function (array $postData) {
            // APP 下单不能带 payer.openid，其它字段与 JSAPI 一致
            return !isset($postData['payer'])
                && $postData['appid'] === 'wx_test_appid'
                && $postData['mchid'] === 'mch_test'
                && $postData['amount']['total'] === 100
                && $postData['description'] === 'APP 测试商品'
                && $postData['notify_url'] === 'https://example.com/notify';
        }))->andReturn(['prepay_id' => 'prepay_app_1']);

        $server->shouldReceive('appPayParams')->once()->with('prepay_app_1')->andReturn([
            'appid' => 'wx_test_appid',
            'partnerid' => 'mch_test',
            'prepayid' => 'prepay_app_1',
            'package' => 'Sign=WXPay',
            'sign' => 'signed',
        ]);

        $order = $prepay->createOrder(100, ['description' => 'APP 测试商品']);
        $result = $prepay->setNotifyUrl('https://example.com/notify')->prepay($order, [
            'description' => 'APP 测试商品',
        ]);

        $this->assertSame('signed', $result['sign']);
        $this->assertSame('Sign=WXPay', $result['package']);
        $this->assertGreaterThan(0, $order->id);
        $this->assertSame(OpenOrder::TradeTypeApp, $order->trade_type);
        $this->assertSame('prepay_app_1', $order->getResponse()['prepay_id']);
    }

    /**
     * @throws \Exception
     */
    public function testPrepayRequiresDescription()
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('商品描述');
        $prepay = $this->prepay();
        $prepay->prepay($prepay->createOrder(100, []), [], true);
    }

    /**
     * @throws \Exception
     */
    public function testPrepayRequiresNotifyUrl()
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('notify_url');
        $prepay = $this->prepay();
        $prepay->prepay($prepay->createOrder(100, []), [
            'description' => 'test',
        ]);
    }

    /**
     * @throws \Exception
     */
    public function testPrepayRejectsZeroAmount()
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('订单金额不能小于1分');
        $prepay = $this->prepay();
        $prepay->setNotifyUrl('https://example.com/notify')->prepay(
            $prepay->createOrder(0, []),
            ['description' => 'test']
        );
    }
}
