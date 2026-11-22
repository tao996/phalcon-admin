<?php

namespace App\Modules\tao\A0\open;

use App\Modules\tao\Config\Config;
use App\Modules\tao\Helper\Auth\LoginAppAuthAdapter;
use App\Modules\tao\Helper\Auth\LoginAppDbAuthAdapter;

/**
 * 开放平台移动应用接口基类
 *
 * 强制使用 App Token 认证适配器，避免依赖客户端显式传 data=jsonbody 或 kind=app
 * 才能选中 App 适配器（Web Session 会导致签发/读取错误的登录态）。
 */
class BaseOpenAppController extends BaseOpenMiniController
{
    public function initialize(): void
    {
        parent::initialize();
        $driver = strtolower(trim(Config::authAdapter()));
        $this->loginAdapter = $driver === 'db'
            ? LoginAppDbAuthAdapter::class
            : LoginAppAuthAdapter::class;
    }
}
