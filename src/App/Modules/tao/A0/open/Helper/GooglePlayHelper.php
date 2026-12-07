<?php

namespace App\Modules\tao\A0\open\Helper;

use Phax\Foundation\AppService;
use Phax\Support\Exception\BusinessException;
use Phax\Support\Exception\LogException;

/**
 * Google Play 订阅校验（服务账号 JWT → access token → androidpublisher）。
 */
class GooglePlayHelper
{
    private const string TOKEN_CACHE_KEY = 'tao_google_play_token';
    private const string SCOPE = 'https://www.googleapis.com/auth/androidpublisher';

    /**
     * 校验 Google Play 订阅，返回到期时间与订单号。
     *
     * @return array{expires_at:int,order_id:string,product_id:string,base_plan_id:string,state:string,raw:array}
     * @throws \Exception
     */
    public function verifySubscription(
        string $appid,
        string $productId,
        string $purchaseToken
    ): array {
        $app = GoogleProxyHelper::appConfig($appid);
        $packageName = (string)($app['package_name'] ?? '');
        if ($packageName === '') {
            throw new BusinessException('未配置 Android 包名');
        }
        if ($purchaseToken === '') {
            throw new BusinessException('购买凭证不能为空');
        }

        $token = $this->accessToken();
        $path = 'androidpublisher/v3/applications/'
            . rawurlencode($packageName)
            . '/purchases/subscriptionsv2/tokens/'
            . rawurlencode($purchaseToken);

        $response = GoogleProxyHelper::request('GET', 'androidpublisher.googleapis.com', $path, [
            'headers' => ['Authorization: Bearer ' . $token],
            'timeout' => 15,
        ]);
        $data = $response['body'];
        if ($response['status'] !== 200 || isset($data['error'])) {
            throw new BusinessException(
                'Google Play 订阅校验失败：'
                . (string)($data['error']['message'] ?? $data['error_description'] ?? '未知错误')
            );
        }

        $expiresAt = 0;
        $resolvedProductId = '';
        $resolvedBasePlanId = '';
        foreach (($data['lineItems'] ?? []) as $item) {
            $expiry = (string)($item['expiryTime'] ?? '');
            if ($expiry !== '') {
                $expiresAt = max($expiresAt, (int)strtotime($expiry));
            }
            if ($resolvedProductId === '') {
                $resolvedProductId = (string)($item['productId'] ?? '');
                $resolvedBasePlanId = (string)($item['offerDetails']['basePlanId'] ?? '');
            }
        }
        if ($expiresAt <= 0) {
            throw new BusinessException('Google Play 未返回订阅到期时间');
        }
        if ($resolvedProductId !== '' && $resolvedProductId !== $productId) {
            throw new BusinessException('Google Play 商品与下单商品不一致');
        }

        $state = (string)($data['subscriptionState'] ?? '');
        if ($state !== '' && !str_contains($state, 'ACTIVE')) {
            throw new BusinessException('Google Play 订阅当前不可用：' . $state);
        }

        return [
            'expires_at' => $expiresAt,
            'order_id' => (string)($data['latestOrderId'] ?? $data['orderId'] ?? ''),
            'product_id' => $resolvedProductId !== '' ? $resolvedProductId : $productId,
            'base_plan_id' => $resolvedBasePlanId,
            'state' => $state,
            'raw' => $data,
        ];
    }

    /**
     * 服务账号 JWT 换取 access token（缓存到过期前 60 秒）。
     *
     * @throws \Exception
     */
    public function accessToken(): string
    {
        $cache = AppService::cache();
        if ($cache->has(self::TOKEN_CACHE_KEY)) {
            $cached = $cache->get(self::TOKEN_CACHE_KEY);
            if (is_array($cached)
                && !empty($cached['token'])
                && (int)($cached['exp'] ?? 0) > time() + 60
            ) {
                return (string)$cached['token'];
            }
        }

        $account = $this->serviceAccount();
        $now = time();
        $header = $this->b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = $this->b64url(json_encode([
            'iss' => $account['client_email'],
            'scope' => self::SCOPE,
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $input = $header . '.' . $payload;
        if (!openssl_sign($input, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new LogException('Google 服务账号 JWT 签名失败');
        }
        $jwt = $input . '.' . $this->b64url($signature);

        $response = GoogleProxyHelper::request('POST', 'oauth2.googleapis.com', 'token', [
            'body' => [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ],
            'timeout' => 15,
        ]);
        $data = $response['body'];
        if ($response['status'] !== 200 || empty($data['access_token'])) {
            throw new LogException('Google 服务账号获取 access token 失败', [
                'status' => $response['status'],
                'data' => $data,
            ]);
        }

        $expiresIn = (int)($data['expires_in'] ?? 3600);
        $cache->set(self::TOKEN_CACHE_KEY, [
            'token' => $data['access_token'],
            'exp' => time() + $expiresIn - 60,
        ]);
        return (string)$data['access_token'];
    }

    /**
     * @return array{client_email:string,private_key:string}
     * @throws \Exception
     */
    private function serviceAccount(): array
    {
        $config = GoogleProxyHelper::config();
        $path = (string)($config['service_account'] ?? '');
        if ($path === '') {
            throw new BusinessException('未配置 Google 服务账号');
        }
        if (!str_starts_with($path, '/') && !preg_match('/^[A-Za-z]:[\\\\\\/]/', $path)) {
            $path = PATH_ROOT . ltrim($path, '/\\');
        }
        if (!is_file($path)) {
            throw new LogException('Google 服务账号文件不存在', ['path' => $path]);
        }
        $json = json_decode((string)file_get_contents($path), true);
        if (!is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
            throw new LogException('Google 服务账号文件格式错误', ['path' => $path]);
        }
        return [
            'client_email' => (string)$json['client_email'],
            'private_key' => (string)$json['private_key'],
        ];
    }

    private function b64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
