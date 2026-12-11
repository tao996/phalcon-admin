<?php

namespace App\Modules\tao\Helper;

use App\Modules\tao\Services\ConfigService;

/**
 * 注册登录配置
 * src/App/Modules/tao/views/layui/admin/config/oauth.phtml
 */
class OauthConfigHelper
{
    /**
     * @return bool 是否允许注册
     */
    public static function canRegister(): bool
    {
        return ConfigService::getBoolWith('oauth.register');
    }

    /**
     * @return bool 是否允许邮箱注册
     */
    public static function canEmail(): bool
    {
        return ConfigService::getBoolWith('oauth.email');
    }

    /**
     * @return bool 是否允许手机注册
     */
    public static function canPhone(): bool
    {
        return ConfigService::getBoolWith('oauth.phone');
    }

    /**
     * @return bool 是否允许登录
     */
    public static function canLogin(): bool
    {
        return ConfigService::getBoolWith('oauth.login');
    }

    /**
     * @return bool 是否允许验证码登录
     */
    public static function canCodeLogin(): bool
    {
        return ConfigService::getBoolWith('oauth.code_login');
    }

    public static function canPwdLogin(): bool
    {
        return ConfigService::getBoolWith('oauth.pwd_login');
    }

    public static function canForgetPassword():bool
    {
        return ConfigService::getBoolWith('oauth.forget_password');
    }

    public static function canGoogleOauth(): bool
    {
        return ConfigService::getBoolWith('oauth.google_oauth');
    }

    public static function wechatWorkLogin(): bool
    {
        return !empty(ConfigService::getWith('oauth.wechat_work'));
    }

    public static function wechatWebAppLogin(): bool
    {
        return !empty(ConfigService::getWith('oauth.wechat_web_appid'));
    }

    public static function wechatMiniAppLogin(): bool
    {
        return !empty(ConfigService::getWith('oauth.wechat_mini_appid'));
    }

    public static function wechatGzhAppLogin(): bool
    {
        return !empty(ConfigService::getWith('oauth.wechat_gzh_appid'));
    }
}