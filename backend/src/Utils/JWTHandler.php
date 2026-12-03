<?php

namespace App\Utils;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

class JWTHandler
{
    private static $secret;
    private static $algorithm = 'HS256';

    public static function init()
    {
        self::$secret = $_ENV['JWT_SECRET'] ?? 'your-secret-key-change-this-in-production';
    }

    /** Durata predefinita del token: 7 giorni */
    public const DEFAULT_TTL = 60 * 60 * 24 * 7;

    public static function encode($payload, int $ttl = self::DEFAULT_TTL)
    {
        self::init();
        $issuedAt = time();
        $expire = $issuedAt + $ttl;

        $token = [
            'iat' => $issuedAt,
            'exp' => $expire,
            'data' => $payload
        ];

        return JWT::encode($token, self::$secret, self::$algorithm);
    }

    public static function decode($token)
    {
        return self::claims($token)?->data;
    }

    /** Token completo (data, iat, exp), null se non valido o scaduto */
    public static function claims($token): ?object
    {
        self::init();
        try {
            return JWT::decode($token, new Key(self::$secret, self::$algorithm));
        } catch (\Exception $e) {
            return null;
        }
    }

    public static function verify($token)
    {
        $decoded = self::decode($token);
        return $decoded !== null;
    }
}
