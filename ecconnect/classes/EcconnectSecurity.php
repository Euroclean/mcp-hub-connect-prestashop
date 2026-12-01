<?php
/**
 * MCP Hub Connect security helpers for PrestaShop 9.x and PHP 8.1+.
 */
class EcconnectSecurity
{
    const CODE_BYTES = 32;
    const TOKEN_BYTES = 32;
    const PAIR_TTL_SECONDS = 600;
    const MAX_LIMIT = 25;
    const MAX_OFFSET = 10000;

    public static function randomHex($bytes)
    {
        if (!is_int($bytes) || $bytes < 16 || $bytes > 64) {
            throw new InvalidArgumentException('invalid_random_length');
        }

        return bin2hex(random_bytes($bytes));
    }


    /**
     * Stateless, short-lived CSRF token for Back Office forms on PrestaShop 9.
     * Derived from the installation secret, employee, shop and 15-minute slot.
     * No dynamic session/cookie writes required on a GET request.
     */
    public static function configurationCsrfToken($key, $employeeId, $shopId, $now = null)
    {
        if (!is_string($key) || strlen($key) < 16 ||
            !is_int($employeeId) || $employeeId <= 0 ||
            !is_int($shopId) || $shopId <= 0) {
            return '';
        }
        if ($now === null) {
            $now = time();
        }
        if (!is_int($now) || $now < 0) {
            return '';
        }
        $slot = (int) floor($now / 900);
        return hash_hmac('sha256', 'ecconnect:admin-form:v1:' . $employeeId . ':' . $shopId . ':' . $slot, $key);
    }

    public static function isConfigurationCsrfValid($provided, $key, $employeeId, $shopId, $now = null)
    {
        if (!is_string($provided) || preg_match('/^[0-9a-f]{64}$/D', $provided) !== 1) {
            return false;
        }
        if ($now === null) {
            $now = time();
        }
        if (!is_int($now) || $now < 0) {
            return false;
        }
        $current = self::configurationCsrfToken($key, $employeeId, $shopId, $now);
        $previous = self::configurationCsrfToken($key, $employeeId, $shopId, max(0, $now - 900));
        return ($current !== '' && hash_equals($current, $provided)) ||
            ($previous !== '' && hash_equals($previous, $provided));
    }

    public static function isPairingCode($candidate)
    {
        return is_string($candidate) && preg_match('/^[a-f0-9]{64}$/D', $candidate) === 1;
    }

    public static function hashSecret($secret)
    {
        return hash('sha256', $secret);
    }

    public static function isAuthorized($storedHash, $providedToken)
    {
        if (!is_string($storedHash) || preg_match('/^[a-f0-9]{64}$/D', $storedHash) !== 1) {
            return false;
        }
        if (!self::isPairingCode($providedToken)) {
            return false;
        }

        return hash_equals($storedHash, self::hashSecret($providedToken));
    }

    public static function extractBearerToken($headers)
    {
        if (!is_array($headers)) {
            return null;
        }
        $value = null;
        foreach ($headers as $key => $header) {
            if (strtolower((string) $key) === 'authorization' && is_string($header)) {
                if ($value !== null) {
                    return null;
                }
                $value = $header;
            }
        }
        if (!is_string($value) || preg_match('/^Bearer ([a-f0-9]{64})$/D', $value, $matches) !== 1) {
            return null;
        }
        return $matches[1];
    }

    public static function pagination($offset, $limit)
    {
        $offset = (string) $offset;
        $limit = (string) $limit;
        // No +1, 001, floating point, or large int conversion ambiguity.
        if (preg_match('/^(0|[1-9][0-9]{0,4})$/D', $offset) !== 1 ||
            preg_match('/^[1-9][0-9]{0,1}$/D', $limit) !== 1) {
            return null;
        }
        $parsedOffset = (int) $offset;
        $parsedLimit = (int) $limit;
        if ($parsedOffset > self::MAX_OFFSET || $parsedLimit > self::MAX_LIMIT) {
            return null;
        }
        return array('offset' => $parsedOffset, 'limit' => $parsedLimit);
    }

    public static function compatibleEnvironment($version, $phpVersion)
    {
        return preg_match('/^9\.[0-9]+\.[0-9]+(?:\.[0-9]+)?$/D', (string) $version) === 1 &&
            version_compare((string) $phpVersion, '8.1.0', '>=');
    }

    public static function json($data)
    {
        return json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
