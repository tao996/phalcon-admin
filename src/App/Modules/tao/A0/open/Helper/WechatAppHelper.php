<?php

namespace App\Modules\tao\A0\open\Helper;

use App\Modules\tao\A0\open\Service\OpenAppService;
use App\Modules\tao\Config\UserBindPlatform;
use App\Modules\tao\sdk\SdkHelper;
use Phax\Support\Exception\BusinessException;
use Phax\Utils\MyAssert;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * 微信开放平台移动应用（App）登录Helper
 *
 * App 端通过微信 SDK 拿到 code 后交给服务端，服务端用 appid + secret 换 openid。
 * 与小程序 code2Session（/sns/jscode2session）不同，这里走 OAuth2 接口。
 *
 * @link https://developers.weixin.qq.com/doc/oplatform/Mobile_App/WeChat_Login/Development_Guide.html
 */
class WechatAppHelper
{
    public function __construct(private ?HttpClientInterface $client = null)
    {
    }

    /**
     * 默认 HTTP 客户端；测试时可注入 mock
     */
    protected function getClient(): HttpClientInterface
    {
        if ($this->client === null) {
            // 复用 easywechat.phar 内的 symfony/http-client
            SdkHelper::easyWechat();
            $this->client = \Symfony\Component\HttpClient\HttpClient::create([
                'base_uri' => 'https://api.weixin.qq.com/',
                'timeout' => 10,
            ]);
        }
        return $this->client;
    }

    /**
     * code 换取 openid / unionid / access_token
     *
     * @param array $app 开放平台移动应用配置（appid、secret、platform、kind）
     * @param string $code 微信 SDK 登录返回的 code
     * @return array{openid:string,unionid:string,access_token:string,refresh_token:string,expires_in:int,scope:string}
     * @throws \Exception
     */
    public function code2Session(array $app, string $code): array
    {
        MyAssert::mustHasSet($app, ['appid', 'secret', 'kind', 'platform']);
        if ($code === '') {
            throw new BusinessException('code 不能为空');
        }
        if ($app['platform'] != UserBindPlatform::PlatformWechat) {
            throw new BusinessException('仅支持微信开放平台移动应用');
        }
        if (!OpenAppService::isApp($app['kind'])) {
            throw new BusinessException('不是开放平台移动应用 appid');
        }

        $response = $this->getClient()->request('GET', 'sns/oauth2/access_token', [
            'query' => [
                'appid' => $app['appid'],
                'secret' => $app['secret'],
                'code' => $code,
                'grant_type' => 'authorization_code',
            ],
        ]);
        $data = $response->toArray(false);
        if (!empty($data['errcode'])) {
            throw new BusinessException('微信登录失败：' . ($data['errmsg'] ?? '未知错误'));
        }
        if (empty($data['openid'])) {
            throw new BusinessException('微信登录未返回 openid');
        }

        return [
            'openid' => (string)$data['openid'],
            'unionid' => (string)($data['unionid'] ?? ''),
            'access_token' => (string)($data['access_token'] ?? ''),
            'refresh_token' => (string)($data['refresh_token'] ?? ''),
            'expires_in' => (int)($data['expires_in'] ?? 0),
            'scope' => (string)($data['scope'] ?? ''),
        ];
    }
}
