<?php

namespace App\Modules\tao\A0\open\Models;

use App\Modules\tao\BaseTaoModel;
use Phax\Support\Exception\BusinessException;
use Phax\Traits\SoftDelete;

/**
 * 开放平台商品（SKU）
 *
 * 一个 appid 可拥有多个商品；product_id 在同一 appid 内唯一。
 * 金额单位为分，由服务端定价，客户端只传 product_id 下单。
 */
class OpenGoods extends BaseTaoModel
{
    use SoftDelete;

    public int $sort = 0;
    public string $appid = ''; // 所属开放平台应用
    public string $product_id = ''; // 应用内唯一 SKU 标识
    public string $name = ''; // 商品名称
    public int $amount = 0; // 价格（分）
    public string $period = 'P1M'; // 权益周期：P7D 周 / P1M 月 / P1Y 年
    public string $description = ''; // 商品描述（下单时传给微信支付）
    public int $status = 1; // 1 上架，2 下架
    public string $remark = '';

    public const string PERIOD_WEEK = 'P7D'; // 权益周期：P7D 周 / P1M 月 / P1Y 年
    public const string PERIOD_MONTH = 'P1M';
    public const string PERIOD_YEAR = 'P1Y';
    public const array MAP_PERIOD = [
        self::PERIOD_WEEK => '1周',
        self::PERIOD_MONTH => '1月',
        self::PERIOD_YEAR => '1年',
    ];
    public const int STATUS_ACTIVE = 1;
    public const int STATUS_INACTIVE = 2;

    public const array MAP_STATUS = [
        self::STATUS_ACTIVE => '上架',
        self::STATUS_INACTIVE => '下架',
    ];

    public array|null $whiteColumns = [
        'appid',
        'product_id',
        'name',
        'amount',
        'period',
        'description',
        'sort',
        'status',
        'remark',
    ];

    public function beforeValidation()
    {
        if (empty($this->appid)) {
            throw new BusinessException('appid 不能为空');
        }
        if (empty($this->product_id)) {
            throw new BusinessException('商品 ID 不能为空');
        }
        if (empty($this->name)) {
            throw new BusinessException('商品名称不能为空');
        }
        if ($this->amount < 1) {
            throw new BusinessException('商品价格不能小于 1 分');
        }
        if (!preg_match('/^P\d+[DMY]$/', $this->period)) {
            throw new BusinessException('权益周期格式错误，应为 P<n>D / P<n>M / P<n>Y');
        }
        if (!isset(self::MAP_STATUS[$this->status])) {
            throw new BusinessException('商品状态不正确');
        }
    }
}
