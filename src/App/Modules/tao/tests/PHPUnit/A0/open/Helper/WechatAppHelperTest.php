<?php

namespace App\Modules\tao\tests\PHPUnit\A0\open\Helper;

use App\Modules\tao\A0\open\Helper\WechatAppHelper;
use App\Modules\tao\sdk\SdkHelper;
use Phax\Support\Exception\BusinessException;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class WechatAppHelperTest extends TestCase
{
    protected function setUp(): void
    {
        SdkHelper::easyWechat(); // symfony/http-client 等类在 phar 中
    }

    protected function tearDown(): void
    {
        \Mockery::close();
    }

    private function app(array $override = []): array
    {
        return array_merge([
            'appid' => 'wx5cafcf44cbde0db9',
            'secret' => 'test_secret',
            'kind' => 'app',
            'platform' => 1,
        ], $override);
    }

    private function mockClient(array $apiData): HttpClientInterface
    {
        $response = \Mockery::mock(ResponseInterface::class);
        $response->shouldReceive('toArray')->with(false)->andReturn($apiData);

        $client = \Mockery::mock(HttpClientInterface::class);
        $client->shouldReceive('request')
            ->once()
            ->with('GET', 'sns/oauth2/access_token', \Mockery::on(function (array $options) {
                return ($options['query']['appid'] ?? '') === 'wx5cafcf44cbde0db9'
                    && ($options['query']['code'] ?? '') === 'test_code'
                    && ($options['query']['grant_type'] ?? '') === 'authorization_code';
            }))
            ->andReturn($response);
        return $client;
    }

    /**
     * @throws \Exception
     */
    public function testCode2SessionSuccess()
    {
        $client = $this->mockClient([
            'openid' => 'openid_1',
            'unionid' => 'unionid_1',
            'access_token' => 'token_1',
            'refresh_token' => 'refresh_1',
            'expires_in' => 7200,
            'scope' => 'snsapi_userinfo',
        ]);

        $result = (new WechatAppHelper($client))->code2Session($this->app(), 'test_code');

        $this->assertSame('openid_1', $result['openid']);
        $this->assertSame('unionid_1', $result['unionid']);
        $this->assertSame('token_1', $result['access_token']);
        $this->assertSame(7200, $result['expires_in']);
    }

    /**
     * @throws \Exception
     */
    public function testCode2SessionWithApiError()
    {
        $client = $this->mockClient(['errcode' => 40029, 'errmsg' => 'invalid code']);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('invalid code');
        (new WechatAppHelper($client))->code2Session($this->app(), 'test_code');
    }

    /**
     * @throws \Exception
     */
    public function testCode2SessionWithoutOpenid()
    {
        $client = $this->mockClient(['access_token' => 'token_1']);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('未返回 openid');
        (new WechatAppHelper($client))->code2Session($this->app(), 'test_code');
    }

    public function testEmptyCodeRejected()
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('code 不能为空');
        (new WechatAppHelper(\Mockery::mock(HttpClientInterface::class)))
            ->code2Session($this->app(), '');
    }

    public function testNonAppKindRejected()
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('不是开放平台移动应用');
        (new WechatAppHelper(\Mockery::mock(HttpClientInterface::class)))
            ->code2Session($this->app(['kind' => 'mini']), 'test_code');
    }

    public function testNonWechatPlatformRejected()
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('仅支持微信开放平台移动应用');
        (new WechatAppHelper(\Mockery::mock(HttpClientInterface::class)))
            ->code2Session($this->app(['platform' => 2]), 'test_code');
    }
}
