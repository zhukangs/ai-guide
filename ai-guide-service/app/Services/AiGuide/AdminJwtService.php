<?php

namespace App\Services\AiGuide;

use App\Models\AiGuideAdminUser;
use Firebase\JWT\JWT;
use RuntimeException;

class AdminJwtService
{
    private $secret;
    private $ttl;
    private $issuer = 'ai-guide-service-admin';
    private $audience = 'ai-guide-admin';

    public function __construct(string $secret, int $ttl = 7200)
    {
        $this->secret = $secret;
        $this->ttl = max(300, $ttl);
    }

    public function issue(AiGuideAdminUser $user): array
    {
        if ($this->secret === '') throw new RuntimeException('Admin JWT 密钥未配置');
        $now = time();
        $expiresAt = $now + $this->ttl;
        $payload = [
            'iss' => $this->issuer,
            'aud' => $this->audience,
            'sub' => (string) $user->id,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $expiresAt,
            'role' => $user->role,
            'permissions' => $user->permissions(),
        ];
        return ['access_token' => JWT::encode($payload, $this->secret, 'HS256'), 'expires_at' => $expiresAt];
    }

    public function decode(string $token): array
    {
        if ($this->secret === '') throw new RuntimeException('Admin JWT 密钥未配置');
        $claims = (array) JWT::decode($token, $this->secret, ['HS256']);
        if (($claims['iss'] ?? '') !== $this->issuer || ($claims['aud'] ?? '') !== $this->audience) {
            throw new RuntimeException('Admin JWT 签发方或受众不合法');
        }
        return $claims;
    }
}
