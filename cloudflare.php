#!/usr/bin/php -d open_basedir=/usr/syno/bin/ddns
<?php
/**
 * Cloudflare DDNS agent for Synology DSM
 * @link https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain
 * @version 2.0
 * @license MIT
 * @author https://github.com/mrikirill
 */

/**
 * Synology passes 5 arguments in order:
 * 0 - not in use
 * 1 - username - uses for domains: domain1.com|vpn.domain2.com
 * 2 - password - Cloudflare API token
 * 3 - hostname - the script doesn't use it due to input limits
 * 4 - IPv4     - Synology provided IPv4
 */
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'])) {
    if ($argc !== 5) {
        $envDebug = getenv('CF_DDNS_DEBUG');
        if (
            $envDebug !== false
            && in_array(strtolower(trim($envDebug)), ['1', 'true', 'yes', 'on'], true)
            && defined('STDERR')
        ) {
            fwrite(
                STDERR,
                '[CF-DDNS] Expected 4 arguments (domains, api_token, hostname, ipv4); received ' . ($argc - 1) . ".\n"
            );
        }
        echo SynologyOutput::BAD_PARAMS;
        exit();
    }

    $cf = new SynologyCloudflareDDNSAgent($argv[2], $argv[1], $argv[4]);
    $cf->setDnsRecords();
    $cf->updateDnsRecords();
}

class SynologyOutput
{
    const SUCCESS = 'good';               // Update successfully
    const NO_HOSTNAME = 'nohost';         // The hostname specified does not exist in this user account
    const HOSTNAME_INCORRECT = 'notfqdn'; // The hostname specified is not a fully-qualified domain name
    const AUTH_FAILED = 'badauth';        // Authenticate failed
    const DDNS_FAILED = '911';            // There is a problem or scheduled maintenance on provider side
    const BAD_HTTP_REQUEST = 'badagent';  // HTTP method/parameters is not permitted
    const BAD_PARAMS = 'badparam';        // Bad params
}

/**
 * Cloudflare api client
 * @link https://developers.cloudflare.com/api/
 */
class CloudflareAPI
{
    const API_URL = 'https://api.cloudflare.com';
    private $apiKey;

    public function __construct($apiKey)
    {
        $this->apiKey = $apiKey;
    }

    /**
     * Makes an API call to the specified Cloudflare endpoint.
     *
     * @param string $method The HTTP method to use (GET, POST, PUT, PATCH).
     * @param string $path The API endpoint path to call.
     * @param array $data Optional data to send with the request.
     * @return array The JSON-decoded response from the API call.
     * @throws Exception If an error occurs during the API call.
     */
    private function call($method, $path, $data = [])
    {
        $options = [
            CURLOPT_URL => self::API_URL . '/' . $path,
            CURLOPT_HTTPHEADER => ["Authorization: Bearer $this->apiKey", "Content-Type: application/json"],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_VERBOSE => false,
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ];

        switch ($method) {
            case "GET":
                $options[CURLOPT_HTTPGET] = true;
                break;
            case "POST":
                $options[CURLOPT_POST] = true;
                $options[CURLOPT_POSTFIELDS] = json_encode($data);
                break;
            case "PUT":
                $options[CURLOPT_CUSTOMREQUEST] = "PUT";
                $options[CURLOPT_POSTFIELDS] = json_encode($data);
                break;
            case "PATCH":
                $options[CURLOPT_CUSTOMREQUEST] = "PATCH";
                $options[CURLOPT_POSTFIELDS] = json_encode($data);
                break;
            default:
                throw new Exception("Invalid HTTP method: $method");
        }

        $req = curl_init();
        $httpCode = 0;
        try {
            curl_setopt_array($req, $options);
            $res = curl_exec($req);
            $httpCode = (int) curl_getinfo($req, CURLINFO_HTTP_CODE);

            if (curl_errno($req)) {
                throw new Exception('Curl error: ' . curl_error($req));
            }
        } finally {
            if (is_resource($req)) {
                curl_close($req);
            }
        }

        $json = json_decode($res, true);

        if (!is_array($json) || empty($json['success'])) {
            throw new Exception($this->formatApiError($json, $httpCode));
        }

        return $json;
    }

    /**
     * Formats a safe, human-readable Cloudflare API error without exposing credentials.
     *
     * @param mixed $json
     * @param int $httpCode
     * @return string
     */
    private function formatApiError($json, $httpCode)
    {
        if (is_array($json) && !empty($json['errors']) && is_array($json['errors'])) {
            $parts = [];
            foreach ($json['errors'] as $error) {
                $code = isset($error['code']) ? $error['code'] : 'unknown';
                $msg = isset($error['message']) ? $error['message'] : 'Unknown error';
                $parts[] = "[$code] $msg";
            }
            return 'Cloudflare API error (HTTP ' . $httpCode . '): ' . implode('; ', $parts);
        }

        if ($httpCode > 0) {
            return 'API call failed (HTTP ' . $httpCode . ')';
        }

        return 'API call failed';
    }

    /**
     * @link https://developers.cloudflare.com/api/operations/user-api-tokens-verify-token
     * @throws Exception
     */
    public function verifyToken()
    {
        return $this->call("GET", "client/v4/user/tokens/verify");
    }

    /**
     * @link https://developers.cloudflare.com/api/operations/zones-get
     * @throws Exception
     */
    public function getZoneByName($zoneName)
    {
        return $this->call(
            "GET",
            "client/v4/zones?name=" . rawurlencode($zoneName) . "&status=active"
        );
    }

    /**
     * @link https://developers.cloudflare.com/api/operations/dns-records-for-a-zone-list-dns-records
     * @throws Exception
     */
    public function getDnsRecords($zoneId, $type, $name)
    {
        return $this->call(
            "GET",
            "client/v4/zones/$zoneId/dns_records?type=" . rawurlencode($type) . "&name=" . rawurlencode($name)
        );
    }

    /**
     * @link https://developers.cloudflare.com/api/operations/dns-records-for-a-zone-patch-dns-record
     * @throws Exception
     */
    public function updateDnsRecord($zoneId, $recordId, $body)
    {
        return $this->call("PATCH", "client/v4/zones/$zoneId/dns_records/$recordId", $body);
    }
}

class Ipify
{
    const API_URL = 'https://api6.ipify.org';
    /**
     * Return if external IPv6 address is available
     * @link https://www.ipify.org
     * @throws Exception
     */
    public function tryGetIpv6()
    {
        $options = [
            CURLOPT_URL => self::API_URL . "/?format=json",
            CURLOPT_HTTPHEADER => ["Content-Type: application/json"],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_VERBOSE => false,
            CURLOPT_HTTPGET => true,
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ];

        $req = curl_init();
        try {
            curl_setopt_array($req, $options);
            $res = curl_exec($req);

            if (curl_errno($req)) {
                throw new Exception('Curl error: ' . curl_error($req));
            }
        } finally {
            if (is_resource($req)) {
                curl_close($req);
            }
        }

        $json = json_decode($res, true);

        if (!is_array($json) || empty($json['ip'])) {
            throw new Exception('API call failed: ' . json_encode($json));
        }

        return $json['ip'];
    }
}

class DnsRecordEntity
{
    public $id;
    public $type;
    public $hostname;
    public $ip;
    public $zoneId;
    public $ttl;
    public $proxied;
    public $currentIp;

    public function __construct($id, $type, $hostname, $ip, $zoneId, $ttl, $proxied)
    {
        $this->id = $id;
        $this->type = $type;
        $this->hostname = $hostname;
        $this->ip = $ip;
        $this->zoneId = $zoneId;
        $this->ttl = $ttl;
        $this->proxied = $proxied;
    }

    public function toArray()
    {
        return [
            'type' => $this->type,
            'name' => $this->hostname,
            'content' => $this->ip,
            'ttl' => $this->ttl,
            'proxied' => $this->proxied,
        ];
    }
}

/**
 * DDNS auto update agent for Synology DSM
 * Supports multidomains and subdomains
 */
class SynologyCloudflareDDNSAgent
{
    private $ipv4, $ipv6, $dnsRecordList = [];
    private $zoneCache = [];
    private $cloudflareAPI;
    private $ipify;
    private $debug = false;

    public function __construct($apiKey, $hostname, $ipv4, $cloudflareAPI = null, $ipify = null, $debug = null)
    {
        $this->cloudflareAPI = $cloudflareAPI ?: new CloudflareAPI($apiKey);
        $this->ipify = $ipify ?: new Ipify();
        $this->ipv4 = $ipv4;
        $this->debug = $this->resolveDebugMode($debug);

        $this->debugLog('Starting DDNS update (IPv4: ' . $this->ipv4 . ')');

        try {
            $this->ipv6 = $this->ipify->tryGetIpv6();
            $this->debugLog('Detected external IPv6: ' . $this->ipv6);
        } catch (Exception $e) {
            // IPv6 not available
            $this->debugLog('IPv6 unavailable (skipping AAAA updates): ' . $e->getMessage());
        }

        try {
            if (!$this->isCFTokenValid()) {
                $this->debugLog('Exiting with Synology output: ' . SynologyOutput::AUTH_FAILED);
                $this->exitWithSynologyMsg(SynologyOutput::AUTH_FAILED);
            }
            $this->debugLog('Cloudflare User API token verified.');
        } catch (Exception $e) {
            $this->debugLog('Unexpected error during token verification: ' . $e->getMessage());
            $this->exitWithSynologyMsg();
        }

        $hostnameList = $this->extractHostnames($hostname);
        if (empty($hostnameList)) {
            $this->debugLog('No valid hostnames parsed from input; exiting with: ' . SynologyOutput::HOSTNAME_INCORRECT);
            $this->exitWithSynologyMsg(SynologyOutput::HOSTNAME_INCORRECT);
        }
        $this->debugLog('Parsed hostnames: ' . implode(', ', $hostnameList));

        $this->matchHostnameWithZone($hostnameList);
    }

    /**
     * Resolves whether opt-in stderr debug logging is enabled.
     *
     * @param bool|null $debug
     * @return bool
     */
    private function resolveDebugMode($debug)
    {
        if ($debug !== null) {
            return (bool) $debug;
        }

        $envDebug = getenv('CF_DDNS_DEBUG');
        if ($envDebug === false) {
            return false;
        }

        return in_array(strtolower(trim($envDebug)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Writes diagnostic output to stderr when debug mode is enabled.
     * Never writes to stdout so Synology DDNS response parsing is unaffected.
     *
     * @param string $message
     */
    protected function debugLog($message)
    {
        if (!$this->debug) {
            return;
        }

        if (defined('STDERR')) {
            fwrite(STDERR, '[CF-DDNS] ' . $message . "\n");
        }
    }

    /**
     * Sets DNS A Records for each host in the DNS record list.
     *
     * Iterates over the dnsRecordList, retrieves existing DNS records
     * from the Cloudflare API, and updates the records' IDs, TTL, and proxied status.
     *
     * If the dnsRecordList is empty, it exits with a NO_HOSTNAME message.
     * If an API call fails, it exits with a DDNS_FAILED message.
     */
    public function setDnsRecords()
    {
        if (empty($this->dnsRecordList)) {
            $this->debugLog('No matched zones/records to query; exiting with: ' . SynologyOutput::NO_HOSTNAME);
            $this->exitWithSynologyMsg(SynologyOutput::NO_HOSTNAME);
        }

        try {
            foreach ($this->dnsRecordList as $key => $dnsRecord) {
                $json = $this->cloudflareAPI->getDnsRecords($dnsRecord->zoneId, $dnsRecord->type, $dnsRecord->hostname);
                if (isset($json['result']['0'])) {
                    // If the DNS record exists, update its ID, TTL, proxied status, and current IP
                    $this->dnsRecordList[$key]->id = $json['result']['0']['id'];
                    $this->dnsRecordList[$key]->ttl = $json['result']['0']['ttl'];
                    $this->dnsRecordList[$key]->proxied = $json['result']['0']['proxied'];
                    $this->dnsRecordList[$key]->currentIp = $json['result']['0']['content'];
                    $this->debugLog(
                        'Found ' . $dnsRecord->type . ' record for ' . $dnsRecord->hostname
                        . ' (current IP: ' . $this->dnsRecordList[$key]->currentIp . ')'
                    );
                } else {
                    // If the DNS record does not exist, remove it from the list
                    $this->debugLog(
                        'No existing ' . $dnsRecord->type . ' record in Cloudflare for ' . $dnsRecord->hostname . ' (skipping)'
                    );
                    unset($this->dnsRecordList[$key]);
                }
            }
        } catch (Exception $e) {
            $this->debugLog('Failed to fetch DNS records: ' . $e->getMessage());
            $this->exitWithSynologyMsg(SynologyOutput::DDNS_FAILED);
        }
    }

    /**
     * Updates Cloudflare DNS records
     *
     * Verifies each DNS record in the list, attempts to update it via the Cloudflare API,
     * and outputs 'SUCCESS' if all updates are completed without errors.
     * If the DNS record list is empty, it exits with a 'NO_HOSTNAME' message.
     * If an API call fails, it exits with a 'BAD_HTTP_REQUEST' message.
     */
    public function updateDnsRecords()
    {
        if (empty($this->dnsRecordList)) {
            $this->debugLog('No existing Cloudflare DNS records matched; exiting with: ' . SynologyOutput::NO_HOSTNAME);
            $this->exitWithSynologyMsg(SynologyOutput::NO_HOSTNAME);
        }
        foreach ($this->dnsRecordList as $dnsRecord) {
            // Skip update if the IP address hasn't changed
            if ($dnsRecord->ip === $dnsRecord->currentIp) {
                $this->debugLog(
                    'Skipping ' . $dnsRecord->type . ' record for ' . $dnsRecord->hostname
                    . ' (IP unchanged: ' . $dnsRecord->ip . ')'
                );
                continue;
            }

            try {
                $this->debugLog(
                    'Updating ' . $dnsRecord->type . ' record for ' . $dnsRecord->hostname
                    . ' (' . $dnsRecord->currentIp . ' -> ' . $dnsRecord->ip . ')'
                );
                $this->cloudflareAPI->updateDnsRecord($dnsRecord->zoneId, $dnsRecord->id, $dnsRecord->toArray());
            } catch (Exception $e) {
                $this->debugLog(
                    'Failed to update ' . $dnsRecord->type . ' record for ' . $dnsRecord->hostname
                    . ': ' . $e->getMessage()
                );
                $this->exitWithSynologyMsg(SynologyOutput::BAD_HTTP_REQUEST);
            }
        }

        $this->debugLog('Completed successfully (stdout: ' . SynologyOutput::SUCCESS . ')');
        echo SynologyOutput::SUCCESS;
    }

    /**
     * Matches hostnames with their corresponding Cloudflare zone.
     *
     * This method fetches the list of zones from the Cloudflare API,
     * iterates over each hostname provided, and stores corresponding DNS records
     * in the dnsRecordList property if a match is found.
     *
     * @param array $hostnameList List of hostnames to be matched with zones.
     * @throws Exception If an error occurs during the API call,
     * it outputs an appropriate Synology message and exits the script.
     */
    private function matchHostnameWithZone($hostnameList = [])
    {
        try {
            foreach ($hostnameList as $hostname) {
                $zoneId = $this->findZoneIdByHostname($hostname);

                if (!$zoneId) {
                    $this->debugLog('No active Cloudflare zone found for hostname: ' . $hostname);
                    continue;
                }

                $this->debugLog('Matched hostname ' . $hostname . ' to zone ID ' . $zoneId);

                $this->dnsRecordList[] = new DnsRecordEntity(
                    '',
                    'A',
                    $hostname,
                    $this->ipv4,
                    $zoneId,
                    '',
                    ''
                );

                if (isset($this->ipv6)) {
                    $this->dnsRecordList[] = new DnsRecordEntity(
                        '',
                        'AAAA',
                        $hostname,
                        $this->ipv6,
                        $zoneId,
                        '',
                        ''
                    );
                }
            }

            if (empty($this->dnsRecordList)) {
                $this->debugLog('No hostnames matched an active Cloudflare zone; exiting with: ' . SynologyOutput::NO_HOSTNAME);
                $this->exitWithSynologyMsg(SynologyOutput::NO_HOSTNAME);
            }
        } catch (Exception $e) {
            $this->debugLog('Zone lookup failed: ' . $e->getMessage());
            $this->exitWithSynologyMsg(SynologyOutput::NO_HOSTNAME);
        }
    }

    /**
     * Resolves the active Cloudflare zone ID for a given hostname,
     * walking up parent domain labels and caching lookups per run.
     *
     * @param string $hostname
     * @return string|null
     */
    private function findZoneIdByHostname($hostname)
    {
        $hostname = strtolower(rtrim(trim($hostname), '.'));
        if (strpos($hostname, '*.') === 0) {
            $hostname = substr($hostname, 2);
        }

        $labels = explode('.', $hostname);
        $count = count($labels);

        for ($i = 0; $i <= $count - 2; $i++) {
            $candidateZone = implode('.', array_slice($labels, $i));

            if (array_key_exists($candidateZone, $this->zoneCache)) {
                if ($this->zoneCache[$candidateZone] !== null) {
                    return $this->zoneCache[$candidateZone];
                }
                continue;
            }

            $zone = $this->cloudflareAPI->getZoneByName($candidateZone);
            if (!empty($zone['result']) && !empty($zone['result'][0]['id'])) {
                $this->zoneCache[$candidateZone] = $zone['result'][0]['id'];
                return $this->zoneCache[$candidateZone];
            }

            $this->zoneCache[$candidateZone] = null;
        }

        return null;
    }

    /**
     * Extracts valid hostnames from a given string of hostnames separated by pipes (|).
     *
     * @param string $hostnames A string of hostnames separated by pipes (|).
     * @return array An array of validated and parsed hostnames.
     */
    private function extractHostnames($hostnames)
    {
        $arHost = preg_split('/\|/', $hostnames, -1, PREG_SPLIT_NO_EMPTY);
        $hostList = [];
        foreach ($arHost as $value) {
            if ($this->isValidHostname($value)) {
                $hostList[] = $value;
            }
        }
        return $hostList;
    }

    /**
     * Validates whether a given value is a fully-qualified domain name (FQDN) or wildcard hostname.
     *
     * Uses a regular expression pattern to check for valid FQDN structure.
     * Supports an optional leading wildcard (`*.`), alphanumeric or hyphenated labels
     * (not starting or ending with a hyphen), and a TLD of 1-63 non-numeric-only characters.
     *
     * @param string $value The input string to be validated as an FQDN.
     * @return bool Returns true if the input string is a valid FQDN, false otherwise.
     */
    private function isValidHostname($value)
    {
        $domainPattern = "/^(?!-)(?:\*\.)?(?:(?:[a-zA-Z\d][a-zA-Z\d\-]{0,61})?[a-zA-Z\d]\.){1,126}(?!\d+)[a-zA-Z\d]{1,63}$/";
        return preg_match($domainPattern, $value) === 1;
    }

    /**
     * Checks CF API Token is valid
     *
     * This function verifies if the Cloudflare API token is valid by calling the verifyToken
     * method of the CloudflareAPI class. If the token is valid, it returns true.
     * If an exception occurs during the verification process, the function catches the exception
     * and returns false, indicating that the token is not valid or an error has occurred.
     *
     * @return bool Returns true if the Cloudflare API token is valid, otherwise false.
     */
    private function isCFTokenValid()
    {
        try {
            $res = $this->cloudflareAPI->verifyToken();
            if (empty($res['success'])) {
                $this->debugLog('Token verification returned unsuccessful response.');
                return false;
            }
            return true;
        } catch (Exception $e) {
            $this->debugLog('Token verification failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Outputs a message and exits the script.
     *
     * This function is used to print a specified message and then terminate
     * the execution of the script. It is primarily used for handling
     * and responding to various error conditions during the DNS update process.
     *
     * @param string $msg The message to be output before exiting.
     * If no message is specified, an empty string is printed.
     */
    protected function exitWithSynologyMsg($msg = '')
    {
        echo $msg;
        exit();
    }
}
?>
