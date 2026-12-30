-- 日期: 2026-12-31
-- 功能: 删除 VMess CF 31-40；将 VMess 31 的 22 IP 并入 VLESS 31 的 5 CF 域名（5+22）；
--       将 VMess 41-50 HTTP-IP 迁为 VLESS 41-50 HTTP-CF（名称 * - HTTP - CF，parent 11-20，
--       host 41 保留原 33 IP 列表，42-50 引用 =41，路径 /vws?ed=2560）。
--       所有 TLS 节点设置 fingerprint=edge、allow_insecure/allowInsecure=1；
--       VLESS CF 31-40 额外设置 ech=cloudflare。
-- 说明: 实际写入由 Artisan v2board:nodes-maintain apply 在事务内完成，plan 见
--       docs/ops/node-plan-2026-12-31-http-cf-merge.json；本文件仅存档口径与只读核验 SQL。

-- 1) 最终 VMess 仅 1-10 基础 TLS 节点
SELECT id, name, host, port, tls, show, parent_id, group_id, tls_settings
FROM v2_server_vmess
ORDER BY id;

-- 2) 最终 VLESS 1-20、31-50 节点
SELECT id, name, host, port, tls, show, parent_id, group_id, tls_settings
FROM v2_server_vless
ORDER BY id;

-- 3) TLS 字段核验：fingerprint=edge、allow_insecure=1 / allowInsecure=1；VLESS CF 31-40 带 ech=cloudflare
SELECT 'vless' AS node_type, id, name, JSON_EXTRACT(tls_settings, '$.fingerprint') AS fp,
       JSON_EXTRACT(tls_settings, '$.allow_insecure') AS insecure,
       JSON_EXTRACT(tls_settings, '$.ech') AS ech
FROM v2_server_vless WHERE tls = 1 ORDER BY id;

SELECT 'vmess' AS node_type, id, name, JSON_EXTRACT(tls_settings, '$.fingerprint') AS fp,
       JSON_EXTRACT(tls_settings, '$.allowInsecure') AS insecure
FROM v2_server_vmess WHERE tls = 1 ORDER BY id;

-- 4) VLESS 41-50 及 parent 映射核验
SELECT id, name, host, port, tls, show, parent_id, group_id,
       JSON_UNQUOTE(JSON_EXTRACT(network_settings, '$.headers.Host')) AS host_header,
       JSON_UNQUOTE(JSON_EXTRACT(network_settings, '$.path')) AS ws_path
FROM v2_server_vless WHERE id BETWEEN 41 AND 50 ORDER BY id;
