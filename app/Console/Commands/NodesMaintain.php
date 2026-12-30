<?php

namespace App\Console\Commands;

use App\Utils\CacheKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class NodesMaintain extends Command
{
    use \App\Console\Commands\Concerns\NormalizesNodePlan;

    protected $signature = 'v2board:nodes-maintain
        {action=plan : plan(dry-run)|apply|snapshot|restore|schema}
        {--plan= : 受控 JSON plan 文件路径}
        {--sql-audit : 仅导出参数化 SQL，不导出绑定值}
        {--backup-confirmed : apply / restore 必须显式确认已有加密备份}';

    protected $description = 'VMess/VLESS 节点 ID 受控迁移：默认 dry-run，事务快照重写，可管道快照/恢复';

    const SERVER_TABLES = [
        'vmess' => 'v2_server_vmess',
        'vless' => 'v2_server_vless',
    ];

    const TYPE_ALIASES = [
        'vmess' => ['vmess', 'v2ray'],
        'vless' => ['vless'],
    ];

    // 计划字段与可覆盖字段白名单：不收 uuid、私钥、任意 settings。
    const PLAN_FIELDS = ['type', 'old_id', 'new_id', 'overrides', 'new_from'];
    const OVERRIDE_FIELDS = [
        'name', 'host', 'port', 'server_port', 'parent_id', 'group_id', 'tls',
        'network', 'show', 'sort', 'tlsSettings', 'tls_settings',
        'networkSettings', 'network_settings',
    ];
    const TLS_FIELDS = [
        'serverName', 'server_name', 'allowInsecure', 'allow_insecure', 'fingerprint',
        'security', 'alpn', 'disableSystemRoot', 'minVersion', 'maxVersion', 'ech',
    ];
    const NETWORK_FIELDS = [
        'path', 'headers', 'max-early-data', 'early-data-header-name',
        'serviceName', 'security', 'header_type', 'host', 'mode',
    ];

    private $sqlAudit = [];

    public function handle()
    {
        $action = (string) $this->argument('action');
        if ($this->option('sql-audit')) {
            DB::listen(function ($query) {
                $this->sqlAudit[] = $query->sql . ';';
            });
        }
        try {
            if ($action === 'schema') {
                $this->line(json_encode($this->schemaDiagnostic(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
                return 0;
            }
            if ($action === 'snapshot') {
                return $this->runSnapshot();
            }
            if ($action === 'restore') {
                return $this->runRestore();
            }
            if ($action === 'plan' || $action === 'dry-run' || $action === 'apply') {
                return $this->runPlanOrApply($action === 'apply');
            }
            $this->error('未知 action，可用：plan|apply|snapshot|restore|schema');
            return 1;
        } catch (\Throwable $e) {
            // 错误信息只包含表/列/节点 id 等非敏感定位信息。
            $this->error($this->safeErrorMessage($e));
            return 1;
        }
    }

    private function safeErrorMessage(\Throwable $exception)
    {
        if ($exception instanceof \Illuminate\Database\QueryException) {
            return '数据库操作失败（SQLSTATE ' . $exception->getCode() . '），SQL 与绑定参数已隐去';
        }
        return $exception->getMessage();
    }

    private function resetNodeSequences()
    {
        if (!in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) return;
        foreach (self::SERVER_TABLES as $table) {
            $next = (int) DB::table($table)->max('id') + 1;
            DB::statement('ALTER TABLE `' . $table . '` AUTO_INCREMENT = ' . $next);
        }
    }

    private function runPlanOrApply($apply)
    {
        $columns = $this->serverColumns();
        $plan = $this->loadPlan($columns);
        if ($apply && !$this->option('backup-confirmed')) {
            throw new \RuntimeException('apply 需要显式 --backup-confirmed（请先按生产流程完成加密备份）');
        }
        $planMap = $this->planMapping($plan);
        $unionIds = $this->planUnionIds($plan);

        if (!$apply) {
            $rows = [];
            foreach (self::SERVER_TABLES as $type => $table) {
                $rows[$type] = $this->loadServerRows($table, false);
            }
            if ($this->isAlreadyApplied($plan, $planMap, $rows)) {
                $this->line(json_encode(['mode' => 'dry-run', 'already_applied' => true, 'plan' => $this->planSummary($plan)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
                return 0;
            }
            $final = $this->buildFinalRows($plan, $rows);
            $refs = [];
            foreach ($this->referenceTables() as $desc) {
                $refs[] = $this->transformReferenceTable($desc, $planMap, $unionIds, false)['summary'];
            }
            $summary = [
                'mode' => 'dry-run',
                'plan' => $this->planSummary($plan),
                'server_rows_before' => array_map('count', $rows),
                'server_rows_after' => array_map('count', $final),
                'reference_tables' => $refs,
                'cache_keys_to_forget' => $this->cacheKeysForIds($planMap, $unionIds),
            ];
            $this->line(json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            return 0;
        }

        $forget = [];
        $result = DB::transaction(function () use ($plan, $planMap, $unionIds, $columns, &$forget) {
            $initial = [];
            foreach (self::SERVER_TABLES as $type => $table) {
                $initial[$type] = $this->loadServerRows($table, true);
            }
            if ($this->isAlreadyApplied($plan, $planMap, $initial)) {
                return ['already_applied' => true, 'server_rows_after' => array_map('count', $initial), 'reference_tables' => []];
            }
            $final = $this->buildFinalRows($plan, $initial);

            foreach (self::SERVER_TABLES as $type => $table) {
                $this->replaceServerRows($table, $final[$type]);
            }
            $refSummaries = [];
            foreach ($this->referenceTables() as $desc) {
                $transformed = $this->transformReferenceTable($desc, $planMap, $unionIds, true);
                $this->replaceReferenceRows($desc, $transformed);
                $refSummaries[] = $transformed['summary'];
            }
            $forget = $this->cacheKeysForIds($planMap, $unionIds);
            return [
                'server_rows_after' => array_map('count', $final),
                'reference_tables' => $refSummaries,
            ];
        });

        if (!empty($result['already_applied'])) {
            $result['mode'] = 'apply';
            $result['plan'] = $this->planSummary($plan);
            $result['cache_keys_forgotten'] = 0;
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            return 0;
        }

        $this->resetNodeSequences();
        // 事务提交后再精确失效受影响节点的既有 CacheKey，不做全站清空。
        $cleared = [];
        foreach ($forget as $item) {
            list($key, $id) = $item;
            Cache::forget(CacheKey::get($key, $id));
            $cleared[] = $key . ':' . $id;
        }
        $result['mode'] = 'apply';
        $result['plan'] = $this->planSummary($plan);
        $result['cache_keys_forgotten'] = count($cleared);
        if ($this->option('sql-audit')) $result['sql_audit'] = $this->sqlAudit;
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        return 0;
    }

    private function runSnapshot()
    {
        if (function_exists('posix_isatty') && defined('STDOUT') && @posix_isatty(STDOUT)) {
            throw new \RuntimeException('snapshot 仅用于管道（例如 | age -r ...），拒绝向终端输出明文');
        }
        $columns = $this->serverColumns();
        $plan = $this->option('plan') ? $this->loadPlan($columns) : null;
        $snapshot = [
            'format' => 'v2board-nodes-snapshot',
            'version' => 1,
            'created_at' => time(),
            'server_tables' => [],
            'reference_tables' => [],
        ];
        $allIds = [];
        foreach (self::SERVER_TABLES as $type => $table) {
            $rows = $this->loadServerRows($table, false);
            $snapshot['server_tables'][$table] = array_values($rows);
            foreach (array_keys($rows) as $id) {
                $allIds[(int) $id] = true;
            }
        }
        $ids = $plan ? $this->planUnionIds($plan) : array_keys($allIds);
        if ($plan) {
            $snapshot['plan_sha256'] = hash('sha256', json_encode($this->planSummary($plan), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $allAliases = array_merge(self::TYPE_ALIASES['vmess'], self::TYPE_ALIASES['vless']);
        foreach ($this->referenceTables() as $desc) {
            $rows = $this->loadReferenceScopeRows($desc, $ids, $allAliases, false);
            $snapshot['reference_tables'][$desc['table']] = [
                'column' => $desc['column'],
                'typed' => $desc['typed'],
                'scope_ids' => array_values($ids),
                'types' => $desc['typed'] ? $allAliases : [],
                'rows' => $rows,
            ];
        }
        // 只写 stdout，供父会话直接管道 age 加密；不落明文、不打印任何预览。
        $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('快照 JSON 编码失败');
        }
        $this->output->write($json, false, \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
        return 0;
    }

    private function runRestore()
    {
        if (!$this->option('backup-confirmed')) {
            throw new \RuntimeException('restore 需要显式 --backup-confirmed');
        }
        $raw = stream_get_contents(STDIN);
        if ($raw === false || trim($raw) === '') {
            throw new \RuntimeException('restore 需要从 stdin 提供解密后的 JSON 快照');
        }
        $snapshot = json_decode($raw, true);
        if (!is_array($snapshot) || ($snapshot['format'] ?? null) !== 'v2board-nodes-snapshot' || (int) ($snapshot['version'] ?? 0) !== 1) {
            throw new \RuntimeException('不是受支持的 v2board-nodes-snapshot@1 快照');
        }
        $allowedServerTables = array_values(self::SERVER_TABLES);
        foreach (array_keys($snapshot['server_tables'] ?? []) as $table) {
            if (!in_array($table, $allowedServerTables, true)) {
                throw new \RuntimeException('快照包含未知节点表: ' . $table);
            }
        }
        foreach ($allowedServerTables as $table) {
            if (!isset($snapshot['server_tables'][$table]) || !is_array($snapshot['server_tables'][$table])) {
                throw new \RuntimeException('快照缺少节点表: ' . $table);
            }
        }
        $refs = [];
        foreach ($this->referenceTables() as $desc) {
            $refs[$desc['table'] . ':' . $desc['column']] = $desc;
        }
        foreach (($snapshot['reference_tables'] ?? []) as $table => $meta) {
            if (!is_array($meta) || !isset($meta['column'])) {
                throw new \RuntimeException('快照引用表结构损坏: ' . $table);
            }
            if (!isset($refs[$table . ':' . $meta['column']])) {
                throw new \RuntimeException('快照包含当前 schema 未发现的引用表: ' . $table . '.' . $meta['column']);
            }
        }

        $forget = [];
        DB::transaction(function () use ($snapshot, $refs, &$forget) {
            foreach (self::SERVER_TABLES as $type => $table) {
                DB::table($table)->delete();
                $rows = $this->rowsForInsert($snapshot['server_tables'][$table]);
                $this->insertRows($table, $rows);
            }
            foreach (($snapshot['reference_tables'] ?? []) as $table => $meta) {
                $desc = $refs[$table . ':' . $meta['column']];
                $ids = array_map('intval', (array) ($meta['scope_ids'] ?? []));
                $types = array_values((array) ($meta['types'] ?? []));
                $query = DB::table($table)->whereIn($desc['column'], $ids ?: [-1]);
                if ($desc['typed'] && $types) {
                    $query->whereIn($desc['type_column'], $types);
                }
                $query->delete();
                $this->insertRows($table, $this->rowsForInsert((array) ($meta['rows'] ?? [])));
            }
            foreach ($snapshot['server_tables'] as $table => $rows) {
                foreach ((array) $rows as $row) {
                    if (isset($row['id'])) {
                        $forget['vmess_or_vless'][] = (int) $row['id'];
                    }
                }
            }
        });
        $this->resetNodeSequences();
        $this->clearCacheForAnyIds(isset($forget['vmess_or_vless']) ? $forget['vmess_or_vless'] : []);
        $this->line(json_encode(['mode' => 'restore', 'restored_at' => time()], JSON_UNESCAPED_UNICODE));
        return 0;
    }

    private function serverColumns()
    {
        $columns = [];
        foreach (self::SERVER_TABLES as $type => $table) {
            if (!Schema::hasTable($table)) {
                throw new \RuntimeException('缺少节点表: ' . $table);
            }
            $cols = Schema::getColumnListing($table);
            foreach (['id', 'group_id', 'name', 'parent_id', 'host', 'port', 'tls', 'network', 'show', 'created_at', 'updated_at'] as $required) {
                if (!in_array($required, $cols, true)) {
                    throw new \RuntimeException('节点表 ' . $table . ' 缺少字段: ' . $required);
                }
            }
            $columns[$type] = array_values($cols);
        }
        return $columns;
    }

    private function loadPlan(array $columns)
    {
        $path = $this->option('plan');
        if (!$path || !is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('需要可读的 --plan 文件');
        }
        $raw = file_get_contents($path);
        $data = json_decode($raw, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException('plan JSON 解析失败: ' . json_last_error_msg());
        }
        return self::normalizePlanPayload($data, $columns);
    }

    private function planMapping(array $plan)
    {
        $map = ['vmess' => [], 'vless' => []];
        foreach ($plan as $item) {
            if ($item['old_id'] !== null) {
                $map[$item['type']][$item['old_id']] = $item['new_id'];
            }
        }
        return $map;
    }

    private function planUnionIds(array $plan)
    {
        $ids = [];
        foreach ($plan as $item) {
            if ($item['old_id'] !== null) $ids[$item['old_id']] = true;
            if ($item['new_id'] !== null) $ids[$item['new_id']] = true;
            if ($item['new_from'] !== null) $ids[$item['new_from']] = true;
            if ($item['new_id'] === null) $ids[$this->retiredReferenceId($item['old_id'])] = true;
        }
        $out = array_keys($ids);
        sort($out);
        return $out;
    }

    private function planSummary(array $plan)
    {
        $out = [];
        foreach ($plan as $item) {
            $out[] = [
                'type' => $item['type'],
                'action' => $item['action'],
                'old_id' => $item['old_id'],
                'new_id' => $item['new_id'],
                'new_from' => $item['new_from'],
                'override_fields' => array_keys($item['overrides']),
            ];
        }
        return $out;
    }

    private function loadServerRows($table, $lock)
    {
        $query = DB::table($table)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $rows = [];
        foreach ($query->get() as $row) {
            $arr = (array) $row;
            $rows[(int) $arr['id']] = $arr;
        }
        return $rows;
    }

    private function isAlreadyApplied(array $plan, array $planMap, array $initialByType)
    {
        if ($this->planHasCycle($planMap)) {
            return false;
        }
        foreach ($plan as $item) {
            // 新建节点的目标 id 可能复用被删旧 id，无法在无标记时安全区分首次/重复执行。
            if ($item['action'] === 'create') return false;
        }
        foreach (self::SERVER_TABLES as $type => $table) {
            $initial = $initialByType[$type];
            $targets = [];
            foreach ($plan as $item) {
                if ($item['type'] !== $type || $item['new_id'] === null) continue;
                $targets[$item['new_id']] = true;
            }
            foreach ($plan as $item) {
                if ($item['type'] !== $type) continue;
                if ($item['new_id'] === null) {
                    if (!isset($targets[$item['old_id']]) && isset($initial[$item['old_id']])) {
                        return false;
                    }
                    continue;
                }
                if (!isset($initial[$item['new_id']])) {
                    return false;
                }
                if (!$this->rowMatchesOverrides($initial[$item['new_id']], $item['overrides'])) {
                    return false;
                }
                if ($item['old_id'] !== null && $item['old_id'] !== $item['new_id'] && !isset($targets[$item['old_id']]) && isset($initial[$item['old_id']])) {
                    return false;
                }
                if (isset($initial[$item['new_id']]['port']) && (string) $initial[$item['new_id']]['port'] === '80' && (int) ($initial[$item['new_id']]['tls'] ?? 0) !== 0) {
                    return false;
                }
            }
        }
        return true;
    }

    private function planHasCycle(array $planMap)
    {
        foreach (['vmess', 'vless'] as $type) {
            $map = $planMap[$type];
            $state = [];
            foreach (array_keys($map) as $start) {
                if (isset($state[$start])) continue;
                $path = [];
                $node = $start;
                while ($node !== null && array_key_exists($node, $map) && $map[$node] !== null && $map[$node] !== $node) {
                    if (isset($state[$node])) {
                        break;
                    }
                    if (isset($path[$node])) {
                        return true;
                    }
                    $path[$node] = true;
                    $node = $map[$node];
                }
                foreach (array_keys($path) as $n) $state[$n] = true;
            }
        }
        return false;
    }

    private function rowMatchesOverrides(array $row, array $overrides)
    {
        foreach ($overrides as $key => $value) {
            if (in_array($key, ['tlsSettings', 'tls_settings', 'networkSettings', 'network_settings'], true)) {
                $actual = isset($row[$key]) ? json_decode((string) $row[$key], true) : [];
                if (!is_array($actual) || !$this->arraySubsetMatches($actual, $value)) {
                    return false;
                }
            } elseif ($key === 'group_id') {
                $actual = isset($row[$key]) ? json_decode((string) $row[$key], true) : [];
                if (!is_array($actual)) return false;
                $a = array_map('intval', $actual); sort($a);
                $b = array_map('intval', $value); sort($b);
                if ($a !== $b) return false;
            } elseif ($key === 'parent_id' || $key === 'sort') {
                if (($row[$key] ?? null) !== $value && (string) ($row[$key] ?? '') !== (string) ($value ?? '')) return false;
            } else {
                if ((string) ($row[$key] ?? '') !== (string) $value) return false;
            }
        }
        return true;
    }

    private function arraySubsetMatches(array $actual, array $expected)
    {
        foreach ($expected as $k => $v) {
            if (!array_key_exists($k, $actual)) return false;
            if (is_array($v)) {
                if (!is_array($actual[$k]) || !$this->arraySubsetMatches($actual[$k], $v)) return false;
            } elseif ((string) $actual[$k] !== (string) $v) {
                return false;
            }
        }
        return true;
    }

    private function buildFinalRows(array $plan, array $initialByType)
    {
        $finalByType = [];
        foreach (self::SERVER_TABLES as $type => $table) {
            $initial = $initialByType[$type];
            $planOld = [];
            $planNew = [];
            $typeItems = [];
            foreach ($plan as $item) {
                if ($item['type'] !== $type) continue;
                $typeItems[] = $item;
                if ($item['old_id'] !== null) $planOld[$item['old_id']] = true;
                if ($item['new_id'] !== null) $planNew[$item['new_id']] = true;
            }
            $mapping = [];
            foreach ($typeItems as $item) {
                if ($item['old_id'] !== null) $mapping[$item['old_id']] = $item['new_id'];
            }
            $final = [];
            $meta = [];
            foreach ($initial as $id => $row) {
                if (!isset($planOld[$id])) {
                    if (isset($planNew[$id])) {
                        throw new \RuntimeException('目标新 id 已被未参与 plan 的现有节点占用: ' . $type . '#' . $id);
                    }
                    $final[$id] = $row;
                    $meta[$id] = ['override_keys' => []];
                }
            }
            foreach ($typeItems as $item) {
                if ($item['action'] === 'delete') {
                    if (!isset($initial[$item['old_id']])) {
                        throw new \RuntimeException('需要删除的旧节点不存在: ' . $type . ' old_id=' . $item['old_id']);
                    }
                    continue;
                }
                if ($item['action'] === 'create') {
                    if (!isset($initial[$item['new_from']])) {
                        throw new \RuntimeException('new_from 源节点不存在: ' . $type . ' id=' . $item['new_from']);
                    }
                    $row = $initial[$item['new_from']];
                    $row['id'] = $item['new_id'];
                    $row = $this->applyOverrides($row, $item['overrides']);
                    if ((string) ($row['port'] ?? '') === '80' && !array_key_exists('tls', $item['overrides'])) {
                        $row['tls'] = 0;
                    }
                    $row['created_at'] = time();
                    $row['updated_at'] = time();
                    $final[$item['new_id']] = $row;
                    $meta[$item['new_id']] = ['override_keys' => array_keys($item['overrides'])];
                    continue;
                }
                $oldId = $item['old_id'];
                if (!isset($initial[$oldId])) {
                    throw new \RuntimeException('待迁移节点不存在: ' . $type . ' old_id=' . $oldId);
                }
                $row = $initial[$oldId];
                $row = $this->applyOverrides($row, $item['overrides']);
                $row['id'] = $item['new_id'];
                $row['updated_at'] = time();
                $final[$item['new_id']] = $row;
                $meta[$item['new_id']] = ['override_keys' => array_keys($item['overrides'])];
            }
            if (count($final) !== count($initial) - count(array_filter($typeItems, function ($x) { return $x['action'] === 'delete'; })) + count(array_filter($typeItems, function ($x) { return $x['action'] === 'create'; }))) {
                throw new \RuntimeException($type . ' 最终节点数量异常，拒绝写入');
            }
            // 引用重映射：parent_id 与 host='=id' 按本协议 old->new 映射。
            foreach ($final as $id => &$row) {
                $keys = $meta[$id]['override_keys'];
                if (!in_array('parent_id', $keys, true)) {
                    $p = $row['parent_id'] ?? null;
                    if ($p !== null && $p !== '') {
                        $row['parent_id'] = $this->mapReference((int) $p, $mapping, $final, $initial, $type, 'parent_id');
                    } else {
                        $row['parent_id'] = null;
                    }
                }
                if (!in_array('host', $keys, true)) {
                    $host = (string) ($row['host'] ?? '');
                    if (strpos($host, '=') === 0) {
                        if (!preg_match('/^=(\d+)$/', $host, $m)) {
                            throw new \RuntimeException($type . ' 节点 host 等号引用格式非法: id=' . $id);
                        }
                        $newRef = $this->mapReference((int) $m[1], $mapping, $final, $initial, $type, 'host');
                        $row['host'] = '=' . $newRef;
                    }
                }
            }
            unset($row);
            // 最终引用与 TLS/HTTP 一致性校验。
            foreach ($final as $id => $row) {
                $parent = $row['parent_id'];
                if ($parent !== null && $parent !== '') {
                    $parent = (int) $parent;
                    if ($parent === $id || !isset($final[$parent])) {
                        throw new \RuntimeException($type . ' 节点 parent_id 无效: id=' . $id);
                    }
                    $row['parent_id'] = $parent;
                }
                $host = (string) ($row['host'] ?? '');
                if (strpos($host, '=') === 0) {
                    if (!preg_match('/^=(\d+)$/', $host, $m)) {
                        throw new \RuntimeException($type . ' 节点 host 等号引用格式非法: id=' . $id);
                    }
                    $ref = (int) $m[1];
                    if ($ref === $id || !isset($final[$ref])) {
                        throw new \RuntimeException($type . ' 节点 host 引用不存在: id=' . $id);
                    }
                }
                if ((string) ($row['port'] ?? '') === '80' && (int) ($row['tls'] ?? 0) !== 0) {
                    throw new \RuntimeException($type . ' 节点 port=80 但 tls!=0，拒绝意外保留 TLS1: id=' . $id);
                }
                $final[$id] = $row;
            }
            ksort($final);
            $finalByType[$type] = $final;
        }
        return $finalByType;
    }

    private function mapReference($oldRef, array $mapping, array $final, array $initial, $type, $field)
    {
        if (array_key_exists($oldRef, $mapping)) {
            $newRef = $mapping[$oldRef];
            if ($newRef === null) {
                throw new \RuntimeException($type . ' 节点 ' . $field . ' 引用了被删除节点 old_id=' . $oldRef);
            }
            if (!isset($final[$newRef])) {
                throw new \RuntimeException($type . ' 节点 ' . $field . ' 引用目标不在最终节点中 old_id=' . $oldRef);
            }
            return $newRef;
        }
        if (isset($initial[$oldRef]) && isset($final[$oldRef])) {
            return $oldRef;
        }
        throw new \RuntimeException($type . ' 节点 ' . $field . ' 引用未知节点 id=' . $oldRef);
    }

    private function applyOverrides(array $row, array $overrides)
    {
        foreach ($overrides as $key => $value) {
            if (in_array($key, ['tlsSettings', 'tls_settings', 'networkSettings', 'network_settings'], true)) {
                $existing = [];
                if (isset($row[$key]) && is_string($row[$key]) && trim($row[$key]) !== '') {
                    $decoded = json_decode($row[$key], true);
                    if (is_array($decoded)) $existing = $decoded;
                }
                $row[$key] = json_encode(self::deepMerge($existing, $value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif ($key === 'group_id') {
                $row[$key] = json_encode(array_values($value));
            } else {
                $row[$key] = $value;
            }
        }
        return $row;
    }

    private static function deepMerge(array $base, array $override)
    {
        foreach ($override as $k => $v) {
            if (is_array($v) && isset($base[$k]) && is_array($base[$k]) && self::isAssoc($v) && self::isAssoc($base[$k])) {
                $base[$k] = self::deepMerge($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }
        return $base;
    }

    private static function isAssoc(array $arr)
    {
        if ($arr === []) return false;
        return array_keys($arr) !== range(0, count($arr) - 1);
    }

    private function replaceServerRows($table, array $rows)
    {
        DB::table($table)->delete();
        $this->insertRows($table, array_values($rows));
    }

    private function rowsForInsert(array $rows)
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = (array) $row;
        }
        return $out;
    }

    private function insertRows($table, array $rows)
    {
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    private function referenceTables()
    {
        $serverTables = array_values(self::SERVER_TABLES);
        $out = [];
        foreach ($this->listTables() as $table) {
            if (in_array($table, $serverTables, true)) continue;
            if (!Schema::hasTable($table)) continue;
            $cols = Schema::getColumnListing($table);
            $refCols = array_values(array_intersect(['server_id', 'node_id'], $cols));
            foreach ($refCols as $col) {
                $typeColumn = in_array('server_type', $cols, true) ? 'server_type'
                    : (in_array('node_type', $cols, true) ? 'node_type'
                        : ($table === 'v2_server_log' && in_array('method', $cols, true) ? 'method' : null));
                $out[] = [
                    'table' => $table,
                    'column' => $col,
                    'typed' => $typeColumn !== null,
                    'type_column' => $typeColumn,
                    'columns' => $cols,
                ];
            }
        }
        return $out;
    }

    private function listTables()
    {
        $driver = DB::connection()->getDriverName();
        $tables = [];
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $rows = DB::select('SHOW TABLES');
            foreach ($rows as $row) {
                $arr = (array) $row;
                $tables[] = (string) reset($arr);
            }
        } elseif ($driver === 'sqlite') {
            $rows = DB::select("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
            foreach ($rows as $row) {
                $tables[] = (string) $row->name;
            }
        } else {
            $rows = DB::select('SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema()');
            foreach ($rows as $row) {
                $arr = (array) $row;
                $tables[] = (string) reset($arr);
            }
        }
        sort($tables);
        return $tables;
    }

    private function schemaDiagnostic()
    {
        $result = [
            'driver' => DB::connection()->getDriverName(),
            'server_tables' => [],
            'reference_columns' => [],
        ];
        foreach (self::SERVER_TABLES as $type => $table) {
            if (!Schema::hasTable($table)) {
                $result['server_tables'][$table] = ['exists' => false];
                continue;
            }
            $cols = Schema::getColumnListing($table);
            $result['server_tables'][$table] = [
                'exists' => true,
                'column_count' => count($cols),
                'columns' => array_values($cols),
                'row_count' => DB::table($table)->count(),
            ];
        }
        foreach ($this->referenceTables() as $desc) {
            $result['reference_columns'][] = [
                'table' => $desc['table'],
                'columns' => array_values(array_intersect(['server_id', 'node_id', 'server_type', 'node_type', 'method', 'user_id'], $desc['columns'])),
                'typed' => $desc['typed'],
                'row_count' => DB::table($desc['table'])->count(),
            ];
        }
        return $result;
    }

    private function loadReferenceScopeRows(array $desc, array $ids, array $types, $lock)
    {
        if (!$ids) return [];
        $query = DB::table($desc['table'])->whereIn($desc['column'], $ids);
        if ($desc['typed'] && $types) {
            $query->whereIn($desc['type_column'], $types);
        }
        if ($lock) {
            $query->lockForUpdate();
        }
        $rows = [];
        foreach ($query->get() as $row) {
            $rows[] = (array) $row;
        }
        return $rows;
    }

    private function transformReferenceTable(array $desc, array $planMap, array $unionIds, $lock)
    {
        $allAliases = array_merge(self::TYPE_ALIASES['vmess'], self::TYPE_ALIASES['vless']);
        $rows = $this->loadReferenceScopeRows($desc, $unionIds, $allAliases, $lock);
        return $this->transformReferenceRows($desc, $planMap, $unionIds, $rows);
    }

    private function retiredReferenceId($id)
    {
        if ($id < 1 || $id > 1147483647) throw new \RuntimeException('退役节点 ID 超出归档范围');
        return 1000000000 + $id;
    }

    private function transformReferenceRows(array $desc, array $planMap, array $unionIds, array $rows)
    {
        $allAliases = array_merge(self::TYPE_ALIASES['vmess'], self::TYPE_ALIASES['vless']);
        $transformed = [];
        $deleted = 0;
        $archived = 0;
        $changed = 0;
        $kept = 0;
        if ($desc['typed']) {
            $outcomeMap = [];
            $targetIdsByAlias = [];
            foreach (['vmess', 'vless'] as $type) {
                $targets = [];
                foreach ($planMap[$type] as $newId) {
                    if ($newId !== null) $targets[$newId] = true;
                }
                foreach (self::TYPE_ALIASES[$type] as $alias) {
                    $outcomeMap[$alias] = $planMap[$type];
                    $targetIdsByAlias[$alias] = $targets;
                }
            }
            foreach ($rows as $row) {
                $rowType = $row[$desc['type_column']] ?? '';
                if (!isset($outcomeMap[$rowType])) {
                    // 非本计划协议类型，不在本次重映射范围。
                    continue;
                }
                $old = (int) $row[$desc['column']];
                $map = $outcomeMap[$rowType];
                if (array_key_exists($old, $map)) {
                    $new = $map[$old];
                    if ($new === null) {
                        $new = $this->retiredReferenceId($old);
                        $archived++;
                    }
                    if ($new !== $old) {
                        $row[$desc['column']] = $new;
                        $changed++;
                    } else {
                        $kept++;
                    }
                    $transformed[] = $row;
                } elseif (isset($targetIdsByAlias[$rowType][$old])) {
                    throw new \RuntimeException('引用表 ' . $desc['table'] . ' 目标 id 存在未参与映射的旧引用: ' . $desc['column'] . '=' . $old);
                } else {
                    $kept++;
                    $transformed[] = $row;
                }
            }
        } else {
            // 无 server_type 的引用表：仅当 VMess/VLESS 映射结果一致时才能安全改写，否则拒绝。
            $outcome = [];
            $oldIds = [];
            $newIds = [];
            foreach (['vmess', 'vless'] as $type) {
                foreach ($planMap[$type] as $oldId => $newId) {
                    $oldIds[$oldId] = true;
                    if ($newId !== null) $newIds[$newId] = true;
                }
            }
            foreach ($unionIds as $id) {
                $values = [];
                foreach (['vmess', 'vless'] as $type) {
                    if (array_key_exists($id, $planMap[$type])) {
                        $values[] = $planMap[$type][$id];
                    } else {
                        $values[] = $id;
                    }
                }
                $unique = [];
                foreach ($values as $v) {
                    $unique[is_null($v) ? 'null' : (string) $v] = $v;
                }
                if (count($unique) === 1) {
                    $outcome[$id] = reset($unique);
                } else {
                    $outcome[$id] = '__AMBIGUOUS__';
                }
            }
            foreach ($rows as $row) {
                $old = (int) $row[$desc['column']];
                if (!isset($oldIds[$old]) && isset($newIds[$old])) {
                    throw new \RuntimeException('引用表 ' . $desc['table'] . ' 目标 id 存在未参与映射的旧引用: ' . $desc['column'] . '=' . $old);
                }
                $mapped = array_key_exists($old, $outcome) ? $outcome[$old] : $old;
                if ($mapped === '__AMBIGUOUS__') {
                    throw new \RuntimeException('引用表 ' . $desc['table'] . ' 无 server_type，无法判定协议映射: ' . $desc['column'] . '=' . $old);
                }
                if ($mapped === null) {
                    $mapped = $this->retiredReferenceId($old);
                    $archived++;
                }
                if ($mapped !== $old) {
                    $row[$desc['column']] = $mapped;
                    $changed++;
                } else {
                    $kept++;
                }
                $transformed[] = $row;
            }
        }
        return [
            'desc' => $desc,
            'rows' => $transformed,
            'all_aliases' => $allAliases,
            'scope_ids' => $unionIds,
            'scope_types' => $desc['typed'] ? $allAliases : [],
            'summary' => [
                'table' => $desc['table'],
                'column' => $desc['column'],
                'typed' => $desc['typed'],
                'matched' => count($rows),
                'changed' => $changed,
                'deleted' => $deleted,
                'archived' => $archived,
                'kept' => $kept,
            ],
        ];
    }

    private function replaceReferenceRows(array $desc, array $transformed)
    {
        $table = $desc['table'];
        $column = $desc['column'];
        $scopeIds = array_values(array_map('intval', (array) $transformed['scope_ids']));
        if (!$scopeIds) return;
        $query = DB::table($table)->whereIn($column, $scopeIds);
        if ($desc['typed'] && !empty($transformed['scope_types'])) {
            $query->whereIn($desc['type_column'], $transformed['scope_types']);
        }
        $query->delete();
        $this->insertRows($table, $this->rowsForInsert($transformed['rows']));
    }

    private function cacheKeysForIds(array $planMap, array $unionIds)
    {
        // 仅使用现有 CacheKey 中 VMESS/VLESS 的键；不触碰全站缓存。
        $list = [];
        $keys = [
            'vmess' => ['SERVER_VMESS_ONLINE_USER', 'SERVER_VMESS_LAST_CHECK_AT', 'SERVER_VMESS_LAST_PUSH_AT'],
            'vless' => ['SERVER_VLESS_ONLINE_USER', 'SERVER_VLESS_LAST_CHECK_AT', 'SERVER_VLESS_LAST_PUSH_AT'],
        ];
        foreach (['vmess', 'vless'] as $type) {
            foreach (array_keys($planMap[$type]) as $oldId) {
                foreach ($keys[$type] as $key) {
                    if (in_array($key, array_keys(CacheKey::KEYS), true)) {
                        $list[] = [$key, $oldId];
                    }
                }
                $newId = $planMap[$type][$oldId];
                if ($newId !== null && $newId !== $oldId) {
                    foreach ($keys[$type] as $key) {
                        if (in_array($key, array_keys(CacheKey::KEYS), true)) {
                            $list[] = [$key, $newId];
                        }
                    }
                }
            }
        }
        $unique = [];
        foreach ($list as $pair) {
            $unique[$pair[0] . ':' . $pair[1]] = $pair;
        }
        return array_values($unique);
    }

    private function clearCacheForAnyIds(array $ids)
    {
        $keys = [
            'SERVER_VMESS_ONLINE_USER', 'SERVER_VMESS_LAST_CHECK_AT', 'SERVER_VMESS_LAST_PUSH_AT',
            'SERVER_VLESS_ONLINE_USER', 'SERVER_VLESS_LAST_CHECK_AT', 'SERVER_VLESS_LAST_PUSH_AT',
        ];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            foreach ($keys as $key) {
                if (in_array($key, array_keys(CacheKey::KEYS), true)) {
                    Cache::forget(CacheKey::get($key, $id));
                }
            }
        }
    }
}
