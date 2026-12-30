-- 2026-12-30 VMess/VLESS 节点 ID 迁移变更归档（只读诊断；实际写入由 Artisan 受控 plan 在事务内完成）
-- 生产操作：先加密备份，再执行 v2board:nodes-maintain schema / plan / apply / snapshot / restore。
-- 本文件不包含任何密钥、UUID、数据库口令或可直接执行的破坏性改写。

-- 1) 节点表与引用列盘点（只返回表名、列名、计数）
SELECT 'v2_server_vmess' AS table_name, COUNT(*) AS row_count FROM v2_server_vmess
UNION ALL
SELECT 'v2_server_vless' AS table_name, COUNT(*) AS row_count FROM v2_server_vless;

SELECT table_name, column_name
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND column_name IN ('server_id', 'node_id', 'server_type', 'parent_id')
ORDER BY table_name, ordinal_position;

-- 2) 统计表中的协议分布计数（不返回节点内容）
SELECT server_type, COUNT(*) AS row_count, COUNT(DISTINCT server_id) AS server_id_count
FROM v2_stat_server
GROUP BY server_type
ORDER BY server_type;

-- 3) 节点层级/等号引用计数（不输出 host 明文）
SELECT 'vmess' AS node_type,
       SUM(CASE WHEN parent_id IS NOT NULL THEN 1 ELSE 0 END) AS parent_refs,
       SUM(CASE WHEN host LIKE '=%' THEN 1 ELSE 0 END) AS host_alias_refs
FROM v2_server_vmess
UNION ALL
SELECT 'vless' AS node_type,
       SUM(CASE WHEN parent_id IS NOT NULL THEN 1 ELSE 0 END) AS parent_refs,
       SUM(CASE WHEN host LIKE '=%' THEN 1 ELSE 0 END) AS host_alias_refs
FROM v2_server_vless;
