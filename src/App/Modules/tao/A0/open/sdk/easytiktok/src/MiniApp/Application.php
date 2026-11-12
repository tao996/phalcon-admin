<?php

namespace EasyTiktok\MiniApp;


use EasyWeChat\Kernel\Contracts\AccessToken as AccessTokenInterface;
use EasyTiktok\Kernel\HttpClient;

class Application extends \EasyWeChat\MiniApp\Application
{
    public function getAccessToken(): AccessTokenInterface
    {
        if (!$this->accessToken) {
            $sandbox = HttpClient::sandbox($this->config);
            $this->accessToken = new AccessToken(
                appId: $this->getAccount()->getAppId(),
                secret: $this->getAccount()->getSecret(),
                cache: $this->getCache(),
                // token 走 open.douyin.com，不能沿用小程序 API 的 developer.toutiao.com
                httpClient: \Symfony\Component\HttpClient\HttpClient::create([
                    'base_uri' => HttpClient::accessTokenBaseUri($sandbox),
                    'timeout' => 10,
                ]),
                stable: false
            );
        }
        return $this->accessToken;
    }

    protected function getHttpClientDefaultOptions(): array
    {
        return array_merge(['base_uri' => HttpClient::defaultBaseUri(HttpClient::sandbox($this->config))],
            (array)$this->config->get('http', []));
    }
}