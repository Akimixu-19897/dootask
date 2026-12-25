<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * 本地独立认证实现（clean-room）。
 *
 * 只依赖项目公开的数据库结构和业务接口约定，不加载 doo.so、不调用 FFI，
 * 也不读取或校验官方 License。
 *
 * - 密码哈希沿用既有账号的算法：md5(md5(明文) . encrypt)，已有账号密码可直接登录；
 * - 登录 Token 使用 HMAC-SHA256 签名，载荷包含 userid/email/encrypt/exp；
 * - 用户创建直接写入 users 表，不限制账号数量；
 * - 设备、访问令牌、应用令牌和 WebSocket 继续复用原有业务层。
 */
class LocalAuth
{
    private const TOKEN_VERSION = 1;
    private const TOKEN_SIGNATURE_BYTES = 32;
    private const DEFAULT_TOKEN_DAYS = 15;

    private static ?array $macsCache = null;
    private static ?string $snCache = null;

    /**
     * 密码哈希（与历史账号及 docker/mysql/repassword.sh 保持一致）
     */
    public static function hashPassword(string $text, string $encrypt = ''): string
    {
        return md5(md5($text) . $encrypt);
    }

    /**
     * 生成账号密码盐
     */
    public static function generateEncrypt(): string
    {
        return bin2hex(random_bytes(3));
    }

    /**
     * 生成登录 Token
     *
     * @param int $userid
     * @param string $email
     * @param string $encrypt
     * @param int $days 有效天数；0 或负数表示永久有效
     * @return string
     */
    public static function encodeToken(int $userid, string $email, string $encrypt, int $days = self::DEFAULT_TOKEN_DAYS): string
    {
        $issuedAt = Carbon::now()->timestamp;
        $expiresAt = $days > 0 ? $issuedAt + $days * 86400 : 0;
        $payload = json_encode([
            'v' => self::TOKEN_VERSION,
            'uid' => $userid,
            'email' => $email,
            'enc' => $encrypt,
            'iat' => $issuedAt,
            'exp' => $expiresAt,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new RuntimeException('Unable to encode local auth token');
        }
        $signature = hash_hmac('sha256', $payload, self::tokenSecret(), true);
        return self::base64UrlEncode($payload . $signature);
    }

    /**
     * 解码并校验登录 Token；无效时返回空数组
     *
     * @param mixed $token
     * @return array{userid:int,email:string,encrypt:string,expired_at:?string}|array
     */
    public static function decodeToken(mixed $token): array
    {
        if (!is_string($token) || $token === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $token)) {
            return [];
        }
        $raw = self::base64UrlDecode($token);
        if ($raw === null || strlen($raw) <= self::TOKEN_SIGNATURE_BYTES) {
            return [];
        }
        $payloadJson = substr($raw, 0, -self::TOKEN_SIGNATURE_BYTES);
        $signature = substr($raw, -self::TOKEN_SIGNATURE_BYTES);
        $expected = hash_hmac('sha256', $payloadJson, self::tokenSecret(), true);
        if (!hash_equals($expected, $signature)) {
            return [];
        }
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload) || (int)($payload['v'] ?? 0) !== self::TOKEN_VERSION) {
            return [];
        }
        $userid = (int)($payload['uid'] ?? 0);
        if ($userid <= 0) {
            return [];
        }
        $expiresAt = (int)($payload['exp'] ?? 0);
        $expiredAt = $expiresAt > 0
            ? Carbon::createFromTimestamp($expiresAt, config('app.timezone'))->toDateTimeString()
            : null;
        return [
            'userid' => $userid,
            'email' => (string)($payload['email'] ?? ''),
            'encrypt' => (string)($payload['enc'] ?? ''),
            'expired_at' => $expiredAt,
        ];
    }

    /**
     * Token 是否已过期；永久 Token 返回 false
     */
    public static function tokenExpired(array $tokenInfo): bool
    {
        $expiredAt = $tokenInfo['expired_at'] ?? null;
        if (!$expiredAt) {
            return false;
        }
        return Carbon::parse($expiredAt)->isBefore(Carbon::now());
    }

    /**
     * 创建用户（不限制人数）
     */
    public static function createUser($email, $password): User
    {
        $email = trim((string)$email);
        if ($email === '') {
            throw new ApiException('注册失败');
        }
        if (User::whereEmail($email)->exists()) {
            throw new ApiException('邮箱地址已存在');
        }
        $encrypt = self::generateEncrypt();
        $user = User::createInstance([
            'email' => $email,
            'nickname' => '',
            'identity' => '',
            'profession' => '',
            'userimg' => '',
            'encrypt' => $encrypt,
            'password' => self::hashPassword((string)$password, $encrypt),
        ]);
        try {
            if (!$user->save()) {
                throw new ApiException('注册失败');
            }
        } catch (QueryException $e) {
            // 并发注册时由 users.email 唯一索引兜底
            if (User::whereEmail($email)->exists()) {
                throw new ApiException('邮箱地址已存在');
            }
            throw $e;
        }
        return $user;
    }

    /**
     * 本地认证状态（替代 doo.so 的 License 信息）
     */
    public static function license(): array
    {
        return [
            'mode' => 'local',
            'people' => 0,
            'sn' => self::dooSN(),
            'mac' => self::macs(),
            'ip' => [],
            'domain' => [],
            'email' => [],
            'expired_at' => null,
            'created_at' => null,
        ];
    }

    /**
     * 本地认证不解析官方 License
     */
    public static function licenseDecode($license): array
    {
        return [];
    }

    /**
     * 本地认证不需要保存官方 License
     */
    public static function licenseSave($license): void
    {
        throw new ApiException('未开放此功能');
    }

    /**
     * 当前运行环境的 MAC 地址
     */
    public static function macs(): array
    {
        if (self::$macsCache !== null) {
            return self::$macsCache;
        }
        $macs = [];
        $dir = '/sys/class/net';
        if (is_dir($dir)) {
            foreach (scandir($dir) ?: [] as $iface) {
                if ($iface === '.' || $iface === '..') {
                    continue;
                }
                $file = "{$dir}/{$iface}/address";
                if (!is_readable($file)) {
                    continue;
                }
                $mac = strtoupper(trim((string)@file_get_contents($file)));
                if ($mac !== '00:00:00:00:00:00' && Base::isMac($mac)) {
                    $macs[] = $mac;
                }
            }
        }
        $macs = array_values(array_unique($macs));
        sort($macs);
        return self::$macsCache = $macs;
    }

    /**
     * 当前终端标识（本地生成，稳定且不依赖官方 License）
     */
    public static function dooSN(): string
    {
        if (self::$snCache !== null) {
            return self::$snCache;
        }
        $parts = [];
        foreach (['/etc/machine-id', '/var/lib/dbus/machine-id'] as $file) {
            if (is_readable($file)) {
                $machineId = trim((string)@file_get_contents($file));
                if ($machineId !== '') {
                    $parts[] = $machineId;
                    break;
                }
            }
        }
        $hostname = gethostname();
        if (is_string($hostname) && $hostname !== '') {
            $parts[] = $hostname;
        }
        $parts = array_merge($parts, self::macs());
        if (!$parts) {
            $parts[] = base_path();
        }
        return self::$snCache = 'LOCAL-' . strtoupper(substr(hash('sha256', implode('|', $parts)), 0, 24));
    }

    public static function dooVersion(): string
    {
        return 'local-auth/1.0';
    }

    /**
     * Token 签名密钥：优先 AUTH_SECRET，其次 APP_KEY
     */
    private static function tokenSecret(): string
    {
        $key = trim((string)config('dootask.auth_secret', ''));
        if ($key === '') {
            $key = trim((string)config('app.key', ''));
        }
        if ($key === '') {
            // 仅在未配置 APP_KEY 的测试/开发环境兜底；生产环境必须配置 APP_KEY
            $key = 'dootask-local-auth|' . base_path();
        }
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded !== false) {
                $key = $decoded;
            }
        }
        return $key;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        $remainder = strlen($data) % 4;
        if ($remainder === 1) {
            return null;
        }
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }
}
