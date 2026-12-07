<?php

namespace App\Modules\tao\tests\PHPUnit\A0\open\Helper;

use App\Modules\tao\A0\open\Helper\GoogleRtdnHelper;
use App\Modules\tao\tests\Helper\RtdnTestKey;
use Phax\Support\Exception\BusinessException;
use PHPUnit\Framework\TestCase;

class GoogleRtdnHelperTest extends TestCase
{
    private const string AUDIENCE = 'https://demo.gu19.cn/api/m/tao.open/app.pay/google-notify?appid=wx5cafcf44cbde0db9&token=abc';
    private const string EMAIL = 'revenuecat-api@jbook-backend.iam.gserviceaccount.com';
    private const string KID = RtdnTestKey::KID;

    private string $privateKey = RtdnTestKey::PRIVATE_KEY;

    protected function setUp(): void
    {
        GoogleRtdnHelper::$certsOverride = [
            self::KID => RtdnTestKey::PUBLIC_KEY,
        ];
    }

    protected function tearDown(): void
    {
        GoogleRtdnHelper::$certsOverride = null;
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function token(array $payload = [], ?string $privateKey = null): string
    {
        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => self::KID];
        $payload = array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => self::AUDIENCE,
            'email' => self::EMAIL,
            'email_verified' => true,
            'exp' => time() + 600,
            'iat' => time(),
        ], $payload);
        $input = $this->encode(json_encode($header))
            . '.' . $this->encode(json_encode($payload));
        openssl_sign($input, $signature, $privateKey ?? $this->privateKey, OPENSSL_ALGO_SHA256);
        return $input . '.' . $this->encode($signature);
    }

    public function testValidTokenPasses()
    {
        GoogleRtdnHelper::verify(
            'Bearer ' . $this->token(),
            'https://demo.gu19.cn/api/m/tao.open/app.pay/google-notify',
            self::AUDIENCE,
            self::EMAIL
        );
        $this->assertTrue(true);
    }

    public function testMissingAuthorizationRejected()
    {
        $this->expectException(BusinessException::class);
        GoogleRtdnHelper::verify('', '', self::AUDIENCE, self::EMAIL);
    }

    public function testBadSignatureRejected()
    {
        [$header, $payload, $signature] = explode('.', $this->token());
        // 篡改 payload 但保留原签名
        $tamperedPayload = $this->encode(json_encode([
            'iss' => 'https://accounts.google.com',
            'aud' => self::AUDIENCE,
            'email' => self::EMAIL,
            'exp' => time() + 600,
        ]));
        $this->expectException(BusinessException::class);
        GoogleRtdnHelper::verify(
            'Bearer ' . $header . '.' . $tamperedPayload . '.' . $signature,
            '',
            self::AUDIENCE,
            self::EMAIL
        );
    }

    public function testWrongAudienceRejected()
    {
        $this->expectException(BusinessException::class);
        GoogleRtdnHelper::verify(
            'Bearer ' . $this->token(['aud' => 'https://evil.example.com/hook']),
            '',
            self::AUDIENCE,
            self::EMAIL
        );
    }

    public function testExpiredTokenRejected()
    {
        $this->expectException(BusinessException::class);
        GoogleRtdnHelper::verify(
            'Bearer ' . $this->token(['exp' => time() - 120]),
            '',
            self::AUDIENCE,
            self::EMAIL
        );
    }

    public function testWrongEmailRejected()
    {
        $this->expectException(BusinessException::class);
        GoogleRtdnHelper::verify(
            'Bearer ' . $this->token(['email' => 'other@example.com']),
            '',
            self::AUDIENCE,
            self::EMAIL
        );
    }

    public function testAudienceFallsBackToRequestUrl()
    {
        GoogleRtdnHelper::verify(
            'Bearer ' . $this->token(['aud' => 'https://demo.gu19.cn/api/m/tao.open/app.pay/google-notify']),
            'https://demo.gu19.cn/api/m/tao.open/app.pay/google-notify?appid=wx5cafcf44cbde0db9&token=abc',
            self::AUDIENCE,
            self::EMAIL
        );
        $this->assertTrue(true);
    }
}
