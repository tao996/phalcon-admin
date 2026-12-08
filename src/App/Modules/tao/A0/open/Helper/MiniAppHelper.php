<?php

namespace App\Modules\tao\A0\open\Helper;

use App\Modules\tao\Config\UserBindPlatform;
use App\Modules\tao\TaoAppService;
use Phax\Foundation\AppService;
use Phax\Support\Exception\BusinessException;
use Phax\Support\Logger;
use Phax\Support\Validate;
use Phax\Utils\MyAssert;

class MiniAppHelper
{
    public function __construct()
    {
    }

    /**
     * 获取授权用户的 session_key 和 openid
     * @link https://demo.fushuilu.com/api/m/tao.open/mini-server/code2session
     * @link [抖音小程序]https://developer.open-douyin.com/docs/resource/zh-CN/mini-app/develop/server/log-in/code-2-session
     * @link [微信小程序]https://developers.weixin.qq.com/miniprogram/dev/OpenApiDoc/user-login/code2Session.html
     * @param array $app 应用配置信息
     * @param string $code 小程序 code
     * @return array{openid:string,session_key:string,unionid:string}
     * @throws \Exception
     */
    public function code2Session(array $app, string $code): array
    {
        MyAssert::mustHasSet($app, ['appid', 'secret', 'kind', 'platform']);
        if ($code === '') {
            throw new BusinessException('code 不能为空');
        }
        // 抖音 ApplicationHelper 需要 sandbox 判断域名，数据库字段有默认值，这里再兜一层
        $app += ['sandbox' => 0];

        switch ($app['platform']) {
            case UserBindPlatform::PlatformTiktok:
                // 注意：不能用 getClient()——它是 AccessTokenAwareClient，会先去换 access_token，
                // 而换 token 的域名是 open.douyin.com，与小程序 API 域名不同，容易串。
                // jscode2session 本身也不需要 access_token，这里用普通客户端直连。
                \App\Modules\tao\sdk\SdkHelper::easyWechat(); // 确保 symfony/http-client 已加载
                $base = !empty($app['sandbox']) ? 'https://open-sandbox.douyin.com' : 'https://developer.toutiao.com';
                $client = \Symfony\Component\HttpClient\HttpClient::create([
                    'base_uri' => $base . '/',
                    'timeout' => 10,
                ]);
                $response = $client->request('POST', 'api/apps/v2/jscode2session', [
                    'json' => [
                        'appid' => $app['appid'],
                        'secret' => $app['secret'],
                        'code' => $code,
                    ],
                ]);
                $data = TaoAppService::tiktokHelper()->openAPIResponseResult($response);
                break;
            case UserBindPlatform::PlatformWechat:
                $application = TaoAppService::applicationHelper()->getMini($app);
                $data = $application->getUtils()->codeToSession($code);
                break;
            default:
                throw new BusinessException('code2Session app platform is invalid');
        }

        // 各平台返回字段不一致：抖音没有 unionid，这里统一成固定结构，避免下游取不到键
        if (empty($data['openid'])) {
            throw new BusinessException('code2Session 未返回 openid');
        }
        $data['unionid'] = (string)($data['unionid'] ?? '');
        $data['session_key'] = (string)($data['session_key'] ?? '');

        return $data;
    }

    /**
     * 发送模板消息
     * @link https://developers.weixin.qq.com/miniprogram/dev/OpenApiDoc/mp-message-management/subscribe-message/sendMessage.html
     * @param array{appid:string, template_id:string, touser:string, data:array, page:string, miniprogram_state:string} $options 配置信息
     */
    public function sendTemplateMessage(string $appid, array $options): \EasyWeChat\Kernel\HttpClient\Response
    {
        Validate::checkData($options, [
            'template_id|模板ID' => 'required',
            'touser|接收者（用户）的 openid' => 'required',
            'data|模板内容' => 'required',
            'miniprogram_state|跳转小程序类型' => 'in:developer,trial,formal',
            'lang|语言' => 'required'
        ]);
        $app = TaoAppService::applicationHelper()->getMini($appid);
        // 测试环境为 $app 提供记录引擎
        if (IS_DEBUG) {
            $logger = AppService::logger();
            if ($logger instanceof \Psr\Log\LoggerInterface) {
                $app->setLogger($logger);
            }
        }
        $api = $app->getClient();
        if (IS_DEBUG) {
            Logger::debug('MiniAppHelper.getClient', $appid, $options);
        }
        // "errcode":47001,"errmsg":"data format error —— 因为使用了 post 而不是 postJson
        return $api->postJson('/cgi-bin/message/subscribe/send', $options);
    }

}