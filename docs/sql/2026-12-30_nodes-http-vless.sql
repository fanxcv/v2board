-- 日期: 2026-12-30
-- 功能: 将 VMess 11-20 域名型 HTTP 行改为 VLESS 基础节点（去 parent_id，改名 * - HTTP，路径 /vws?ed=2560），
--       并将现有 VLESS CF 11-17 迁移到 31-37，补齐 TY/TY1/TY2 的 VLESS CF 38-40（除 JP 外关闭）。
-- 说明: 实际写入由 Artisan v2board:nodes-maintain apply 在事务内完成，plan 见
--       docs/ops/node-plan-2026-12-30-http-vless.json；本文件仅存档变更口径与只读核验 SQL。

-- 1) VLESS 目标布局（1-10 基础、11-20 域名 HTTP、31-40 CF）
SELECT 'vless' AS node_type, id, name, host, port, tls, show, parent_id, group_id, network_settings
FROM v2_server_vless
WHERE id BETWEEN 1 AND 50
ORDER BY id;

-- 2) VMess 目标布局（1-10 基础、31-40 CF、41-50 IP 池 HTTP；11-20 应已删除）
SELECT 'vmess' AS node_type, id, name, host, port, tls, show, parent_id, group_id
FROM v2_server_vmess
WHERE id BETWEEN 1 AND 50
ORDER BY id;

-- 3) 仅 Fan 可用的 HTTP 行核验（VLESS 11-20；parent_id 应为 NULL）
SELECT id, name, host, port, tls, show, parent_id, group_id
FROM v2_server_vless
WHERE id BETWEEN 11 AND 20
ORDER BY id;
