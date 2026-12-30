<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UpgradeSchema extends Command
{
    protected $signature = 'v2board:upgrade-schema {--apply} {--backup-confirmed}';
    protected $description = '严格求差并应用本次上游新增 schema；默认只读，不重放历史 update.sql';

    public function handle()
    {
        try {
            if ($this->option('apply') && !$this->option('backup-confirmed')) {
                throw new \RuntimeException('apply 需要先完成加密快照并指定 --backup-confirmed');
            }
            $steps = [];
            if (!$this->hasIndex('v2_user', ['token'], true)) {
                $duplicates = DB::select('SELECT COUNT(*) AS n FROM (SELECT token FROM v2_user WHERE token IS NOT NULL GROUP BY token HAVING COUNT(*) > 1) AS duplicate_tokens')[0]->n;
                if ($duplicates) throw new \RuntimeException('token 存在重复值，拒绝自动变更唯一索引');
                $steps['user_token_unique'] = 'ALTER TABLE v2_user ADD UNIQUE token (token)';
            }
            if (!$this->hasIndex('v2_order', ['user_id'])) {
                $steps['order_user_index'] = 'ALTER TABLE v2_order ADD INDEX idx_user (user_id)';
            }
            if (!$this->hasIndex('v2_order', ['user_id', 'status'])) {
                $steps['order_user_status_index'] = 'ALTER TABLE v2_order ADD INDEX idx_user_status (user_id, status)';
            }
            if (!Schema::hasColumn('v2_server_vless', 'encryption')) {
                $steps['vless_encryption'] = 'ALTER TABLE v2_server_vless ADD encryption varchar(64) NULL AFTER network_settings';
            }
            if (!Schema::hasColumn('v2_server_vless', 'encryption_settings')) {
                $steps['vless_encryption_settings'] = 'ALTER TABLE v2_server_vless ADD encryption_settings text NULL AFTER encryption';
            }
            if (!Schema::hasTable('v2_server_v2node')) {
                $steps['v2node_table'] = <<<'SQL'
CREATE TABLE `v2_server_v2node` (
                                    `id` int(11) NOT NULL AUTO_INCREMENT,
                                    `group_id` varchar(255) NOT NULL,
                                    `route_id` varchar(255) DEFAULT NULL,
                                    `name` varchar(255) NOT NULL,
                                    `parent_id` int(11) DEFAULT NULL,
                                    `host` varchar(255) NOT NULL,
                                    `listen_ip` varchar(255) NOT NULL DEFAULT '0.0.0.0',
                                    `port` varchar(11) NOT NULL,
                                    `server_port` int(11) NOT NULL,
                                    `tags` varchar(255) DEFAULT NULL,
                                    `rate` varchar(11) NOT NULL,
                                    `show` tinyint(1) NOT NULL DEFAULT '0',
                                    `sort` int(11) DEFAULT NULL,
                                    `protocol` varchar(24) NOT NULL COMMENT '协议类型',
                                    `tls` tinyint(1) NOT NULL COMMENT 'tls类型',
                                    `tls_settings` text COMMENT 'tls配置',
                                    `flow` varchar(64) DEFAULT NULL COMMENT 'vless流控',
                                    `network` varchar(11) NOT NULL COMMENT '传输类型',
                                    `network_settings` text COMMENT '传输配置',
                                    `encryption` varchar(64) DEFAULT NULL COMMENT 'vless加密',
                                    `encryption_settings` text COMMENT 'vless加密配置',
                                    `disable_sni` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'tuic禁用sni',
                                    `udp_relay_mode` varchar(64) DEFAULT NULL COMMENT 'tuic udp中继模式',
                                    `zero_rtt_handshake` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'tuic 0rtt握手',
                                    `congestion_control` varchar(64) DEFAULT NULL COMMENT 'tuic拥塞控制',
                                    `cipher` varchar(64) DEFAULT NULL COMMENT 'shadowsocks加密方式',
                                    `up_mbps` int(11) NOT NULL COMMENT 'hysteria上行带宽',
                                    `down_mbps` int(11) NOT NULL COMMENT 'hysteria下行带宽',
                                    `obfs` varchar(64) DEFAULT NULL COMMENT 'hysteria1混淆密码/hysteria2混淆类型',
                                    `obfs_password` varchar(255) DEFAULT NULL COMMENT 'hysteria2混淆密码',
                                    `padding_scheme` text COMMENT 'anytls填充配置',
                                    `created_at` int(11) NOT NULL,
                                    `updated_at` int(11) NOT NULL,
                                    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;
            }
            if (!Schema::hasTable('v2_server_v2node') || !Schema::hasColumn('v2_server_v2node', 'trusted_x_forwarded_for')) {
                $steps['v2node_trusted_forwarded_for'] = "ALTER TABLE v2_server_v2node ADD trusted_x_forwarded_for varchar(255) NULL AFTER network_settings";
            }
            $routeType = DB::select("SELECT DATA_TYPE AS kind FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?", ['v2_server_route', 'action_value']);
            if (!$routeType) throw new \RuntimeException('v2_server_route.action_value 不存在，拒绝猜测 schema');
            if (!in_array($routeType[0]->kind, ['text', 'mediumtext', 'longtext'], true)) {
                $steps['route_action_text'] = 'ALTER TABLE v2_server_route MODIFY action_value text NULL';
            }
            if ($this->option('apply')) {
                foreach ($steps as $sql) DB::statement($sql);
            }
            $this->line(json_encode(['mode' => $this->option('apply') ? 'applied' : 'dry-run', 'steps' => array_keys($steps)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return 0;
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->error('Schema 操作失败，SQLSTATE=' . $exception->getCode() . '；SQL 与参数已隐去');
            return 1;
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());
            return 1;
        }
    }

    private function hasIndex($table, array $columns, $unique = false)
    {
        $indexes = [];
        foreach (DB::select('SHOW INDEX FROM `' . $table . '`') as $index) {
            $indexes[$index->Key_name]['columns'][(int) $index->Seq_in_index] = $index->Column_name;
            $indexes[$index->Key_name]['unique'] = !(bool) $index->Non_unique;
        }
        foreach ($indexes as $index) {
            ksort($index['columns']);
            $actual = array_values($index['columns']);
            if ($actual === $columns && (!$unique || $index['unique'])) return true;
        }
        return false;
    }
}
