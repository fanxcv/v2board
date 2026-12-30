<?php

namespace Tests\Unit;

use App\Console\Commands\NodesMaintain;
use PHPUnit\Framework\TestCase;

class NodesMaintainPlanTest extends TestCase
{
    public function testRetiredStatisticsDoNotBecomeAnotherMachinesTraffic()
    {
        $command = new NodesMaintain();
        $method = new \ReflectionMethod(NodesMaintain::class, 'transformReferenceRows');
        $method->setAccessible(true);
        $result = $method->invoke($command,
            ['table' => 'v2_server_log', 'column' => 'server_id', 'typed' => true, 'type_column' => 'method'],
            ['vmess' => [7 => null, 8 => 7], 'vless' => [7 => null, 8 => 7]],
            [7, 8, 1000000007],
            [['server_id' => 7, 'method' => 'vmess'], ['server_id' => 8, 'method' => 'vless']]
        );
        $this->assertSame([[1000000007, 7], 1, 0], [
            array_column($result['rows'], 'server_id'),
            $result['summary']['archived'], $result['summary']['deleted'],
        ]);
    }

    public function testDatabaseFailureDoesNotPrintItsBindings()
    {
        $command = new NodesMaintain();
        $method = new \ReflectionMethod(NodesMaintain::class, 'safeErrorMessage');
        $method->setAccessible(true);
        $failure = new \Illuminate\Database\QueryException('insert fixture', ['fixture-sensitive'], new \RuntimeException('fixture-sensitive'));
        $this->assertStringNotContainsString('fixture-sensitive', $method->invoke($command, $failure));
    }

    public function testPreservesExistingMultiAddressHostsLongerThanOneDomain()
    {
        $host = implode(',', array_fill(0, 30, '198.51.100.123'));
        $plan = NodesMaintain::normalizePlanPayload(['nodes' => [
            ['type' => 'vmess', 'old_id' => 41, 'new_id' => 11, 'overrides' => ['host' => $host]],
        ]], $this->columns());
        $this->assertSame($host, $plan[0]['overrides']['host']);
    }

    private function columns()
    {
        return [
            'vmess' => [
                'id', 'group_id', 'name', 'parent_id', 'host', 'port', 'server_port',
                'tls', 'network', 'networkSettings', 'tlsSettings', 'show', 'sort',
                'created_at', 'updated_at',
            ],
            'vless' => [
                'id', 'group_id', 'name', 'parent_id', 'host', 'port', 'server_port',
                'tls', 'network', 'network_settings', 'tls_settings', 'show', 'sort',
                'created_at', 'updated_at',
            ],
        ];
    }

    public function testNormalizesRenameDeleteAndSettingsAlias()
    {
        $plan = NodesMaintain::normalizePlanPayload([
            'nodes' => [
                [
                    'type' => 'vmess',
                    'old_id' => 100,
                    'new_id' => 8,
                    'overrides' => [
                        'name' => 'TY',
                        'group_id' => [1],
                        'networkSettings' => ['headers' => ['Host' => 'ty.example.com']],
                        'tlsSettings' => ['serverName' => 'ty.example.com'],
                    ],
                ],
                [
                    'type' => 'vmess',
                    'old_id' => 7,
                    'new_id' => null,
                ],
                [
                    'type' => 'vless',
                    'old_id' => 104,
                    'new_id' => 8,
                    'overrides' => [
                        'group_id' => ['1'],
                        'networkSettings' => ['path' => '/vws?ed=2560'],
                    ],
                ],
            ],
        ], $this->columns());

        $this->assertCount(3, $plan);
        $this->assertSame('rename', $plan[0]['action']);
        $this->assertSame(8, $plan[0]['new_id']);
        $this->assertArrayHasKey('networkSettings', $plan[0]['overrides']);
        $this->assertArrayHasKey('tlsSettings', $plan[0]['overrides']);
        $this->assertSame([1], $plan[0]['overrides']['group_id']);
        $this->assertSame('delete', $plan[1]['action']);
        $this->assertNull($plan[1]['new_id']);
        $this->assertSame('vless', $plan[2]['type']);
        $this->assertArrayHasKey('network_settings', $plan[2]['overrides']);
        $this->assertArrayNotHasKey('networkSettings', $plan[2]['overrides']);
    }

    public function testRejectsUnknownFieldsAndDuplicateNewIds()
    {
        $this->expectException(\RuntimeException::class);
        NodesMaintain::normalizePlanPayload([
            'nodes' => [[
                'type' => 'vmess',
                'old_id' => 1,
                'new_id' => 2,
                'overrides' => ['uuid' => 'must-not-be-accepted'],
            ]],
        ], $this->columns());
    }

    public function testRejectsDuplicateNewId()
    {
        $this->expectException(\RuntimeException::class);
        NodesMaintain::normalizePlanPayload([
            'nodes' => [
                ['type' => 'vmess', 'old_id' => 1, 'new_id' => 7],
                ['type' => 'vmess', 'old_id' => 2, 'new_id' => 7],
            ],
        ], $this->columns());
    }

    public function testNormalizesNewFromCopy()
    {
        $plan = NodesMaintain::normalizePlanPayload([
            'nodes' => [[
                'type' => 'vmess',
                'old_id' => null,
                'new_id' => 11,
                'new_from' => 1,
                'overrides' => ['port' => 80, 'host' => '=1', 'tls' => 0],
            ]],
        ], $this->columns());
        $this->assertSame('create', $plan[0]['action']);
        $this->assertSame(1, $plan[0]['new_from']);
        $this->assertSame('80', $plan[0]['overrides']['port']);
    }
}
