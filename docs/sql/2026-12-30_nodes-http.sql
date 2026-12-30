-- 日期: 2026-12-30
-- 功能: 以受控 plan 恢复旧式数据库行 HTTP 节点（域名型 11-20、IP 池扩展型 41-50），
--       并将 VMess CF 行迁移到 31-40（含新增 TY 三台 CF，JP 以外关闭），删除 VLESS Proxy 18。
-- 说明: 实际写入由 Artisan v2board:nodes-maintain apply 在事务内完成，plan 见
--       docs/ops/node-plan-2026-12-30-http.json；本文件仅存档变更口径与只读核验 SQL。

-- 1) 目标 ID 布局（只读核验）
SELECT 'vmess' AS node_type, id, name, port, tls, show, parent_id, group_id
FROM v2_server_vmess
WHERE id BETWEEN 1 AND 50
ORDER BY id;

SELECT 'vless' AS node_type, id, name, port, tls, show, parent_id, group_id
FROM v2_server_vless
WHERE id BETWEEN 1 AND 50
ORDER BY id;

-- 2) HTTP 节点范围核验（应为：11-20 域名型 + 41-50 IP 池扩展型，全部 group_id=[2] 仅 Fan）
SELECT id, name, host, port, tls, show, parent_id, group_id
FROM v2_server_vmess
WHERE id BETWEEN 11 AND 20 OR id BETWEEN 41 AND 50
ORDER BY id;

-- 3) VMess CF 行核验（31 JP 开启，32-40 关闭）
SELECT id, name, host, port, tls, show, parent_id
FROM v2_server_vmess
WHERE id BETWEEN 31 AND 40
ORDER BY id;
