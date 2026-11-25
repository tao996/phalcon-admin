<?php

namespace App\Modules\tao\A0\open\Controllers\admin;

use App\Modules\tao\A0\open\Models\OpenGoods;
use App\Modules\tao\BaseController;
use App\Modules\tao\Helper\Libs\RBAC;
use Phax\Support\Exception\BusinessException;
use Phax\Support\Validate;

/**
 * @property OpenGoods $model
 */
#[RBAC(title: '开放平台商品管理')]
class GoodsController extends BaseController
{
    protected string $htmlTitle = '商品';

    protected string $modelOrderBy = 'sort desc,id desc';
    protected array $allowModifyFields = ['status', 'sort'];

    public function afterInitialize(): void
    {
        $this->model = new OpenGoods();
    }

    protected function beforeModelAssign($data): array
    {
        Validate::checkData($data, [
            'appid|所属应用' => 'required',
            'product_id|商品ID' => 'required',
            'name|商品名称' => 'required',
            'amount|价格（分）' => 'required|int',
            'period|权益周期' => 'required',
        ]);
        $data['amount'] = (int)$data['amount'];
        $data['sort'] = (int)($data['sort'] ?? 0);
        $data['status'] = (int)($data['status'] ?? 1);
        return $data;
    }

    /**
     * 同一应用内 product_id 不能重复
     * @throws \Exception
     */
    protected function beforeModelSave(bool $add): void
    {
        if ($this->model->getQueryBuilder($this->getDI())
            ->where('appid', $this->model->appid)
            ->where('product_id', $this->model->product_id)
            ->notEqual('id', $this->model->id)
            ->exits()
        ) {
            throw new BusinessException('该应用下已存在相同的商品 ID');
        }
    }
}
