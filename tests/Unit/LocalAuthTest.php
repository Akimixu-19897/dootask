<?php

namespace Tests\Unit;

use App\Module\Doo;
use App\Module\Interface\DooSo;
use App\Module\LocalAuth;
use Carbon\Carbon;
use Tests\TestCase;

class LocalAuthTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Doo::setLanguage('zh');
        parent::tearDown();
    }

    public function test_password_hash_matches_existing_seed_account(): void
    {
        // database/seeders/UsersTableSeeder.php 中的历史管理员账号
        $this->assertSame('7d996ac317f1b9db564750ef3b8790fc', LocalAuth::hashPassword('123456', 'AJnoOb'));
        $this->assertSame('7d996ac317f1b9db564750ef3b8790fc', Doo::md5s('123456', 'AJnoOb'));
    }

    public function test_token_round_trip_and_tamper_rejection(): void
    {
        $token = Doo::tokenEncode(42, 'user@example.com', 'abc123', 2);
        $info = Doo::tokenDecode($token);

        $this->assertSame(42, $info['userid']);
        $this->assertSame('user@example.com', $info['email']);
        $this->assertSame('abc123', $info['encrypt']);
        $this->assertNotNull($info['expired_at']);

        $doo = new DooSo($token, 'en');
        $this->assertSame(42, $doo->userId());
        $this->assertSame('user@example.com', $doo->userEmail());
        $this->assertSame('abc123', $doo->userEncrypt());
        $this->assertSame($token, $doo->userToken());
        $this->assertFalse($doo->userExpired());

        // 改动签名区中间的一个完整 base64 字符，确保不是只改到末尾填充位
        $pos = intdiv(strlen($token), 2);
        $tampered = substr($token, 0, $pos) . ($token[$pos] === 'A' ? 'B' : 'A') . substr($token, $pos + 1);
        $this->assertSame([], Doo::tokenDecode($tampered));
        $this->assertSame(0, (new DooSo($tampered))->userId());
        $this->assertSame('', (new DooSo($tampered))->userToken());
        $this->assertSame([], Doo::tokenDecode('not-a-token'));
        $this->assertSame([], Doo::tokenDecode(null));
    }

    public function test_token_expiry_and_forever(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 1, 1, 12, 0, 0));
        $token = Doo::tokenEncode(7, 'a@b.com', 'enc', 1);
        $doo = new DooSo($token);
        $this->assertFalse($doo->userExpired());

        Carbon::setTestNow(Carbon::create(2026, 1, 3, 12, 0, 0));
        $this->assertTrue($doo->userExpired());

        $forever = Doo::tokenEncode(7, 'a@b.com', 'enc', 0);
        $info = Doo::tokenDecode($forever);
        $this->assertNull($info['expired_at']);
        $this->assertFalse((new DooSo($forever))->userExpired());
    }

    public function test_local_license_is_unlimited_and_ignores_binding(): void
    {
        $license = Doo::license();

        $this->assertSame('local', $license['mode']);
        $this->assertSame(0, $license['people']);
        $this->assertNull(Doo::licenseBindingError($license));
        $this->assertSame('local-auth/1.0', Doo::dooVersion());
    }

    public function test_backend_translation_uses_bundled_language_files(): void
    {
        Doo::setLanguage('en');
        $this->assertSame('Personal Project', Doo::translate('个人项目'));
        $this->assertSame('Password setting cannot be less than 6 digits', Doo::translate('密码设置不能小于6位数'));
        $this->assertSame('(*) done, (*) unfinished', Doo::translate('完成(*)项，未完成(*)项'));

        Doo::setLanguage('zh');
        $this->assertSame('个人项目', Doo::translate('个人项目'));
    }
}
