<?php

namespace Leaflow\Cloud;

use RuntimeException;

final class ServiceAccount
{
    public const TOKEN_URI = 'https://account.leaflow.cloud/api/v1/oauth/token';

    private function __construct(
        public readonly string $id,
        public readonly ?string $project,
        private string $kid,
        #[\SensitiveParameter] private string $seed,
    ) {}

    public static function parse(#[\SensitiveParameter] string $json): self
    {
        $doc = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (($doc['type'] ?? '') !== 'service_account' || ($doc['algorithm'] ?? '') !== 'EdDSA'
            || ($doc['token_uri'] ?? '') !== self::TOKEN_URI
            || (isset($doc['project_id']) && !self::isUuid($doc['project_id']))
            || !self::isUuid($doc['service_account_id'] ?? null) || !self::isUuid($doc['key_id'] ?? null)) {
            throw new RuntimeException('Invalid Leaflow Cloud credentials.');
        }

        // RFC 8410, unencrypted PKCS#8 Ed25519 seed as exported by Leaflow IAM.
        $pem = trim($doc['private_key'] ?? '');
        preg_match('~^-----BEGIN PRIVATE KEY-----\s+([A-Za-z0-9+/=\s]+)-----END PRIVATE KEY-----$~D', $pem, $matches);
        $der = base64_decode($matches[1] ?? '', true);
        $prefix = hex2bin('302e020100300506032b657004220420');
        if (!$der || strlen($der) !== strlen($prefix) + SODIUM_CRYPTO_SIGN_SEEDBYTES || !str_starts_with($der, $prefix)) {
            throw new RuntimeException('Invalid Ed25519 private key.');
        }

        return new self($doc['service_account_id'], $doc['project_id'] ?? null, $doc['key_id'], substr($der, strlen($prefix)));
    }

    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $value);
    }

    public function cacheKey(): string
    {
        return 'leaflow.oauth.'.hash('sha256', $this->id.$this->kid.$this->seed);
    }

    public function assertion(): string
    {
        $now = time();
        $header = ['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $this->kid];
        $claims = ['iss' => $this->id, 'sub' => $this->id, 'aud' => self::TOKEN_URI, 'iat' => $now, 'exp' => $now + 60];
        $encode = fn ($bytes) => sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $input = $encode(json_encode($header)).'.'.$encode(json_encode($claims));
        $key = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($this->seed));

        return $input.'.'.$encode(sodium_crypto_sign_detached($input, $key));
    }
}
