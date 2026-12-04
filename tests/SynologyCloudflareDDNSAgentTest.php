<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../cloudflare.php';

class ExitException extends Error {}

class TestableSynologyCloudflareDDNSAgent extends SynologyCloudflareDDNSAgent
{
    public $exitMsg = null;
    public $debugMessages = [];

    protected function exitWithSynologyMsg($msg = '')
    {
        $this->exitMsg = $msg;
        throw new ExitException("Exit called with message: $msg");
    }

    protected function debugLog($message)
    {
        if ($this->callPrivateMethod('isDebugEnabled')) {
            $this->debugMessages[] = $message;
        }
    }

    public function callPrivateMethod($methodName, $args = [])
    {
        if ($methodName === 'isDebugEnabled') {
            $reflection = new ReflectionClass(SynologyCloudflareDDNSAgent::class);
            $prop = $reflection->getProperty('debug');
            if (PHP_VERSION_ID < 80100) {
                $prop->setAccessible(true);
            }
            return $prop->getValue($this);
        }

        $reflection = new ReflectionClass($this);
        $method = $reflection->getMethod($methodName);
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return $method->invokeArgs($this, $args);
    }
}

class SynologyCloudflareDDNSAgentTest extends TestCase
{
    private function createZoneMockApi(array $zonesByName)
    {
        $mockApi = $this->createMock(CloudflareAPI::class);
        $mockApi->method('verifyToken')->willReturn(['success' => true]);
        $mockApi->method('getZoneByName')
            ->willReturnCallback(function ($zoneName) use ($zonesByName) {
                if (isset($zonesByName[$zoneName])) {
                    return [
                        'result' => [
                            [
                                'id' => $zonesByName[$zoneName],
                                'name' => $zoneName,
                            ],
                        ],
                    ];
                }

                return ['result' => []];
            });

        return $mockApi;
    }

    private function createNoIpv6Mock()
    {
        $mockIpify = $this->createMock(Ipify::class);
        $mockIpify->method('tryGetIpv6')->willThrowException(new Exception('No IPv6'));
        return $mockIpify;
    }

    public function testIsValidHostname()
    {
        $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
        $mockIpify = $this->createNoIpv6Mock();

        $agent = new TestableSynologyCloudflareDDNSAgent('apikey', 'example.com', '1.2.3.4', $mockApi, $mockIpify);

        $this->assertTrue($agent->callPrivateMethod('isValidHostname', ['example.com']));
        $this->assertTrue($agent->callPrivateMethod('isValidHostname', ['sub.example.com']));
        $this->assertTrue($agent->callPrivateMethod('isValidHostname', ['*.example.com']));
        $this->assertTrue($agent->callPrivateMethod('isValidHostname', ['dev.my.domain.com.au']));
        $this->assertTrue($agent->callPrivateMethod('isValidHostname', ['xn--bcher-kva.example']));
        $this->assertFalse($agent->callPrivateMethod('isValidHostname', ['-example.com']));
        $this->assertFalse($agent->callPrivateMethod('isValidHostname', ['example.com-']));
        $this->assertFalse($agent->callPrivateMethod('isValidHostname', ['1.2.3.4']));
        $this->assertFalse($agent->callPrivateMethod('isValidHostname', ['']));
    }

    public function testExtractHostnames()
    {
        $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
        $mockIpify = $this->createNoIpv6Mock();

        $agent = new TestableSynologyCloudflareDDNSAgent('apikey', 'example.com', '1.2.3.4', $mockApi, $mockIpify);

        $input = "example.com|sub.example.com|*.example.com|invalid-";
        $expected = ['example.com', 'sub.example.com', '*.example.com'];

        $this->assertEquals($expected, $agent->callPrivateMethod('extractHostnames', [$input]));
    }

    public function testConstructorAuthFailure()
    {
        $mockApi = $this->createMock(CloudflareAPI::class);
        $mockIpify = $this->createNoIpv6Mock();

        $mockApi->method('verifyToken')->willReturn(['success' => false]);

        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Exit called with message: " . SynologyOutput::AUTH_FAILED);

        new TestableSynologyCloudflareDDNSAgent('apikey', 'example.com', '1.2.3.4', $mockApi, $mockIpify);
    }

    public function testConstructorInvalidHostnamesExitsWithNotFqdn()
    {
        $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
        $mockIpify = $this->createNoIpv6Mock();

        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Exit called with message: " . SynologyOutput::HOSTNAME_INCORRECT);

        new TestableSynologyCloudflareDDNSAgent('apikey', '-invalid|bad-', '1.2.3.4', $mockApi, $mockIpify);
    }

    public function testConstructorNoMatchingZoneExitsWithNoHost()
    {
        $mockApi = $this->createZoneMockApi([]);
        $mockIpify = $this->createNoIpv6Mock();

        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Exit called with message: " . SynologyOutput::NO_HOSTNAME);

        new TestableSynologyCloudflareDDNSAgent('apikey', 'unknown.example.com', '1.2.3.4', $mockApi, $mockIpify);
    }

    public function testWildcardStripsPrefixBeforeZoneLookup()
    {
        $queriedZones = [];
        $mockApi = $this->createMock(CloudflareAPI::class);
        $mockApi->method('verifyToken')->willReturn(['success' => true]);
        $mockApi->method('getZoneByName')
            ->willReturnCallback(function ($zoneName) use (&$queriedZones) {
                $queriedZones[] = $zoneName;
                if ($zoneName === 'example.com') {
                    return ['result' => [['id' => 'zone-wild', 'name' => 'example.com']]];
                }
                return ['result' => []];
            });

        $mockIpify = $this->createNoIpv6Mock();

        new TestableSynologyCloudflareDDNSAgent('apikey', '*.example.com', '1.2.3.4', $mockApi, $mockIpify);

        $this->assertSame(['example.com'], $queriedZones);
    }

    public function testZoneLookupCachesParentZoneAcrossSubdomains()
    {
        $zoneQueryCounts = [];
        $mockApi = $this->createMock(CloudflareAPI::class);
        $mockApi->method('verifyToken')->willReturn(['success' => true]);
        $mockApi->method('getZoneByName')
            ->willReturnCallback(function ($zoneName) use (&$zoneQueryCounts) {
                $zoneQueryCounts[$zoneName] = ($zoneQueryCounts[$zoneName] ?? 0) + 1;
                if ($zoneName === 'example.com') {
                    return ['result' => [['id' => 'zone-1', 'name' => 'example.com']]];
                }
                return ['result' => []];
            });

        $mockIpify = $this->createNoIpv6Mock();

        new TestableSynologyCloudflareDDNSAgent(
            'apikey',
            'a.example.com|b.example.com',
            '1.2.3.4',
            $mockApi,
            $mockIpify
        );

        $this->assertSame(1, $zoneQueryCounts['example.com']);
    }

    public function testUpdateDnsRecordsUpdatesChangedIpAndSkipsUnchanged()
    {
        $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
        $mockApi->method('getDnsRecords')
            ->willReturnMap([
                ['zone-1', 'A', 'changed.example.com', [
                    'result' => [[
                        'id' => 'rec-1',
                        'ttl' => 120,
                        'proxied' => true,
                        'content' => '9.9.9.9',
                    ]],
                ]],
                ['zone-1', 'A', 'same.example.com', [
                    'result' => [[
                        'id' => 'rec-2',
                        'ttl' => 1,
                        'proxied' => false,
                        'content' => '1.2.3.4',
                    ]],
                ]],
            ]);

        $mockApi->expects($this->once())
            ->method('updateDnsRecord')
            ->with(
                'zone-1',
                'rec-1',
                $this->callback(function ($body) {
                    return $body === [
                        'type' => 'A',
                        'name' => 'changed.example.com',
                        'content' => '1.2.3.4',
                        'ttl' => 120,
                        'proxied' => true,
                    ];
                })
            )
            ->willReturn(['success' => true]);

        $mockIpify = $this->createNoIpv6Mock();

        $agent = new TestableSynologyCloudflareDDNSAgent(
            'apikey',
            'changed.example.com|same.example.com',
            '1.2.3.4',
            $mockApi,
            $mockIpify
        );

        $agent->setDnsRecords();
        $this->expectOutputString(SynologyOutput::SUCCESS);
        $agent->updateDnsRecords();
    }

    public function testDualStackUpdatesBothAAndAAAARecords()
    {
        $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
        $mockApi->method('getDnsRecords')
            ->willReturnMap([
                ['zone-1', 'A', 'example.com', [
                    'result' => [[
                        'id' => 'rec-a',
                        'ttl' => 1,
                        'proxied' => true,
                        'content' => '9.9.9.9',
                    ]],
                ]],
                ['zone-1', 'AAAA', 'example.com', [
                    'result' => [[
                        'id' => 'rec-aaaa',
                        'ttl' => 1,
                        'proxied' => true,
                        'content' => '2001:db8::99',
                    ]],
                ]],
            ]);

        $updatedRecords = [];
        $mockApi->expects($this->exactly(2))
            ->method('updateDnsRecord')
            ->willReturnCallback(function ($zoneId, $recordId, $body) use (&$updatedRecords) {
                $updatedRecords[$recordId] = [$zoneId, $body['type'], $body['content']];
                return ['success' => true];
            });

        $mockIpify = $this->createMock(Ipify::class);
        $mockIpify->method('tryGetIpv6')->willReturn('2001:db8::1');

        $agent = new TestableSynologyCloudflareDDNSAgent('apikey', 'example.com', '1.2.3.4', $mockApi, $mockIpify);
        $agent->setDnsRecords();
        $this->expectOutputString(SynologyOutput::SUCCESS);
        $agent->updateDnsRecords();

        $this->assertSame(['zone-1', 'A', '1.2.3.4'], $updatedRecords['rec-a']);
        $this->assertSame(['zone-1', 'AAAA', '2001:db8::1'], $updatedRecords['rec-aaaa']);
    }

    public function testUpdateDnsRecordsExitsNoHostWhenNoExistingRecordsFound()
    {
        $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
        $mockApi->method('getDnsRecords')->willReturn(['result' => []]);
        $mockIpify = $this->createNoIpv6Mock();

        $agent = new TestableSynologyCloudflareDDNSAgent('apikey', 'example.com', '1.2.3.4', $mockApi, $mockIpify);
        $agent->setDnsRecords();

        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Exit called with message: " . SynologyOutput::NO_HOSTNAME);
        $agent->updateDnsRecords();
    }

    public function testSetDnsRecordsExitsDdnsFailedOnApiError()
    {
        $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
        $mockApi->method('getDnsRecords')->willThrowException(new Exception('Network error'));
        $mockIpify = $this->createNoIpv6Mock();

        $agent = new TestableSynologyCloudflareDDNSAgent('apikey', 'example.com', '1.2.3.4', $mockApi, $mockIpify);

        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Exit called with message: " . SynologyOutput::DDNS_FAILED);
        $agent->setDnsRecords();
    }

    public function testUpdateDnsRecordsExitsBadHttpRequestOnApiError()
    {
        $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
        $mockApi->method('getDnsRecords')->willReturn([
            'result' => [[
                'id' => 'rec-1',
                'ttl' => 1,
                'proxied' => false,
                'content' => '9.9.9.9',
            ]],
        ]);
        $mockApi->method('updateDnsRecord')->willThrowException(new Exception('API call failed'));
        $mockIpify = $this->createNoIpv6Mock();

        $agent = new TestableSynologyCloudflareDDNSAgent('apikey', 'example.com', '1.2.3.4', $mockApi, $mockIpify);
        $agent->setDnsRecords();

        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Exit called with message: " . SynologyOutput::BAD_HTTP_REQUEST);
        $agent->updateDnsRecords();
    }

    public function testDebugModeLogsDiagnosticsWithoutPollutingStdoutOrLeakingToken()
    {
        $secretToken = 'cf-super-secret-token-12345';
        $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
        $mockApi->method('getDnsRecords')->willReturn([
            'result' => [[
                'id' => 'rec-1',
                'ttl' => 1,
                'proxied' => false,
                'content' => '9.9.9.9',
            ]],
        ]);
        $mockApi->method('updateDnsRecord')->willReturn(['success' => true]);
        $mockIpify = $this->createNoIpv6Mock();

        $agent = new TestableSynologyCloudflareDDNSAgent(
            $secretToken,
            'example.com',
            '1.2.3.4',
            $mockApi,
            $mockIpify,
            true
        );
        $agent->setDnsRecords();
        $this->expectOutputString(SynologyOutput::SUCCESS);
        $agent->updateDnsRecords();

        $this->assertNotEmpty($agent->debugMessages);
        $joined = implode("\n", $agent->debugMessages);
        $this->assertStringContainsString('Cloudflare User API token verified.', $joined);
        $this->assertStringContainsString('Updating A record for example.com (9.9.9.9 -> 1.2.3.4)', $joined);
        $this->assertStringNotContainsString($secretToken, $joined);
    }

    public function testDebugModeDisabledByDefaultEmitsNoMessages()
    {
        $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
        $mockIpify = $this->createNoIpv6Mock();

        $agent = new TestableSynologyCloudflareDDNSAgent('apikey', 'example.com', '1.2.3.4', $mockApi, $mockIpify, false);

        $this->assertSame([], $agent->debugMessages);
    }

    public function testDebugModeCanBeEnabledViaEnvVar()
    {
        $prev = getenv('CF_DDNS_DEBUG');
        putenv('CF_DDNS_DEBUG=1');
        try {
            $mockApi = $this->createZoneMockApi(['example.com' => 'zone-1']);
            $mockIpify = $this->createNoIpv6Mock();

            $agent = new TestableSynologyCloudflareDDNSAgent('apikey', 'example.com', '1.2.3.4', $mockApi, $mockIpify);

            $this->assertNotEmpty($agent->debugMessages);
            $this->assertStringContainsString('Parsed hostnames: example.com', implode("\n", $agent->debugMessages));
        } finally {
            if ($prev === false) {
                putenv('CF_DDNS_DEBUG');
            } else {
                putenv('CF_DDNS_DEBUG=' . $prev);
            }
        }
    }

    public function testCloudflareApiFormatApiErrorIncludesErrorCodeAndMessage()
    {
        $api = new CloudflareAPI('secret-token');
        $reflection = new ReflectionClass($api);
        $method = $reflection->getMethod('formatApiError');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $formatted = $method->invoke($api, [
            'success' => false,
            'errors' => [
                ['code' => 1038, 'message' => 'You cannot use this API for domains with a .cf TLD.'],
            ],
        ], 403);

        $this->assertSame(
            'Cloudflare API error (HTTP 403): [1038] You cannot use this API for domains with a .cf TLD.',
            $formatted
        );

        $httpOnly = $method->invoke($api, null, 502);
        $this->assertSame('API call failed (HTTP 502)', $httpOnly);
    }

    public function testCliDebugOutputsBadParamToStdoutAndDetailsToStderr()
    {
        $script = escapeshellarg(__DIR__ . '/../cloudflare.php');
        $cmd = 'CF_DDNS_DEBUG=1 ' . escapeshellarg(PHP_BINARY) . ' -f ' . $script . ' only-one-arg';
        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes);
        $this->assertIsResource($proc);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        $this->assertSame(SynologyOutput::BAD_PARAMS, $stdout);
        $this->assertStringContainsString('[CF-DDNS] Expected 4 arguments', $stderr);
    }
}
