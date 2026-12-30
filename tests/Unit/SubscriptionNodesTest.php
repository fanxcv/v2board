<?php

namespace Tests\Unit;

use App\Http\Controllers\V1\Client\ClientController;
use App\Services\ServerService;
use Illuminate\Container\Container;
use Illuminate\Config\Repository;
use PHPUnit\Framework\TestCase;

class SubscriptionNodesTest extends TestCase
{
    public function testAliasesRemainProtocolScopedAndHttpKeepsTheSameNode()
    {
        $container = new Container();
        $container->instance('config', new Repository(['app' => ['subscribe_ws_http' => true]]));
        Container::setInstance($container);
        $base = ['port' => 443, 'tls' => 1, 'network' => 'ws'];
        $servers = [
            array_merge($base, ['type' => 'vmess', 'id' => 1, 'name' => 'VM', 'host' => 'vm.example']),
            array_merge($base, ['type' => 'vless', 'id' => 1, 'name' => 'VL', 'host' => '[2001:db8::1]:443']),
            array_merge($base, ['type' => 'vmess', 'id' => 2, 'name' => 'CF VM', 'host' => '=1']),
            array_merge($base, ['type' => 'vless', 'id' => 2, 'name' => 'CF VL', 'host' => '=1']),
        ];
        $method = new \ReflectionMethod(ClientController::class, 'extractServers');
        $method->setAccessible(true);
        $expanded = $method->invoke(new ClientController(), $servers);
        $aliases = array_values(array_filter($expanded, function ($node) {
            return strpos($node['name'], 'CF ') === 0;
        }));
        $this->assertSame([
            ['vmess', 2, 'vm.example', 443, 1],
            ['vmess', 2, 'vm.example', 80, 0],
            ['vless', 2, '2001:db8::1', 443, 1],
            ['vless', 2, '2001:db8::1', 80, 0],
        ], array_map(function ($node) {
            return [$node['type'], $node['id'], $node['host'], $node['port'], $node['tls']];
        }, $aliases));
    }

    public function testVlessWebSocketUsesItsHostAsSniOnlyWhenMissing()
    {
        $method = new \ReflectionMethod(ClientController::class, 'fillWebSocketServerName');
        $method->setAccessible(true);
        $controller = new ClientController();
        $node = ['type' => 'vless', 'network' => 'ws', 'tls' => 1,
            'network_settings' => ['headers' => ['Host' => 'edge.example.test']]];
        $explicit = $node + ['tls_settings' => ['server_name' => 'custom.example.test']];
        $this->assertSame(['edge.example.test', 'custom.example.test'], [
            $method->invoke($controller, $node)['tls_settings']['server_name'],
            $method->invoke($controller, $explicit)['tls_settings']['server_name'],
        ]);
    }

    public function testBackendIncludesVisibleChildGroupsWithoutChangingSubscriptionGroups()
    {
        $server = new class {
            public $id = 1;
            public $group_id = ['1'];
            public function newQuery() { return $this; }
            public function where($column, $id) { return $this; }
            public function get($columns) {
                return [(object) ['group_id' => ['1', '2', '3']]];
            }
        };
        $service = new class extends ServerService {
            public function getAvailableUsers($groupId) { return $groupId; }
        };
        $this->assertSame([[1, 2, 3], ['1']], [
            $service->getAvailableUsersForServer($server), $server->group_id,
        ]);
    }
}
