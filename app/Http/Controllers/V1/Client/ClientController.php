<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\ClashNyanpasu;
use App\Protocols\ClashVerge;
use App\Protocols\General;
use App\Protocols\Singbox\Singbox;
use App\Protocols\Singbox\SingboxOld;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    public function subscribe(Request $request)
    {
        $flag = $request->input('flag')
            ?? ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $flag = strtolower($flag);
        $user = $request->user;
        // account not expired and is not banned.
        $userService = new UserService();
        if ($userService->isAvailable($user)) {
            $serverService = new ServerService();
            $servers = $serverService->getAvailableServers($user);
            $servers = $this->extractServers($servers);
            $protocol = null;
            if ($flag) {
                if (!strpos($flag, 'sing')) {
                    $this->setSubscribeInfoToServers($servers, $user);
                    foreach (array_reverse(glob(app_path('Protocols') . '/*.php')) as $file) {
                        $file = 'App\\Protocols\\' . basename($file, '.php');
                        if (strpos($flag, get_class_vars($file)['flag']) !== false) {
                            $protocol = $file;
                            break;
                        }
                    }
                }
                if ($protocol === null && strpos($flag, 'sing') !== false) {
                    $version = null;
                    if (preg_match('/sing-box\s+([0-9.]+)/i', $flag, $matches)) {
                        $version = $matches[1];
                    }
                    if (!is_null($version) && $version >= '1.12.0') {
                        $protocol = Singbox::class;
                    } else {
                        $protocol = SingboxOld::class;
                    }
                }
            }

            $allowInsecureWithoutPin = in_array($protocol, [
                Clash::class, ClashMeta::class, ClashNyanpasu::class, ClashVerge::class,
                Singbox::class, SingboxOld::class,
            ], true);
            foreach ($servers as $key => $server) {
                $type = $server['type'] === 'v2node' ? $server['protocol'] : $server['type'];
                if ($type === 'shadowsocks' || (int)($server['tls'] ?? 1) !== 1) {
                    continue;
                }

                $tlsSettings = $server['tls_settings'] ?? $server['tlsSettings'] ?? [];
                $pcs = $tlsSettings['pinned_peer_cert_sha256'] ?? '';
                $hasPin = is_string($pcs) && trim($pcs) !== '';
                $remoteTls = $server['type'] === 'v2node' && ($tlsSettings['cert_mode'] ?? null) === 'remote';
                if (!$hasPin && !($allowInsecureWithoutPin && $remoteTls)) {
                    continue;
                }

                $fingerprint = Helper::getTlsCertificateFingerprint($server);
                if ($fingerprint !== null) {
                    $tlsSettings['pinned_peer_cert_sha256'] = $fingerprint;
                }
                // Keep self-signed nodes usable on clients without certificate pinning.
                $tlsSettings['allow_insecure'] = 1;
                if ($type === 'vmess') {
                    $tlsSettings['allowInsecure'] = 1;
                }
                $servers[$key]['tls_settings'] = $tlsSettings;
                foreach (['allow_insecure', 'insecure'] as $flagName) {
                    if (array_key_exists($flagName, $server)) {
                        $servers[$key][$flagName] = 1;
                    }
                }
            }

            $protocol = $protocol ?? General::class;
            return (new $protocol($user, $servers))->handle();
        }
    }

    private function extractServers($servers)
    {
        $map = $this->createHostMap($servers);
        $expanded = [];
        foreach ($servers as $server) {
            try {
                $resolved = $this->findHostMap($map[$server['type']] ?? [], $server['host']);
            } catch (\UnexpectedValueException $exception) {
                \Log::warning('跳过无效节点地址引用', [
                    'type' => $server['type'], 'id' => $server['id'],
                    'reason' => $exception->getMessage(),
                ]);
                continue;
            }
            $server = $this->fillWebSocketServerName($server);
            $hosts = array_values(array_filter(array_map('trim', explode(',', $resolved)), 'strlen'));
            foreach ($hosts as $host) {
                $copy = $server;
                if (preg_match('/^\\[([^\\]]+)\\](?::([0-9]+))?$/', $host, $parts)) {
                    $copy['host'] = $parts[1];
                    if (isset($parts[2])) $copy['port'] = (int) $parts[2];
                } elseif (substr_count($host, ':') === 1 && preg_match('/^([^:]+):([0-9]+)$/', $host, $parts)) {
                    $copy['host'] = $parts[1];
                    $copy['port'] = (int) $parts[2];
                } else {
                    $copy['host'] = $host;
                }
                if (count($hosts) > 1) $copy['name'] .= ' - ' . $host;
                $expanded[] = $copy;
                if (config('app.subscribe_ws_http', false)
                    && ($copy['network'] ?? '') === 'ws'
                    && (int) ($copy['tls'] ?? 0) === 1
                    && (int) $copy['port'] === 443) {
                    $http = $copy;
                    $http['name'] .= ' - HTTP';
                    $http['port'] = 80;
                    $http['tls'] = 0;
                    $http['flow'] = '';
                    $expanded[] = $http;
                }
            }
        }
        return $expanded;
    }

    private function fillWebSocketServerName(array $server)
    {
        if (($server['network'] ?? '') !== 'ws' || (int) ($server['tls'] ?? 0) !== 1) {
            return $server;
        }
        $type = $server['type'] ?? '';
        if (!in_array($type, ['vmess', 'vless'], true)) return $server;

        $vmess = $type === 'vmess';
        $tlsKey = $vmess ? 'tlsSettings' : 'tls_settings';
        $netKey = $vmess ? 'networkSettings' : 'network_settings';
        $nameKey = $vmess ? 'serverName' : 'server_name';
        $tls = $server[$tlsKey] ?? [];
        if (!empty($tls[$nameKey])) return $server;

        $otherNameKey = $vmess ? 'server_name' : 'serverName';
        $host = $tls[$otherNameKey] ?? $server[$netKey]['headers']['Host'] ?? $server[$netKey]['headers']['host'] ?? null;
        if (!is_string($host) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || filter_var($host, FILTER_VALIDATE_IP)) {
            return $server;
        }
        $server[$tlsKey][$nameKey] = $host;
        return $server;
    }

    private function createHostMap($servers)
    {
        $map = [];
        foreach ($servers as $server) {
            $map[$server['type']][$server['id']] = $server['host'];
        }
        return $map;
    }

    private function findHostMap($map, $pattern)
    {
        $visited = [];
        $pattern = trim($pattern);
        while (isset($pattern[0]) && $pattern[0] === '=') {
            $key = substr($pattern, 1);
            if (!ctype_digit($key) || !isset($map[$key]) || isset($visited[$key])) {
                throw new \UnexpectedValueException('地址引用缺失或成环');
            }
            $visited[$key] = true;
            $pattern = trim($map[$key]);
        }
        return $pattern;
    }

    private function setSubscribeInfoToServers(&$servers, $user)
    {
        if (!isset($servers[0])) return;
        if (!(int)config('v2board.show_info_to_server_enable', 0)) return;
        $useTraffic = $user['u'] + $user['d'];
        $totalTraffic = $user['transfer_enable'];
        $remainingTraffic = Helper::trafficConvert($totalTraffic - $useTraffic);
        $expiredDate = $user['expired_at'] ? date('Y-m-d', $user['expired_at']) : '长期有效';
        $userService = new UserService();
        $resetDay = $userService->getResetDay($user);
        array_unshift($servers, array_merge($servers[0], [
            'name' => "套餐到期：{$expiredDate}",
        ]));
        if ($resetDay) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "距离下次重置剩余：{$resetDay} 天",
            ]));
        }
        array_unshift($servers, array_merge($servers[0], [
            'name' => "剩余流量：{$remainingTraffic}",
        ]));
    }
}
