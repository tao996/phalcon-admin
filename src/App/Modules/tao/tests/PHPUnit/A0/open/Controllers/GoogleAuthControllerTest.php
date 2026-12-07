<?php

namespace App\Modules\tao\tests\PHPUnit\A0\open\Controllers;

use App\Modules\tao\A0\open\Controllers\AuthController;
use App\Modules\tao\A0\open\Helper\GoogleAuthHelper;
use App\Modules\tao\Models\SystemUser;
use App\Modules\tao\Models\SystemUserBind;
use App\Modules\tao\tests\Helper\MyTestTaoControllerHelper;
use Phax\Foundation\AppService;
use PHPUnit\Framework\TestCase;

class GoogleAuthControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        \Mockery::close();
    }

    /**
     * @throws \Exception
     */
    public function testGoogleLoginIssuesAppToken()
    {
        $email = 'g' . time() . '@u.tt';
        $sub = 'gsub' . time();
        $profile = [
            'sub' => $sub,
            'email' => $email,
            'name' => 'Google Login',
            'picture' => '',
            'email_verified' => true,
        ];

        $helper = \Mockery::mock(GoogleAuthHelper::class);
        $helper->shouldReceive('verifyIdToken')
            ->once()
            ->with('wx5cafcf44cbde0db9', 'id-token')
            ->andReturn($profile);
        AppService::getDi()->setShared('tao.googleAuthHelper', fn() => $helper);

        try {
            /**
             * @var AuthController $cc
             */
            list($tc, $cc) = MyTestTaoControllerHelper::with(AuthController::class);
            $tc->login()->initialize()
                ->setQueryData(['appid' => 'wx5cafcf44cbde0db9'])
                ->setPostMethod();
            $cc->requestData = ['id_token' => 'id-token'];

            $result = $cc->googleAction();

            $this->assertArrayHasKey('ts', $result);
            $this->assertNotEmpty($result['ts']);
            $this->assertSame('Google Login', $result['nickname']);
            $this->assertNotEmpty($result['user_id']);
            $this->assertFalse($result['wechat_bound']);
            $this->assertTrue($result['gmail_bound']);
        } finally {
            $user = SystemUser::queryBuilder()
                ->string('email', $email)
                ->findFirstModel();
            $bind = SystemUserBind::queryBuilder()
                ->string('open_id', $sub)
                ->findFirstModel();
            $bind?->delete();
            $user?->delete();
        }
    }
}
