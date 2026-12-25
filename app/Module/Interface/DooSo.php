<?php

namespace App\Module\Interface;

use App\Models\User;
use App\Module\LocalAuth;
use App\Module\LocalTranslator;

/**
 * 本地认证适配器。
 *
 * 保留原 DooSo 的公开方法签名，内部改为纯 PHP 实现，不再加载 doo.so / FFI。
 */
class DooSo
{
    private string $token = '';
    private array $tokenInfo = [];
    private ?string $language = null;

    public function __construct($token = null, $language = null)
    {
        $this->language = $language === null ? null : (string)$language;
        $decoded = LocalAuth::decodeToken($token);
        if ($decoded) {
            $this->token = (string)$token;
            $this->tokenInfo = $decoded;
        }
    }

    /**
     * 本地认证状态（无人数限制）
     */
    public function license(): array
    {
        return LocalAuth::license();
    }

    public function licenseDecode($license): array
    {
        return LocalAuth::licenseDecode($license);
    }

    public function licenseSave($license): void
    {
        LocalAuth::licenseSave($license);
    }

    /**
     * 当前会员ID（来自请求的token）
     */
    public function userId(): int
    {
        return (int)($this->tokenInfo['userid'] ?? 0);
    }

    /**
     * token是否过期（来自请求的token）
     */
    public function userExpired(): bool
    {
        return LocalAuth::tokenExpired($this->tokenInfo);
    }

    /**
     * token过期时间（来自请求的token）
     */
    public function userExpiredAt(): ?string
    {
        return $this->tokenInfo['expired_at'] ?? null;
    }

    /**
     * 当前会员邮箱地址（来自请求的token）
     */
    public function userEmail(): string
    {
        return (string)($this->tokenInfo['email'] ?? '');
    }

    /**
     * 当前会员Encrypt（来自请求的token）
     */
    public function userEncrypt(): string
    {
        return (string)($this->tokenInfo['encrypt'] ?? '');
    }

    /**
     * 当前会员token（来自请求的token）
     */
    public function userToken(): string
    {
        return $this->token;
    }

    /**
     * 创建帐号
     */
    public function userCreate($email, $password): User|null
    {
        return LocalAuth::createUser($email, $password);
    }

    /**
     * 生成token（编码token）
     */
    public function tokenEncode($userid, $email, $encrypt, int $days = 15): string
    {
        return LocalAuth::encodeToken((int)$userid, (string)$email, (string)$encrypt, $days);
    }

    /**
     * 解码token
     */
    public function tokenDecode($token): array
    {
        return LocalAuth::decodeToken($token);
    }

    /**
     * 翻译
     */
    public function translate($text, ?string $lang = ""): string
    {
        if (empty($text)) {
            return "";
        }
        if (empty($lang)) {
            $lang = $this->language;
        }
        return LocalTranslator::translate($text, $lang);
    }

    /**
     * md5防破解
     */
    public function md5s($text, string $password = ""): string
    {
        return LocalAuth::hashPassword((string)$text, $password);
    }

    /**
     * 获取php容器mac地址组
     */
    public function macs(): array
    {
        return LocalAuth::macs();
    }

    /**
     * 获取当前SN
     */
    public function dooSN(): string
    {
        return LocalAuth::dooSN();
    }

    /**
     * 获取当前版本
     */
    public function dooVersion(): string
    {
        return LocalAuth::dooVersion();
    }
}
