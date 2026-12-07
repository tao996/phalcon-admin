<?php

namespace App\Modules\tao\A0\open\Helper;

use Phax\Foundation\AppService;
use Phax\Support\Exception\BusinessException;

/**
 * Google Play RTDN 推送的 OIDC 校验。
 *
 * Pub/Sub 开启「推送身份验证」后会带 `Authorization: Bearer <JWT>`，
 * 这里校验签名（Google JWKS）、iss / aud / exp / email。
 */
class GoogleRtdnHelper
{
    private const string CERTS_CACHE_KEY = 'tao_google_oidc_certs';
    private const string CERTS_HOST = 'www.googleapis.com';
    private const string CERTS_PATH = 'oauth2/v3/certs';
    private const array ALLOWED_ISSUERS = [
        'accounts.google.com',
        'https://accounts.google.com',
    ];

    /**
     * 测试注入：kid => PEM 公钥；非 null 时跳过网络请求。
     *
     * @var array<string, string>|null
     */
    public static ?array $certsOverride = null;

    /**
     * 校验推送请求的 OIDC Token，失败抛异常。
     *
     * @param string $authorization Authorization 头的完整值
     * @param string $requestUrl 当前请求的完整 URL（用于 aud 兜底匹配）
     * @param string $audience 期望的 audience（可空，空时只匹配请求 URL）
     * @param string $email 期望的推送服务账号（可空）
     * @throws BusinessException
     */
    public static function verify(
        string $authorization,
        string $requestUrl,
        string $audience = '',
        string $email = ''
    ): void {
        if (!preg_match('/^Bearer\s+(.+)$/i', trim($authorization), $matches)) {
            throw new BusinessException('RTDN OIDC 缺少 Authorization');
        }
        $jwt = trim($matches[1]);
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new BusinessException('RTDN OIDC Token 格式错误');
        }
        [$header64, $payload64, $signature64] = $parts;
        $header = json_decode(self::b64urlDecode($header64), true);
        $payload = json_decode(self::b64urlDecode($payload64), true);
        if (!is_array($header) || !is_array($payload)) {
            throw new BusinessException('RTDN OIDC Token 内容错误');
        }
        if (($header['alg'] ?? '') !== 'RS256') {
            throw new BusinessException('RTDN OIDC 仅支持 RS256');
        }
        $kid = (string)($header['kid'] ?? '');
        $publicKey = self::publicKey($kid);
        $verified = openssl_verify(
            $header64 . '.' . $payload64,
            self::b64urlDecode($signature64),
            $publicKey,
            OPENSSL_ALGO_SHA256
        );
        if ($verified !== 1) {
            throw new BusinessException('RTDN OIDC 签名校验失败');
        }

        $now = time();
        if ((int)($payload['exp'] ?? 0) <= $now - 60) {
            throw new BusinessException('RTDN OIDC Token 已过期');
        }
        $issuer = (string)($payload['iss'] ?? '');
        if (!in_array($issuer, self::ALLOWED_ISSUERS, true)) {
            throw new BusinessException('RTDN OIDC 签发方不合法');
        }

        $aud = $payload['aud'] ?? [];
        $audiences = is_array($aud) ? $aud : [$aud];
        $candidates = [];
        foreach ([$audience, $requestUrl] as $value) {
            $value = trim((string)$value);
            if ($value === '') {
                continue;
            }
            $candidates[] = $value;
            $base = strtok($value, '?');
            if (is_string($base) && $base !== '') {
                $candidates[] = $base;
            }
        }
        $matched = false;
        foreach ($audiences as $item) {
            if (in_array((string)$item, $candidates, true)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            throw new BusinessException('RTDN OIDC audience 不匹配');
        }

        $expectedEmail = trim($email);
        if ($expectedEmail !== ''
            && !hash_equals($expectedEmail, (string)($payload['email'] ?? ''))
        ) {
            throw new BusinessException('RTDN OIDC 推送账号不匹配');
        }
    }

    /**
     * @throws BusinessException
     */
    private static function publicKey(string $kid): string
    {
        if (self::$certsOverride !== null) {
            $pem = self::$certsOverride[$kid] ?? '';
            if ($pem === '') {
                throw new BusinessException('RTDN OIDC 公钥不存在');
            }
            return $pem;
        }

        $certs = self::certs();
        if (!isset($certs[$kid])) {
            // 可能刚轮换，刷新一次
            $certs = self::certs(true);
        }
        if (!isset($certs[$kid])) {
            throw new BusinessException('RTDN OIDC 公钥不存在');
        }
        return self::jwkToPem($certs[$kid]);
    }

    /**
     * 读取 Google JWKS（缓存 1 小时）。
     *
     * @return array<string, array>
     * @throws BusinessException
     */
    private static function certs(bool $refresh = false): array
    {
        $cache = AppService::cache();
        if (!$refresh) {
            $cached = $cache->get(self::CERTS_CACHE_KEY);
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        }
        $response = GoogleProxyHelper::request(
            'GET',
            self::CERTS_HOST,
            self::CERTS_PATH,
            ['timeout' => 10]
        );
        $keys = $response['body']['keys'] ?? null;
        if ($response['status'] !== 200 || !is_array($keys)) {
            throw new BusinessException('获取 Google RTDN 公钥失败');
        }
        $certs = [];
        foreach ($keys as $key) {
            if (is_array($key) && !empty($key['kid']) && ($key['kty'] ?? '') === 'RSA') {
                $certs[(string)$key['kid']] = $key;
            }
        }
        $cache->set(self::CERTS_CACHE_KEY, $certs, 3600);
        return $certs;
    }

    /**
     * JWK（RSA n/e）转 PEM 公钥。
     *
     * @throws BusinessException
     */
    private static function jwkToPem(array $jwk): string
    {
        $modulus = ltrim(self::b64urlDecode((string)($jwk['n'] ?? '')), "\x00");
        $exponent = ltrim(self::b64urlDecode((string)($jwk['e'] ?? '')), "\x00");
        if ($modulus === '' || $exponent === '') {
            throw new BusinessException('Google RTDN 公钥格式错误');
        }
        if ((ord($modulus[0]) & 0x80) !== 0) {
            $modulus = "\x00" . $modulus;
        }
        if ((ord($exponent[0]) & 0x80) !== 0) {
            $exponent = "\x00" . $exponent;
        }
        $rsaKey = self::derSequence(
            self::derInteger($modulus) . self::derInteger($exponent)
        );
        $algorithm = self::derSequence(
            self::derOid("\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01") . "\x05\x00"
        );
        $spki = self::derSequence($algorithm . self::derBitString($rsaKey));
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function derSequence(string $content): string
    {
        return self::derTag(0x30, $content);
    }

    private static function derInteger(string $content): string
    {
        return self::derTag(0x02, $content);
    }

    private static function derBitString(string $content): string
    {
        return self::derTag(0x03, "\x00" . $content);
    }

    private static function derOid(string $content): string
    {
        return self::derTag(0x06, $content);
    }

    private static function derTag(int $tag, string $content): string
    {
        return chr($tag) . self::derLength(strlen($content)) . $content;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    /**
     * @throws BusinessException
     */
    private static function b64urlDecode(string $value): string
    {
        $remainder = strlen($value) % 4;
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            throw new BusinessException('RTDN OIDC Token 编码错误');
        }
        return $decoded;
    }
}
