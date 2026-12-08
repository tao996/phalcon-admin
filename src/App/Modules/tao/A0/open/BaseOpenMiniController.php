<?php

namespace App\Modules\tao\A0\open;

use App\Modules\tao\A0\open\Service\OpenAppService;
use App\Modules\tao\BaseController;
use App\Modules\tao\Config\UserBindPlatform;
use Phax\Support\Exception\BusinessException;

/**
 * 小程序
 */
class BaseOpenMiniController extends BaseController
{
    public int $userId = 0;

    /**
     * 获取客户端请求的 ID
     * @return string
     */
    protected function getAppid(): string
    {
        $appid = $this->request->getQuery('appid', 'string', '');
        if (empty($appid)) {
            throw new BusinessException('必须指定 appid');
        }
        if (strlen($appid) > 50) {
            throw new BusinessException('appid 长度不合法');
        }
        // 只允许已配置且启用的应用，避免用任意 appid 探测接口
        if (empty(OpenAppService::getWithAppid($appid, false))) {
            throw new BusinessException('appid 未配置或已禁用');
        }
        return $appid;
    }

    /**
     * 获取商户 ID
     * @return string
     */
    protected function getMchid(): string
    {
        return $this->request->getQuery('mchid', 'string', '');
    }

    /**
     * 获取下一次查询的起始 ID，通常用于客户端的 loadMore 操作
     * @return int
     */
    protected function getNextId(): int
    {
        return $this->request->getQuery('next_id', 'int', $this->request->getQuery('nextid', 'int', 0));
    }

    protected function getLimit(): int
    {
        return $this->request->get('limit', 'int', 0);
    }

    /**
     * 客户端平台
     * @return int
     */
    protected function mustGetPlatform(): int
    {
        $pl = $this->request->getQuery('platform', 'string', '');
        switch ($pl) {
            case 'tt':
            case 'tiktok':
                return UserBindPlatform::PlatformTiktok;
            case 'weapp':
            case 'wechat':
                return UserBindPlatform::PlatformWechat;
        }
        throw new BusinessException('could not find platform from query');
    }
}