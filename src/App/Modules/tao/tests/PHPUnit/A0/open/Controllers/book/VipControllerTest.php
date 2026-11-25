<?php

namespace App\Modules\tao\tests\PHPUnit\A0\open\Controllers\book;

use App\Modules\book\Controllers\open\VipController;
use App\Modules\tao\tests\Helper\MyTestTaoControllerHelper;
use PHPUnit\Framework\TestCase;

class VipControllerTest extends TestCase
{
    /**
     * @throws \Exception
     */
    public function testProductsRequiresLoginAndReturnsSkus()
    {
        /**
         * @var VipController $cc
         */
        list($tc, $cc) = MyTestTaoControllerHelper::with(VipController::class);
        $tc->login()->initialize()
            ->setQueryData(['appid' => 'wx5cafcf44cbde0db9'])
            ->setGetMethod();

        $result = $cc->productsAction();

        $this->assertSame('wx5cafcf44cbde0db9', $result['appid']);
        $this->assertNotEmpty($result['products']);
        $this->assertContains('vip_monthly', array_column($result['products'], 'product_id'));
    }
}
