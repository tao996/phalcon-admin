<?php

namespace App\Modules\tao\tests\PHPUnit\A0\open\Service;

use App\Modules\tao\A0\open\Models\OpenGoods;
use App\Modules\tao\A0\open\Service\OpenGoodsService;
use Phax\Support\Exception\BusinessException;
use PHPUnit\Framework\TestCase;

class OpenGoodsServiceTest extends TestCase
{
    private const string APPID = 'wx5cafcf44cbde0db9';

    /**
     * @throws \Exception
     */
    public function testProductsReturnsActiveSkus()
    {
        $products = OpenGoodsService::products(self::APPID);

        $this->assertNotEmpty($products);
        $ids = array_column($products, 'product_id');
        $this->assertContains('vip_monthly', $ids);
        $this->assertContains('vip_yearly', $ids);
        $this->assertContains('vip_test_cent', $ids);
        foreach ($products as $product) {
            $this->assertArrayHasKey('amount', $product);
            $this->assertGreaterThanOrEqual(1, $product['amount']);
            $this->assertNotEmpty($product['description']);
            $this->assertMatchesRegularExpression('/^P\d+[DMY]$/', $product['period']);
        }
    }

    public function testPeriodAndStatusConstants()
    {
        $this->assertSame('P7D', OpenGoods::PERIOD_WEEK);
        $this->assertArrayHasKey(OpenGoods::PERIOD_WEEK, OpenGoods::MAP_PERIOD);
        $this->assertSame(1, OpenGoods::STATUS_ACTIVE);
        $this->assertSame(2, OpenGoods::STATUS_INACTIVE);
    }

    /**
     * @throws \Exception
     */
    public function testProductsEmptyForUnknownApp()
    {
        $this->assertSame([], OpenGoodsService::products('wx_unknown_app'));
    }

    /**
     * @throws \Exception
     */
    public function testMustGetReturnsProduct()
    {
        $product = OpenGoodsService::mustGet(self::APPID, 'vip_test_cent');

        $this->assertSame('vip_test_cent', $product['product_id']);
        $this->assertSame(1, $product['amount']);
        $this->assertSame('P1M', $product['period']);
    }

    /**
     * @throws \Exception
     */
    public function testMustGetThrowsForUnknownSku()
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('商品不存在或已下架');
        OpenGoodsService::mustGet(self::APPID, 'not_exists');
    }
}
