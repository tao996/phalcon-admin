<?php

namespace App\Modules\tao\Helper;

use App\Modules\tao\Services\ConfigService;

class RegisterHelper
{
    private array $cache = [];

    public function __construct()
    {
        $this->cache = ConfigService::groupRows('oauth');
    }

    public function getCacheWith(string $key)
    {
        return $this->cache[$key] ?? '';
    }

    public function accountPlaceholder(): string
    {
        $messages = [];
        if ($this->supportCnPhone()){
            $messages[] = '手机号码';
        }
        if ($this->supportEmail()){
            $messages[] = '电子邮箱';
        }
        if (empty($messages)){
            return 'IP 不在允许登录范围内';
        }
        return join('/',$messages);
    }

    /**
     * 是否支持 +86 手机号注册登录
     * @return bool
     */
    public function supportCnPhone(): bool
    {
        return ConfigService::activeValue($this->getCacheWith('cn_phone'));
    }

    /**
     * 是否支持邮箱注册登录
     * @return bool
     */
    public function supportEmail(): bool
    {
        return ConfigService::activeValue($this->getCacheWith('email'));
    }

    /**
     * 是否开放注册功能
     * @return bool
     */
    public function supportRegister(): bool
    {
        return ConfigService::activeValue($this->getCacheWith('register'));
    }

    /**
     * 是否支持 google 登录
     * @return bool
     */
    public function supportGoogle(): bool
    {
        return ConfigService::activeValue($this->getCacheWith('google_oauth'));
    }

    public function googleProvider(): array
    {
        return [
            'enabled' => $this->supportGoogle(),
            'keys' => [
                'id' => $this->getCacheWith('google_client_id'),
                'secret' => $this->getCacheWith('google_client_secret')
            ]
        ];
    }
}