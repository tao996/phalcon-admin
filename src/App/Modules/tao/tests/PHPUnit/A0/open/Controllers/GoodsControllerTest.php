<?php

namespace App\Modules\tao\tests\PHPUnit\A0\open\Controllers;

use App\Modules\tao\A0\open\Controllers\GoodsController;
use App\Modules\tao\tests\Helper\MyTestTaoControllerHelper;
use PHPUnit\Framework\TestCase;

class GoodsControllerTest extends TestCase
{
    /**
     * @throws \Exception
     */
    public function testListReturnsAppSkus()
    {
        /**
         * @var GoodsController $cc
         */
        list($tc, $cc) = MyTestTaoControllerHelper::with(GoodsController::class);
        $tc->login()->initialize()
            ->setQueryData(['appid' => 'wx5cafcf44cbde0db9'])
            ->setGetMethod();

        $result = $cc->listAction();

        $this->assertSame('wx5cafcf44cbde0db9', $result['appid']);
        $this->assertNotEmpty($result['products']);
        $this->assertContains('vip_test_cent', array_column($result['products'], 'product_id'));
    }
}
