<?php

namespace App\Modules\tao\A0\open\Controllers;

use App\Modules\tao\A0\open\BaseOpenAppController;
use App\Modules\tao\A0\open\Service\OpenAppService;
use App\Modules\tao\A0\open\Service\OpenGoodsService;
use Phax\Support\Exception\BusinessException;

/**
 * 通用商品开放接口（多应用共用，按 appid 隔离）。
 *
 * 端点：GET /api/m/tao.open/goods/list?appid=xxx
 * 必须登录；返回该应用所有已上架 SKU。
 */
class GoodsController extends BaseOpenAppController
{
    protected array|string $openActions = '*';

    /**
     * @return array{appid:string,products:array}
     * @throws \Exception
     */
    public function listAction(): array
    {
        $appid = $this->getAppid();
        if (!OpenAppService::kindCompare($appid, 'app')) {
            throw new BusinessException('appid 不是开放平台移动应用');
        }
        $this->loginUser();

        return [
            'appid' => $appid,
            'products' => OpenGoodsService::products($appid),
        ];
    }
}
