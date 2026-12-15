<?php
/**
 * Authenticated encryption for secrets stored in the database (OAuth
 * refresh tokens and the like).
 *
 * Key material, first match wins:
 *   1. PTA_TOOLS_TOKEN_KEY constant (wp-config.php)
 *   2. PTA_TOOLS_TOKEN_KEY environment variable (e.g. a Container Apps secret)
 *   3. A random key generated once and kept in its own option
 *
 * wp_salt() is deliberately not used: wp-config.php is regenerated on every
 * revision of a container-hosted site, so anything encrypted with it
 * would become unreadable after each deploy. The option fallback survives
 * deploys but sits in the same database as the ciphertext, so it only keeps
 * tokens out of logs, exports and casual reads; set the constant or the
 * environment variable for real separation.
 *
 * Changing the key makes existing ciphertext undecryptable; callers treat
 * that as "reconnect needed".
 *
 * @package AzurePlugin
 * @since   3.147.220
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Token_Crypto {

    const KEY_OPTION = 'azure_pta_token_key';
    const KEY_NAME   = 'PTA_TOOLS_TOKEN_KEY';

    /**
     * @param string $plaintext
     * @param string $context   Binds the ciphertext to one use; decrypting with another context fails.
     * @return string|false
     */
    public static function encrypt($plaintext, $context) {
        $key = self::key($context);
        if ($key === '') {
            return false;
        }
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return 'v1s:' . base64_encode($nonce . sodium_crypto_secretbox((string) $plaintext, $nonce, $key));
        }
        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt((string) $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $context);
            return $cipher === false ? false : 'v1o:' . base64_encode($iv . $tag . $cipher);
        }
        return false;
    }

    /**
     * @return string|false False when the ciphertext is malformed, tampered with, or the key changed.
     */
    public static function decrypt($ciphertext, $context) {
        $ciphertext = (string) $ciphertext;
        $key = self::key($context);
        if ($key === '' || strlen($ciphertext) < 5) {
            return false;
        }
        $raw = base64_decode(substr($ciphertext, 4), true);
        if ($raw === false) {
            return false;
        }
        $version = substr($ciphertext, 0, 4);
        if ($version === 'v1s:' && function_exists('sodium_crypto_secretbox_open')) {
            if (strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                return false;
            }
            $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
            return $plain === false ? false : $plain;
        }
        if ($version === 'v1o:' && function_exists('openssl_decrypt')) {
            if (strlen($raw) <= 28) {
                return false;
            }
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $context);
            return $plain === false ? false : $plain;
        }
        return false;
    }

    /**
     * Where the key comes from: constant, env or option.
     */
    public static function key_source() {
        if (defined(self::KEY_NAME) && (string) constant(self::KEY_NAME) !== '') {
            return 'constant';
        }
        if ((string) getenv(self::KEY_NAME) !== '') {
            return 'env';
        }
        return 'option';
    }

    /**
     * 32-byte key for one context.
     */
    private static function key($context) {
        switch (self::key_source()) {
            case 'constant':
                $material = (string) constant(self::KEY_NAME);
                break;
            case 'env':
                $material = (string) getenv(self::KEY_NAME);
                break;
            default:
                $material = (string) get_option(self::KEY_OPTION, '');
                if (strlen($material) < 32) {
                    $material = bin2hex(random_bytes(32));
                    update_option(self::KEY_OPTION, $material, false);
                }
        }
        return hash_hmac('sha256', 'pta-tools-token|' . (string) $context, $material, true);
    }
}
