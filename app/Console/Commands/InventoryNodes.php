<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InventoryNodes extends Command
{
    protected $signature = 'v2board:nodes';
    protected $description = '只读导出节点传输、分组与引用信息（不包含用户或服务端密钥）';

    public function handle()
    {
        $groups = DB::table('v2_server_group')->orderBy('id')->get(['id', 'name']);
        $nodes = [];
        foreach (['vmess', 'vless', 'trojan', 'shadowsocks', 'hysteria', 'tuic', 'anytls', 'v2node'] as $type) {
            $table = 'v2_server_' . $type;
            if (!Schema::hasTable($table)) {
                continue;
            }
            $columns = array_intersect([
                'id', 'name', 'host', 'port', 'server_port', 'parent_id', 'group_id', 'sort', 'show',
                'tls', 'network', 'tlsSettings', 'tls_settings', 'networkSettings', 'network_settings',
            ], Schema::getColumnListing($table));
            foreach (DB::table($table)->orderBy('id')->get($columns) as $row) {
                $node = (array) $row;
                $node['type'] = $type;
                foreach (['group_id', 'tlsSettings', 'tls_settings', 'networkSettings', 'network_settings'] as $key) {
                    if (isset($node[$key]) && is_string($node[$key])) {
                        $node[$key] = json_decode($node[$key], true);
                    }
                }
                foreach (['tlsSettings', 'tls_settings'] as $key) {
                    if (isset($node[$key]) && is_array($node[$key])) {
                        $node[$key] = array_intersect_key($node[$key], array_flip([
                            'serverName', 'server_name', 'allowInsecure', 'allow_insecure', 'fingerprint',
                        ]));
                    }
                }
                foreach (['networkSettings', 'network_settings'] as $key) {
                    if (isset($node[$key]) && is_array($node[$key])) {
                        $settings = $node[$key];
                        $node[$key] = array_intersect_key($settings, array_flip([
                            'path', 'serviceName', 'max-early-data', 'early-data-header-name', 'security',
                        ]));
                        if (isset($settings['headers']['Host'])) {
                            $node[$key]['headers'] = ['Host' => $settings['headers']['Host']];
                        }
                        if (isset($settings['header']['type'])) {
                            $node[$key]['header_type'] = $settings['header']['type'];
                        }
                    }
                }
                $nodes[] = $node;
            }
        }
        $this->line(json_encode(['groups' => $groups, 'nodes' => $nodes], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        return 0;
    }
}
