<?php

namespace EasyTiktok\Kernel;

class HttpClient
{
    public static function sandbox(\EasyWeChat\Kernel\Contracts\Config $config)
    {
        return $config->get('sandbox', 0);
    }

    public static function create(int $sandbox): \Symfony\Contracts\HttpClient\HttpClientInterface
    {
        return \Symfony\Component\HttpClient\HttpClient::create(['base_uri' => self::defaultBaseUri($sandbox)]);
    }

    public static function defaultBaseUri(int $sandbox): string
    {
        return $sandbox ? 'https://open-sandbox.douyin.com/' : 'https://developer.toutiao.com/';
    }

    /**
     * 换取 access_token 的域名和小程序 API 域名不同（open.douyin.com）。
     * 用错域名会被重定向到 microapp.bytedance.com 并返回 HTML。
     */
    public static function accessTokenBaseUri(int $sandbox): string
    {
        return $sandbox ? 'https://open-sandbox.douyin.com/' : 'https://open.douyin.com/';
    }
}