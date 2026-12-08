<?php

namespace App\Modules\tao\A0\open\Controllers\weixin;

use App\Modules\tao\A0\open\BaseOpenAppController;
use App\Modules\tao\A0\open\Service\OpenAppService;
use App\Modules\tao\A0\open\Service\OpenUserService;
use App\Modules\tao\Config\Config;
use App\Modules\tao\Config\UserBindPlatform;
use App\Modules\tao\Models\SystemUser;
use App\Modules\tao\TaoAppService;
use Phax\Support\Exception\BusinessException;
use Phax\Support\Logger;
use Phax\Support\Validate;

/**
 * 微信开放平台移动应用（App）登录
 *
 * 与公众号网页授权、小程序 code2Session 不同，这里使用开放平台移动应用的
 * OAuth2 接口：App 端 wxLogin 拿到 code → 服务端 sns/oauth2/access_token 换 openid。
 *
 * @link https://developers.weixin.qq.com/doc/oplatform/Mobile_App/WeChat_Login/Development_Guide.html
 */
class AppController extends BaseOpenAppController
{
    protected array|string $openActions = '*';

    /**
     * App 微信登录（登录或注册）
     * @method POST
     * @query {appid:开放平台移动应用 appid}
     * @body {code:wxLogin 返回的登录凭证, userInfo?:{avatarUrl:string,nickName:string}}
     * @return array{user_id:int,nickname:string,avatar_url:string,openid:string,unionid:string,ts:string,expired_at:int}
     * @throws \Exception
     */
    public function loginAction(): array
    {
        $this->mustPostMethod();

        Validate::checkData($this->requestData, [
            'code|登录凭证' => 'required',
        ]);

        $appid = $this->getAppid();
        if (!OpenAppService::kindCompare($appid, 'app')) {
            throw new BusinessException('appid 不是开放平台移动应用');
        }
        $app = OpenAppService::getWithAppid($appid);
        if ($app['platform'] != UserBindPlatform::PlatformWechat) {
            throw new BusinessException('appid 不是微信开放平台应用');
        }

        // code -> openid / unionid
        $data = TaoAppService::wechatAppHelper()->code2Session($app, $this->requestData['code']);
        // 注册或更新本地用户
        $baseInfo = OpenUserService::save($app, $data, $this->requestData['userInfo'] ?? []);

        // 签发本系统登录态（与小程序 code2Session 一致）
        $user = new SystemUser();
        $user->id = $baseInfo['user_id'];
        $ttl = Config::appAuthTokenTtl();
        // 强制使用 App Token 适配器：请求未带 kind=app/data=jsonbody 时
        // 自动选择会退化为 Web Session，签发无签名的 ts，导致后续接口 401
        $auth = $this->tryGetLoginAuth();
        $auth->setAuthAdapter($this->loginAdapter);
        $baseInfo['ts'] = $auth->getAdapter()->saveUser($user, [
            'EX' => $ttl,
        ]);
        $baseInfo['expired_at'] = time() + $ttl - 60;
        $baseInfo['unionid'] = $data['unionid'];

        if (IS_DEBUG) {
            Logger::debug('AppController.loginAction', $baseInfo, $data);
        }
        return $baseInfo;
    }
}
