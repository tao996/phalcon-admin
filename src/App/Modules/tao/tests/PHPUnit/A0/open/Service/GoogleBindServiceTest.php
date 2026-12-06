<?php

namespace App\Modules\tao\tests\PHPUnit\A0\open\Service;

use App\Modules\tao\A0\open\Models\OpenUserOpenid;
use App\Modules\tao\A0\open\Service\GoogleBindService;
use App\Modules\tao\Models\SystemUser;
use App\Modules\tao\Models\SystemUserBind;
use Phax\Support\Exception\BusinessException;
use PHPUnit\Framework\TestCase;

class GoogleBindServiceTest extends TestCase
{
    /**
     * @throws \Exception
     */
    public function testGoogleLoginAutoBindsExistingEmail()
    {
        $email = 'gb' . time() . '@u.tt';
        $user = new SystemUser();
        $user->email = $email;
        $user->email_valid = 1;
        $user->nickname = 'Wechat User';
        $user->status = 1;
        $this->assertTrue($user->save());

        try {
            $profile = [
                'sub' => 'google-sub-' . time(),
                'email' => $email,
                'name' => 'Google Name',
                'picture' => '',
                'email_verified' => true,
            ];
            $found = GoogleBindService::findOrCreateUser('wx5cafcf44cbde0db9', $profile);

            $this->assertSame($user->id, $found->id, '应按邮箱自动绑定到已有用户');
            $bind = SystemUserBind::queryBuilder()
                ->string('platform', 'gmail')
                ->string('open_id', $profile['sub'])
                ->findFirstModel();
            $this->assertNotNull($bind);
            $this->assertSame($user->id, $bind->user_id);
        } finally {
            $createdBind = SystemUserBind::queryBuilder()
                ->string('open_id', $profile['sub'] ?? '')
                ->findFirstModel();
            $createdBind?->delete();
            $user->delete();
        }
    }

    /**
     * @throws \Exception
     */
    public function testBindWechatRejectsOtherUser()
    {
        $owner = new SystemUser();
        $owner->email = 'wo' . time() . '@u.tt';
        $owner->email_valid = 1;
        $owner->status = 1;
        $this->assertTrue($owner->save());

        $other = new SystemUser();
        $other->email = 'wt' . time() . '@u.tt';
        $other->email_valid = 1;
        $other->status = 1;
        $this->assertTrue($other->save());

        $openid = 'op-conflict-' . time();
        $record = new OpenUserOpenid();
        $record->platform = 1;
        $record->appid = 'wx5cafcf44cbde0db9';
        $record->user_id = $owner->id;
        $record->openid = $openid;
        $this->assertTrue($record->save());

        try {
            $this->expectException(BusinessException::class);
            $this->expectExceptionMessage('该微信已绑定其他账号');
            GoogleBindService::bindWechat(
                ['appid' => 'wx5cafcf44cbde0db9', 'platform' => 1],
                ['openid' => $openid, 'unionid' => ''],
                $other
            );
        } finally {
            $record->delete();
            $owner->delete();
            $other->delete();
        }
    }
}
