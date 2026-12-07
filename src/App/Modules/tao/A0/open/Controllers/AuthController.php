<?php
/*
* Copyright (c) 2024-present
* Author: tao996<lvshutao@outlook.com>
* 
* For the full copyright and license information, please view the LICENSE.txt
* file that was distributed with this source code.
*/

namespace App\Modules\tao\A0\open\Controllers;

use App\Modules\tao\A0\open\BaseOpenAppController;
use App\Modules\tao\A0\open\Service\GoogleBindService;
use App\Modules\tao\A0\open\Service\OpenAppService;
use App\Modules\tao\Models\SystemUser;
use App\Modules\tao\Services\UserService;
use App\Modules\tao\TaoAppService;
use Phax\Foundation\AppService;
use Phax\Support\Exception\BusinessException;
use Phax\Support\Logger;
use Phax\Support\Validate;

class AuthController extends BaseOpenAppController
{
    // 注意：节点名统一为小驼峰（Router::formatNodeName），不能写成 bind-wechat
    protected array|string $openActions = ['puid', 'login', 'google', 'bindWechat'];

    /**
     * 使用统一平台登录码，格式 puid.id
     * @return array
     */
    public function puidAction()
    {
        $this->mustPostMethod();

        // 增加验证码校验，防止 PUID 暴力破解
        $captchaKey = 'open_puid_captcha';
        if (empty($this->requestData['captcha']) || empty($this->requestData['captcha']['value'])) {
            $a = rand(10, 50);
            $b = rand(10, 50);
            $c = $a + $b;
            $rule = "{$a}+{$b}=?";
            AppService::session()->set($captchaKey, [
                'answer' => (string)$c,
                'expire' => time() + 120,
                'attempts' => 0,
            ]);
            return [
                'rule' => $rule,
            ];
        } else {
            $captchaData = AppService::session()->get($captchaKey);
            if (empty($captchaData) || empty($captchaData['answer'])) {
                throw new BusinessException('验证码不存在，请重新获取', [
                    'captchaData' => $captchaData,
                ]);
            }
            if ($captchaData['expire'] < time()) {
                AppService::session()->remove($captchaKey);
                throw new BusinessException('验证码已过期，请重新获取', [
                    'captchaData' => $captchaData,
                ]);
            }
            if ($captchaData['attempts'] >= 3) {
                AppService::session()->remove($captchaKey);
                throw new BusinessException('验证码错误次数过多，请重新获取', [
                    'captchaData' => $captchaData,
                ]);
            }
            if ((string)$this->requestData['captcha']['value'] !== (string)$captchaData['answer']) {
                $captchaData['attempts'] += 1;
                AppService::session()->set($captchaKey, $captchaData);
                if (IS_DEBUG) {
                    Logger::debug('验证码错误', [
                        'key' => $captchaKey,
                        'requestData' => $this->requestData,
                        'captchaData' => $captchaData
                    ]);
                }
                throw new BusinessException('验证码错误', [
                    'captchaData' => $captchaData,
                    'expect' => (string)$this->requestData['captcha']['value'],
                ]);
            }
            AppService::session()->remove($captchaKey);
        }

        $puid = $this->requestData['puid'] ?? '';
        if (empty($puid)) {
            throw new BusinessException('puid 参数不能为空', [
                'requestData' => $this->requestData
            ]);
        }
        $items = explode('.', $puid);
        if (empty($items) || count($items) != 2) {
            throw new BusinessException('puid 参数格式错误', [
                'reason' => 'empty($items) || count($items) != 2',
                'items' => $items,
            ]);
        }
        if (intval($items[1]) < 1) {
            throw new BusinessException('puid 参数格式错误', [
                'reason' => 'intval($items[1]) < 1',
                'items' => $items,
            ]);
        } elseif (empty($items[0])) {
            throw new BusinessException('puid 参数格式错误', [
                'reason' => 'empty($items[0])',
                'items' => $items,
            ]);
        }
        if ($user = SystemUser::queryBuilder($this->getDI())
            ->int('id', $items[1])->string('puid', $items[0])
            ->int('status', 1)
            ->findFirstArray()) {
            return $this->authData($user);
        } else {
            throw new BusinessException('没有找到用户信息', [
                'items' => $items,
            ]);
        }
    }

    /**
     * 账号密码登录
     * @return array
     */
    public function loginAction(): array
    {
        Validate::checkData($this->requestData, [
            'account|账号' => 'required',
            'password|密码' => 'required'
        ]);
        if (empty($this->requestData['captcha']) || empty($this->requestData['captcha']['value'])) {
            // 生成服务端验证码：存储到 session，仅返回规则给客户端
            $a = rand(10, 50);
            $b = rand(10, 50);
            $c = $a + $b;
            $rule = "{$a}+{$b}=?";
            $captchaKey = 'open_login_captcha';
            AppService::session()->set($captchaKey, [
                'answer' => (string)$c,
                'expire' => time() + 120,
                'attempts' => 0,
            ]);
            return [
                'rule' => $rule,
            ];
        } else {
            // 校验验证码：从 session 中取出答案进行比对
            $captchaKey = 'open_login_captcha';
            $captchaData = AppService::session()->get($captchaKey);
            if (empty($captchaData) || empty($captchaData['answer'])) {
                throw new BusinessException('验证码不存在，请重新获取', [
                    'captchaKey' => $captchaKey,
                    'captchaData' => $captchaData,
                ]);
            }
            if ($captchaData['expire'] < time()) {
                AppService::session()->remove($captchaKey);
                throw new BusinessException('验证码已过期，请重新获取', [
                    'captchaData' => $captchaData,
                ]);
            }
            // 错误次数检查：最多允许3次尝试
            if ($captchaData['attempts'] >= 3) {
                AppService::session()->remove($captchaKey);
                throw new BusinessException('验证码错误次数过多，请重新获取', [
                    'captchaData' => $captchaData
                ]);
            }
            if ((string)$this->requestData['captcha']['value'] !== (string)$captchaData['answer']) {
                $captchaData['attempts'] += 1;
                AppService::session()->set($captchaKey, $captchaData);
                throw new BusinessException('验证码错误', [
                    'captchaData' => $captchaData,
                    'expect' => (string)$this->requestData['captcha']['value'],
                ]);
            }
            // 验证通过后立即销毁
            AppService::session()->remove($captchaKey);
        }

        $user = UserService::loginWithPassword(
            $this->requestData['account'],
            $this->requestData['password']
        )->toArray();
        return $this->authData($user);
    }

    /**
     * Google 原生登录：校验 ID Token，按 Google 绑定/邮箱查找或创建用户。
     * @method POST
     * @query {appid:开放平台移动应用 appid}
     * @body {id_token:Google Sign-In 返回的 ID Token}
     * @throws \Exception
     */
    public function googleAction(): array
    {
        $this->mustPostMethod();
        Validate::checkData($this->requestData, [
            'id_token|Google ID Token' => 'required',
        ]);
        $appid = $this->getAppid();
        if (!OpenAppService::kindCompare($appid, 'app')) {
            throw new BusinessException('appid 不是开放平台移动应用');
        }

        $profile = TaoAppService::googleAuthHelper()->verifyIdToken(
            $appid,
            (string)$this->requestData['id_token']
        );
        $user = GoogleBindService::findOrCreateUser($appid, $profile);
        UserService::activeStatus($user);

        if (IS_DEBUG) {
            Logger::debug('AuthController.googleAction', [
                'appid' => $appid,
                'user_id' => $user->id,
                'email' => $profile['email'],
            ]);
        }
        return $this->authData($user->toArray());
    }

    /**
     * 已登录用户绑定微信。
     * @method POST
     * @query {appid:开放平台移动应用 appid}
     * @body {code:微信 wxLogin 返回的 code}
     * @throws \Exception
     */
    public function bindWechatAction(): array
    {
        $this->mustPostMethod();
        Validate::checkData($this->requestData, [
            'code|微信登录凭证' => 'required',
        ]);
        $appid = $this->getAppid();
        if (!OpenAppService::kindCompare($appid, 'app')) {
            throw new BusinessException('appid 不是开放平台移动应用');
        }
        $app = OpenAppService::getWithAppid($appid);
        $user = $this->loginUser();
        $data = TaoAppService::wechatAppHelper()->code2Session(
            $app,
            (string)$this->requestData['code']
        );
        GoogleBindService::bindWechat($app, $data, $user);

        return [
            'bound' => true,
            'openid' => $data['openid'],
            'unionid' => $data['unionid'],
        ];
    }

    /**
     * @throws \Exception
     */
    private function authData(array $user): array
    {
        $systemUser = UserService::mustGetUser(['id' => (int) $user['id']]);
        UserService::activeStatus($systemUser);

        $baseInfo = [
            'user_id' => $systemUser->id,
            'nickname' => $systemUser->nickname,
            'avatar_url' => $systemUser->head_img,
            'wechat_bound' => GoogleBindService::hasWechatBind((int)$systemUser->id),
            'gmail_bound' => GoogleBindService::hasGmailBind((int)$systemUser->id),
        ];
        $baseInfo['ts'] = $this->tryGetLoginAuth()
            ->getAdapter()->saveUser($systemUser);
        return $baseInfo;
    }
}