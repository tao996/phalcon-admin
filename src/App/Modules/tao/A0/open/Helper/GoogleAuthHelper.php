<?php

namespace App\Modules\tao\A0\open\Helper;

use Phax\Support\Exception\BusinessException;

/**
 * Google 原生登录 ID Token 校验（oauth2 tokeninfo，经代理）。
 */
class GoogleAuthHelper
{
    /**
     * @return array{sub:string,email:string,name:string,picture:string,email_verified:bool}
     * @throws \Exception
     */
    public function verifyIdToken(string $appid, string $idToken): array
    {
        if ($idToken === '') {
            throw new BusinessException('Google ID Token 不能为空');
        }
        $app = GoogleProxyHelper::appConfig($appid);
        $allowed = array_values(array_filter([
            (string)($app['google_android_client_id'] ?? ''),
            (string)($app['google_web_client_id'] ?? ''),
        ]));
        if (empty($allowed)) {
            throw new BusinessException('未配置 Google 客户端 ID');
        }

        $response = GoogleProxyHelper::request(
            'GET',
            'oauth2.googleapis.com',
            'tokeninfo?' . http_build_query(['id_token' => $idToken]),
        );
        $data = $response['body'];
        if ($response['status'] !== 200 || isset($data['error'])) {
            throw new BusinessException(
                'Google 登录校验失败：'
                . (string)($data['error_description'] ?? $data['error'] ?? '未知错误')
            );
        }
        if (!in_array((string)($data['aud'] ?? ''), $allowed, true)) {
            throw new BusinessException('Google ID Token 的 aud 不匹配');
        }
        $iss = (string)($data['iss'] ?? '');
        if (!in_array($iss, ['accounts.google.com', 'https://accounts.google.com'], true)) {
            throw new BusinessException('Google ID Token 的 iss 不合法');
        }
        if ((int)($data['exp'] ?? 0) <= time()) {
            throw new BusinessException('Google ID Token 已过期');
        }
        if (empty($data['sub'])) {
            throw new BusinessException('Google 未返回用户标识');
        }

        return [
            'sub' => (string)$data['sub'],
            'email' => (string)($data['email'] ?? ''),
            'name' => (string)($data['name'] ?? ''),
            'picture' => (string)($data['picture'] ?? ''),
            'email_verified' => filter_var(
                $data['email_verified'] ?? false,
                FILTER_VALIDATE_BOOLEAN
            ),
        ];
    }
}
