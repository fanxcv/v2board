<?php

namespace App\Console\Commands\Concerns;

trait NormalizesNodePlan
{
    public static function normalizePlanPayload($data, array $columnsByType)
    {
        if (!is_array($data)) {
            throw new \RuntimeException('plan 必须是 JSON 对象或数组');
        }
        if (array_key_exists('nodes', $data)) {
            $extra = array_diff(array_keys($data), ['nodes']);
            if ($extra) {
                throw new \RuntimeException('plan 顶层包含未知字段: ' . implode(',', $extra));
            }
            $items = $data['nodes'];
        } else {
            $items = $data;
        }
        if (!is_array($items) || !$items) {
            throw new \RuntimeException('plan.nodes 必须是非空数组');
        }
        $normalized = [];
        $seenOld = [];
        $seenNew = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项不是对象');
            }
            $extra = array_diff(array_keys($item), self::PLAN_FIELDS);
            if ($extra) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项含未知字段: ' . implode(',', $extra));
            }
            foreach (['type', 'old_id', 'new_id'] as $required) {
                if (!array_key_exists($required, $item)) {
                    throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项缺少字段: ' . $required);
                }
            }
            $type = $item['type'];
            if (!is_string($type) || !isset(self::SERVER_TABLES[$type])) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 type 不在白名单(vmess/vless)');
            }
            $oldId = self::normalizeNullablePositive($item['old_id'], 'old_id');
            $newId = self::normalizeNullablePositive($item['new_id'], 'new_id');
            $newFrom = array_key_exists('new_from', $item) ? self::normalizeNullablePositive($item['new_from'], 'new_from') : null;
            $rawOverrides = array_key_exists('overrides', $item) && $item['overrides'] !== null ? $item['overrides'] : [];
            if (!is_array($rawOverrides)) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 overrides 必须是对象');
            }
            $cols = isset($columnsByType[$type]) ? $columnsByType[$type] : [];
            $overrides = self::normalizeOverrides($rawOverrides, $cols, $type, $idx);
            if ($newId === null) {
                if ($oldId === null || $newFrom !== null || $overrides) {
                    throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项删除动作只能包含 old_id + new_id:null');
                }
                $action = 'delete';
            } elseif ($oldId === null) {
                if ($newFrom === null || $newFrom === $newId) {
                    throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项新建动作需要合法 new_from');
                }
                $action = 'create';
            } else {
                if ($newFrom !== null) {
                    throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项不能同时设置 old_id 与 new_from');
                }
                $action = $oldId === $newId ? 'update' : 'rename';
            }
            if ($oldId !== null) {
                $key = $type . ':' . $oldId;
                if (isset($seenOld[$key])) {
                    throw new \RuntimeException('plan 中同一节点 old_id 重复: ' . $key);
                }
                $seenOld[$key] = true;
            }
            if ($newId !== null) {
                $key = $type . ':' . $newId;
                if (isset($seenNew[$key])) {
                    throw new \RuntimeException('plan 中新 id 重复: ' . $key);
                }
                $seenNew[$key] = true;
            }
            $normalized[] = [
                'type' => $type,
                'old_id' => $oldId,
                'new_id' => $newId,
                'new_from' => $newFrom,
                'overrides' => $overrides,
                'action' => $action,
            ];
        }
        return $normalized;
    }

    private static function normalizeOverrides(array $raw, array $cols, $type, $idx)
    {
        $result = [];
        $hasTls = false;
        $hasNetwork = false;
        foreach ($raw as $key => $value) {
            if (!in_array($key, self::OVERRIDE_FIELDS, true)) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 overrides 含非白名单字段: ' . $key);
            }
            if ($key === 'tlsSettings' || $key === 'tls_settings') {
                if ($hasTls) {
                    throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项重复设置 tls settings');
                }
                $hasTls = true;
                $target = self::pickSettingsColumn($cols, $type, 'tlsSettings', 'tls_settings');
                $result[$target] = self::normalizeTlsSettings($value, $idx);
                continue;
            }
            if ($key === 'networkSettings' || $key === 'network_settings') {
                if ($hasNetwork) {
                    throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项重复设置 network settings');
                }
                $hasNetwork = true;
                $target = self::pickSettingsColumn($cols, $type, 'networkSettings', 'network_settings');
                $result[$target] = self::normalizeNetworkSettings($value, $idx);
                continue;
            }
            if (!in_array($key, $cols, true)) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项字段不在 ' . $type . ' 表结构: ' . $key);
            }
            $result[$key] = self::normalizeScalarField($key, $value, $idx);
        }
        return $result;
    }

    private static function pickSettingsColumn(array $cols, $type, $camel, $snake)
    {
        if (in_array($camel, $cols, true)) return $camel;
        if (in_array($snake, $cols, true)) return $snake;
        throw new \RuntimeException($type . ' 表缺少 settings 列: ' . $camel . '/' . $snake);
    }

    private static function normalizeTlsSettings($value, $idx)
    {
        if (!is_array($value)) {
            throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 tls settings 必须是对象');
        }
        foreach ($value as $key => $v) {
            if (!in_array($key, self::TLS_FIELDS, true)) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 tls settings 含非白名单字段: ' . $key);
            }
            if (is_array($v)) {
                foreach ($v as $vv) {
                    if (!is_scalar($vv) && $vv !== null) {
                        throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 tls settings 嵌套值非法: ' . $key);
                    }
                }
            } elseif (!is_scalar($v) && $v !== null) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 tls settings 值非法: ' . $key);
            }
        }
        return $value;
    }

    private static function normalizeNetworkSettings($value, $idx)
    {
        if (!is_array($value)) {
            throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 network settings 必须是对象');
        }
        foreach ($value as $key => $v) {
            if (!in_array($key, self::NETWORK_FIELDS, true)) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 network settings 含非白名单字段: ' . $key);
            }
            if ($key === 'headers') {
                if (!is_array($v)) {
                    throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 network headers 必须是对象');
                }
                foreach ($v as $hk => $hv) {
                    if (!is_string($hk) || !preg_match('/^[A-Za-z0-9-]+$/', $hk) || (!is_scalar($hv) && $hv !== null)) {
                        throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 network headers 非法');
                    }
                }
            } elseif (is_array($v)) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 network settings 嵌套字段非法: ' . $key);
            } elseif (!is_scalar($v) && $v !== null) {
                throw new \RuntimeException('plan 第 ' . ($idx + 1) . ' 项 network settings 值非法: ' . $key);
            }
        }
        return $value;
    }

    private static function normalizeScalarField($key, $value, $idx)
    {
        $prefix = 'plan 第 ' . ($idx + 1) . ' 项 overrides.' . $key . ' ';
        if ($key === 'name') {
            if (!is_string($value) || trim($value) === '' || strlen($value) > 255) {
                throw new \RuntimeException($prefix . '必须是非空字符串');
            }
            return $value;
        }
        if ($key === 'host') {
            if (!is_string($value) || trim($value) === '' || strlen($value) > 4096) {
                throw new \RuntimeException($prefix . '必须是 1–4096 字节的地址列表');
            }
            if (strpos($value, '=') === 0 && !preg_match('/^=\d+$/', $value)) {
                throw new \RuntimeException($prefix . '等号引用格式非法');
            }
            return $value;
        }
        if ($key === 'port' || $key === 'server_port') {
            if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                throw new \RuntimeException($prefix . '必须是端口整数');
            }
            $port = (int) $value;
            if ($port < 1 || $port > 65535) {
                throw new \RuntimeException($prefix . '端口超出范围');
            }
            return (string) $port;
        }
        if ($key === 'parent_id') {
            if ($value === null) return null;
            return self::normalizeNullablePositive($value, 'overrides.parent_id');
        }
        if ($key === 'group_id') {
            if (!is_array($value) || !$value) {
                throw new \RuntimeException($prefix . '必须是非空分组数组');
            }
            $ids = [];
            foreach ($value as $gid) {
                $gid = self::normalizeNullablePositive($gid, 'overrides.group_id');
                if ($gid === null) {
                    throw new \RuntimeException($prefix . '分组 id 非法');
                }
                $ids[$gid] = true;
            }
            return array_keys($ids);
        }
        if ($key === 'tls' || $key === 'show') {
            if ($value === 0 || $value === 1) return $value;
            if (($value === '0' || $value === '1') && is_string($value)) return (int) $value;
            throw new \RuntimeException($prefix . '只能是 0 或 1');
        }
        if ($key === 'sort') {
            if ($value === null) return null;
            if (!is_int($value)) {
                throw new \RuntimeException($prefix . '必须是整数或 null');
            }
            return $value;
        }
        if ($key === 'network') {
            if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{1,32}$/', $value)) {
                throw new \RuntimeException($prefix . '网络类型非法');
            }
            return $value;
        }
        throw new \RuntimeException($prefix . '不支持');
    }

    private static function normalizeNullablePositive($value, $label)
    {
        if ($value === null) return null;
        if (is_int($value)) {
            $id = $value;
        } elseif (is_string($value) && ctype_digit($value)) {
            $id = (int) $value;
        } else {
            throw new \RuntimeException($label . ' 必须是正整数或 null');
        }
        if ($id <= 0) {
            throw new \RuntimeException($label . ' 必须是正整数');
        }
        return $id;
    }

}
