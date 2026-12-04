<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../cloudflare.php';

class ExitException extends Error {}

class TestableSynologyCloudflareDDNSAgent extends SynologyCloudflareDDNSAgent
{
    public $exitMsg = null;

    protected function exitWithSynologyMsg($msg = '')
    {
        $this->exitMsg = $msg;
        throw new ExitException("Exit called with message: $msg");
    }

    public function callPrivateMethod($methodName, $args = [])
    {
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
}
