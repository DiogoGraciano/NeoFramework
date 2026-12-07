<?php
declare(strict_types=1);

namespace NeoFramework\Core;

use NeoFramework\Core\Config\CryptoConfig;

class Criptrografy
{
    private const CIPHER = 'aes-256-cbc';
    private const MAC_ALGO = 'sha3-512';
    private const MAC_LENGTH = 64;

    /**
     * Criptografa uma string usando AES-256-CBC com Encrypt-then-MAC (IV + ciphertext).
     */
    public static function encrypt(?string $data): ?string
    {
        if ($data === null || $data === '') {
            return null;
        }

        $config = CryptoConfig::from(Config::repository());
        $firstKey = $config->decodedEncryptionKey();
        $secondKey = $config->decodedAuthenticationKey();

        $ivLength = openssl_cipher_iv_length(self::CIPHER);
        if ($ivLength === false || $ivLength < 1) {
            throw new \RuntimeException('Failed to resolve IV length for cipher.');
        }

        $iv = random_bytes($ivLength);
        $ciphertext = openssl_encrypt($data, self::CIPHER, $firstKey, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new \RuntimeException('Failed to encrypt payload.');
        }

        $mac = hash_hmac(self::MAC_ALGO, $iv . $ciphertext, $secondKey, true);
        $output = rtrim(strtr(base64_encode($iv . $mac . $ciphertext), '+/', '-_'), '=');

        return $output;
    }

    /**
     * Descriptografa uma string criptografada com encrypt().
     * Verifica o HMAC antes de descriptografar para evitar padding oracle.
     */
    public static function decrypt(?string $input): ?string
    {
        if ($input === null || $input === '') {
            return null;
        }

        $normalized = strtr($input, ['-' => '+', '_' => '/', '@' => '/']);
        $padding = strlen($normalized) % 4;
        if ($padding !== 0) {
            $normalized .= str_repeat('=', 4 - $padding);
        }

        $mix = base64_decode($normalized, true);
        if ($mix === false) {
            return null;
        }

        $ivLength = openssl_cipher_iv_length(self::CIPHER);
        if ($ivLength === false || $ivLength < 1 || strlen($mix) <= $ivLength + self::MAC_LENGTH) {
            return null;
        }

        $config = CryptoConfig::from(Config::repository());
        $firstKey = $config->decodedEncryptionKey();
        $secondKey = $config->decodedAuthenticationKey();

        $iv = substr($mix, 0, $ivLength);
        $mac = substr($mix, $ivLength, self::MAC_LENGTH);
        $ciphertext = substr($mix, $ivLength + self::MAC_LENGTH);

        $expectedMac = hash_hmac(self::MAC_ALGO, $iv . $ciphertext, $secondKey, true);
        if (!hash_equals($mac, $expectedMac)) {
            return null;
        }

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $firstKey, OPENSSL_RAW_DATA, $iv);

        return $plaintext === false ? null : $plaintext;
    }
}
