<?php
/**
 * MCP Hub Connect 0.11.0: offers new versions of this module in PrestaShop's own Module Manager.
 *
 * PrestaShop 9 lets a module add modules "from a remote source" with the hook actionListModules
 * (the same way PrestaShop's ps_distributionapiclient offers its native modules). This class only
 * tells PrestaShop that a newer version exists and where its ZIP is; downloading, unpacking and
 * running the upgrade scripts is done by PrestaShop itself (Modules → Module Manager → Upgrade).
 *
 * - update.json in the public repository gives only the version and the supported PrestaShop range.
 * - The download address is never taken from update.json: it is built here from the fixed repository
 *   and the validated version (…/releases/download/vX.Y.Z/ecconnect.zip). PrestaShop takes the module
 *   name from the file name, so the release asset must be called exactly ecconnect.zip.
 * - Checked at most every 12 hours (1 hour after a failure), 3 s timeout, no redirects, max 4 kB,
 *   only in the back office (the hook does not run for shop visitors). Any problem = nothing offered.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class EcconnectUpdate
{
    const REPOSITORY = 'https://github.com/Euroclean/mcp-hub-connect-prestashop';
    const MANIFEST_URL = 'https://raw.githubusercontent.com/Euroclean/mcp-hub-connect-prestashop/main/update.json';
    const CACHE_KEY = 'EC_CONNECT_UPDATE_V1';
    const TTL_OK = 43200;
    const TTL_FAIL = 3600;
    const MAX_BYTES = 4096;
    const VERSION_RE = '/^\d{1,3}\.\d{1,3}\.\d{1,3}$/';

    /**
     * Entries for actionListModules: empty, or one entry when a newer, compatible version exists.
     *
     * @param string $current installed module version
     * @param string $prestashopVersion _PS_VERSION_
     * @param callable|null $fetch function(string $url): ?string (tests); default = cURL
     * @param int|null $now unix time (tests)
     *
     * @return array<int, array<string, string>>
     */
    public static function moduleList($current, $prestashopVersion, $fetch = null, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $info = self::cached($now);
        if ($info === null) {
            $body = $fetch ? call_user_func($fetch, self::MANIFEST_URL) : self::download(self::MANIFEST_URL);
            $info = self::parse($body);
            self::store($info, $now);
        }
        $version = self::offer($info, $current, $prestashopVersion);
        if ($version === null) {
            return array();
        }

        return array(array(
            'name' => 'ecconnect',
            'version_available' => $version,
            'download_url' => self::downloadUrl($version),
        ));
    }

    /** Fixed address of the release asset; the version must already be validated. */
    public static function downloadUrl($version)
    {
        return self::REPOSITORY . '/releases/download/v' . $version . '/ecconnect.zip';
    }

    /**
     * Strict manifest check: {"version":"X.Y.Z","prestashop_min":"9.0.0","prestashop_max":"9.99.99"}.
     *
     * @return array<string, string>|null
     */
    public static function parse($body)
    {
        if (!is_string($body) || $body === '' || strlen($body) > self::MAX_BYTES) {
            return null;
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return null;
        }
        foreach (array('version', 'prestashop_min', 'prestashop_max') as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || !preg_match(self::VERSION_RE, $data[$field])) {
                return null;
            }
        }

        return array(
            'version' => $data['version'],
            'prestashop_min' => $data['prestashop_min'],
            'prestashop_max' => $data['prestashop_max'],
        );
    }

    /** The version to offer: only newer than installed and meant for this PrestaShop version. */
    public static function offer($info, $current, $prestashopVersion)
    {
        if (!is_array($info) || !isset($info['version'])) {
            return null;
        }
        if (!preg_match(self::VERSION_RE, (string) $current) || version_compare($info['version'], $current, '<=')) {
            return null;
        }
        if (version_compare($prestashopVersion, $info['prestashop_min'], '<')
            || version_compare($prestashopVersion, $info['prestashop_max'], '>')) {
            return null;
        }

        return $info['version'];
    }

    /** Remembered result, or null when it is time to ask again. */
    private static function cached($now)
    {
        $raw = Configuration::getGlobalValue(self::CACHE_KEY);
        $saved = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($saved) || !isset($saved['checked_at'])) {
            return null;
        }
        $ttl = isset($saved['info']) && is_array($saved['info']) ? self::TTL_OK : self::TTL_FAIL;
        if ((int) $saved['checked_at'] + $ttl <= $now || (int) $saved['checked_at'] > $now) {
            return null;
        }

        return isset($saved['info']) && is_array($saved['info']) ? $saved['info'] : array();
    }

    private static function store($info, $now)
    {
        Configuration::updateGlobalValue(self::CACHE_KEY, json_encode(array('checked_at' => (int) $now, 'info' => $info)));
    }

    /** Clears the remembered result (configuration page "Zkontrolovat aktualizaci"). */
    public static function forget()
    {
        Configuration::deleteByName(self::CACHE_KEY);
    }

    /** Small GET without redirects; null on any error. */
    private static function download($url)
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $curl = curl_init($url);
        $body = '';
        curl_setopt_array($curl, array(
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array('Accept: application/json'),
            CURLOPT_USERAGENT => 'MCP-Hub-Connect/' . Ecconnect::VERSION,
            CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$body) {
                if (strlen($body) + strlen($chunk) > EcconnectUpdate::MAX_BYTES) {
                    return 0; // stop: answer too large
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ));
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return $ok !== false && $status === 200 ? $body : null;
    }
}
