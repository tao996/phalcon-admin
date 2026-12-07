<?php

namespace App\Modules\tao\A0\open\Helper;

use Phax\Foundation\AppService;
use Phax\Support\Exception\LogException;

/**
 * Google API 代理请求（海外 nginx 路径前缀代理）。
 *
 * 配置位于 config.php 的 $data['androidapp']：
 * - google_proxy: 代理前缀，如 https://host/xxxx/
 * - google_proxy_password: nginx 校验头密码
 * - google_proxy_header: 头名，默认 dspassword
 */
class GoogleProxyHelper
{
    public static function config(): array
    {
        $config = AppService::config()->getArray('androidapp');
        return is_array($config) ? $config : [];
    }

    /**
     * 读取某个开放平台 appid 的 Google 配置。
     */
    public static function appConfig(string $appid): array
    {
        $apps = self::config()['apps'] ?? [];
        return is_array($apps[$appid] ?? null) ? $apps[$appid] : [];
    }

    /**
     * 生成代理后的完整 URL。
     */
    public static function url(string $host, string $path): string
    {
        $proxy = trim((string)(self::config()['google_proxy'] ?? ''));
        if ($proxy === '') {
            return 'https://' . $host . '/' . ltrim($path, '/');
        }
        return rtrim($proxy, '/') . '/' . $host . '/' . ltrim($path, '/');
    }

    /**
     * 发起 Google API 请求，返回 {status, body, raw}。
     *
     * @param array{body?:array|string,headers?:array,timeout?:int} $options
     * @throws LogException
     */
    public static function request(
        string $method,
        string $host,
        string $path,
        array $options = []
    ): array {
        $url = self::url($host, $path);
        $headers = $options['headers'] ?? [];
        $headers[] = 'Accept: application/json';

        $config = self::config();
        $proxy = trim((string)($config['google_proxy'] ?? ''));
        if ($proxy !== '' && !empty($config['google_proxy_password'])) {
            $header = (string)($config['google_proxy_header'] ?? 'dspassword');
            $headers[] = $header . ': ' . $config['google_proxy_password'];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => (int)($options['timeout'] ?? 10),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        if (array_key_exists('body', $options)) {
            $body = $options['body'];
            if (is_array($body)) {
                if (!in_array('Content-Type: application/x-www-form-urlencoded', $headers, true)) {
                    $headers[] = 'Content-Type: application/x-www-form-urlencoded';
                    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                }
                $body = http_build_query($body);
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        // PHP 8.0+ 的 curl_close 无实际作用，PHP 8.5 起已弃用，这里不再调用

        if ($raw === false) {
            throw new LogException('Google 代理请求失败', [
                'url' => $url,
                'error' => $error,
            ]);
        }

        $json = json_decode((string)$raw, true);
        return [
            'status' => $status,
            'body' => is_array($json) ? $json : [],
            'raw' => (string)$raw,
        ];
    }
}
