<?php

namespace App\Modules\tao\A0\open\Service;

use App\Modules\tao\A0\open\Models\OpenUserOpenid;
use App\Modules\tao\A0\open\Models\OpenUserUnionid;
use App\Modules\tao\Config\UserBindPlatform;
use App\Modules\tao\Models\SystemUser;
use App\Modules\tao\Models\SystemUserBind;
use App\Modules\tao\Services\UserService;
use Phax\Support\Exception\BusinessException;
use Phax\Support\Exception\LogException;

/**
 * Google 登录用户查找/创建，以及微信绑定。
 */
class GoogleBindService
{
    /**
     * 按 Google sub 查找；找不到按邮箱自动绑定；都没有则创建用户。
     *
     * @param array{sub:string,email:string,name:string,picture:string,email_verified:bool} $profile
     * @throws \Exception
     */
    public static function findOrCreateUser(string $appid, array $profile): SystemUser
    {
        $sub = (string)($profile['sub'] ?? '');
        if ($sub === '') {
            throw new BusinessException('Google 用户标识为空');
        }

        $bind = self::gmailBind($sub);
        if ($bind && $bind->user_id > 0) {
            if ($user = SystemUser::findFirst((int)$bind->user_id)) {
                return $user;
            }
        }

        $user = null;
        $email = (string)($profile['email'] ?? '');
        if ($email !== '' && !empty($profile['email_verified'])) {
            $user = SystemUser::queryBuilder()
                ->string('email', $email)
                ->int('email_valid', 1)
                ->findFirstModel();
        }

        if (!$user) {
            $user = new SystemUser();
            $user->email = $email;
            $user->email_valid = !empty($profile['email_verified']) ? 1 : 0;
            $user->nickname = (string)($profile['name'] ?? '');
            $user->head_img = (string)($profile['picture'] ?? '');
            UserService::create($user);
        }

        self::saveGmailBind($user, $profile);
        return $user;
    }

    /**
     * 将微信 openid/unionid 绑定到当前用户。
     *
     * @param array{appid:string,platform:int} $app
     * @param array{openid:string,unionid:string,nickname?:string,avatar_url?:string} $data
     * @throws \Exception
     */
    public static function bindWechat(array $app, array $data, SystemUser $user): void
    {
        $appid = (string)($app['appid'] ?? '');
        $openid = (string)($data['openid'] ?? '');
        $unionid = (string)($data['unionid'] ?? '');
        if ($appid === '' || $openid === '') {
            throw new BusinessException('微信登录数据不完整');
        }

        $openidRecord = OpenUserOpenid::queryBuilder()
            ->string('appid', $appid)
            ->string('openid', $openid)
            ->findFirstModel();
        $userId = (int)$user->id;
        if ($openidRecord && (int)$openidRecord->user_id > 0
            && (int)$openidRecord->user_id !== $userId
        ) {
            throw new BusinessException('该微信已绑定其他账号，请更换微信登录');
        }

        if ($unionid !== '') {
            $unionidRecord = OpenUserUnionid::queryBuilder()
                ->string('unionid', $unionid)
                ->findFirstModel();
            if ($unionidRecord && (int)$unionidRecord->user_id > 0
                && (int)$unionidRecord->user_id !== $userId
            ) {
                throw new BusinessException('该微信已绑定其他账号，请更换微信登录');
            }
        }

        $bind = SystemUserBind::queryBuilder()
            ->string('platform', UserBindPlatform::WechatApp)
            ->string('open_id', $openid)
            ->findFirstModel();
        if ($bind && (int)$bind->user_id > 0 && (int)$bind->user_id !== $userId) {
            throw new BusinessException('该微信已绑定其他账号，请更换微信登录');
        }

        if (!$openidRecord) {
            $openidRecord = new OpenUserOpenid();
            $openidRecord->appid = $appid;
            $openidRecord->openid = $openid;
            $openidRecord->platform = (int)($app['platform'] ?? 0);
        }
        $openidRecord->user_id = $userId;
        $openidRecord->unionid = $unionid;
        if (!empty($data['nickname'])) {
            $openidRecord->nickname = (string)$data['nickname'];
        }
        if (!empty($data['avatar_url'])) {
            $openidRecord->avatar_url = (string)$data['avatar_url'];
        }
        if (!$openidRecord->save()) {
            throw new LogException('绑定微信 openid 失败', [
                'errors' => $openidRecord->getErrors(),
                'record' => $openidRecord->toArray(),
            ]);
        }

        if ($unionid !== '') {
            $unionidRecord = OpenUserUnionid::queryBuilder()
                ->string('unionid', $unionid)
                ->findFirstModel();
            if (!$unionidRecord) {
                $unionidRecord = new OpenUserUnionid();
                $unionidRecord->platform = (int)($app['platform'] ?? 0);
                $unionidRecord->unionid = $unionid;
            }
            $unionidRecord->appid = $appid;
            $unionidRecord->user_id = $userId;
            if (!$unionidRecord->save()) {
                throw new LogException('绑定微信 unionid 失败', [
                    'errors' => $unionidRecord->getErrors(),
                    'record' => $unionidRecord->toArray(),
                ]);
            }
        }

        if (!$bind) {
            $bind = new SystemUserBind();
            $bind->platform = UserBindPlatform::WechatApp;
            $bind->open_id = $openid;
        }
        $bind->user_id = $userId;
        $bind->union_id = $unionid;
        $bind->nickname = (string)($data['nickname'] ?? $bind->nickname);
        $bind->avatar = (string)($data['avatar_url'] ?? $bind->avatar);
        $bind->raw_data = json_encode($data);
        if (!$bind->save()) {
            throw new LogException('保存微信绑定关系失败', [
                'errors' => $bind->getErrors(),
                'record' => $bind->toArray(),
            ]);
        }
    }

    /**
     * 用户是否已绑定微信（App 登录）。
     */
    public static function hasWechatBind(int $userId): bool
    {
        if ($userId < 1) {
            return false;
        }
        $bind = SystemUserBind::queryBuilder()
            ->string('platform', UserBindPlatform::WechatApp)
            ->int('user_id', $userId)
            ->findFirstModel();
        return $bind !== null;
    }

    /**
     * 用户是否已绑定 Gmail。
     */
    public static function hasGmailBind(int $userId): bool
    {
        if ($userId < 1) {
            return false;
        }
        $bind = SystemUserBind::queryBuilder()
            ->string('platform', UserBindPlatform::Gmail)
            ->int('user_id', $userId)
            ->findFirstModel();
        return $bind !== null;
    }

    private static function gmailBind(string $sub): SystemUserBind|null
    {
        return SystemUserBind::queryBuilder()
            ->string('platform', UserBindPlatform::Gmail)
            ->string('open_id', $sub)
            ->findFirstModel();
    }

    /**
     * @param array{sub:string,email:string,name:string,picture:string} $profile
     * @throws \Exception
     */
    private static function saveGmailBind(SystemUser $user, array $profile): void
    {
        $sub = (string)($profile['sub'] ?? '');
        $bind = self::gmailBind($sub);
        if (!$bind) {
            $bind = new SystemUserBind();
            $bind->platform = UserBindPlatform::Gmail;
            $bind->open_id = $sub;
        }
        $bind->user_id = $user->id;
        $bind->nickname = (string)($profile['name'] ?? $bind->nickname);
        $bind->avatar = (string)($profile['picture'] ?? $bind->avatar);
        $bind->raw_data = json_encode($profile);
        if (!$bind->save()) {
            throw new LogException('保存 Google 绑定关系失败', [
                'errors' => $bind->getErrors(),
                'record' => $bind->toArray(),
            ]);
        }
    }
}
