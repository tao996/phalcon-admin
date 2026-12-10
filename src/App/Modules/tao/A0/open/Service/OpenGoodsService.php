<?php

namespace App\Modules\tao\A0\open\Service;

use App\Modules\tao\A0\open\Models\OpenGoods;
use Phax\Support\Exception\BusinessException;

/**
 * 开放平台商品服务（多 App / 多 SKU）
 *
 * 供 book.open/vip/products 返回商品列表，供 app.pay/prepay 按 product_id 服务端定价。
 * 数据量很小，不做缓存，避免后台改价后下单仍用旧价格。
 */
class OpenGoodsService
{
    /**
     * 取某个应用已上架的商品列表
     * @return array<int,array{product_id:string,name:string,amount:int,period:string,description:string}>
     * @throws \Exception
     */
    public static function products(string $appid): array
    {
        if (empty($appid)) {
            throw new BusinessException('appid 不能为空');
        }
        $rows = OpenGoods::find([
            'conditions' => 'appid = :appid: AND status = :status:',
            'bind' => ['appid' => $appid, 'status' => OpenGoods::STATUS_ACTIVE],
            'order' => 'sort DESC, id DESC',
        ]);

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'product_id' => $row->product_id,
                'name' => $row->name,
                'amount' => (int)$row->amount,
                'period' => $row->period,
                'description' => $row->description ?: $row->name,
            ];
        }
        return $result;
    }

    /**
     * 按 product_id 取商品（用于下单定价）
     * @return array{product_id:string,name:string,amount:int,period:string,description:string}
     * @throws \Exception
     */
    public static function mustGet(string $appid, string $productId): array
    {
        foreach (self::products($appid) as $product) {
            if ($product['product_id'] === $productId) {
                return $product;
            }
        }
        throw new BusinessException('商品不存在或已下架');
    }
}
