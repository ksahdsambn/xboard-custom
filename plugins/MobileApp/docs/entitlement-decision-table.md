# 移动权益决策表

唯一裁决点：`EntitlementService`。客户端不得提交或修改 plan、group、流量、重置时间和到期时间。

| 状态 | 可连接 | 机器码 | 条件 |
| --- | --- | --- | --- |
| maintenance | 否 | SERVICE_MAINTENANCE | 兼容设置为维护 |
| banned | 否 | AUTH_ACCOUNT_BANNED | 用户已封禁 |
| none | 否 | ENTITLEMENT_NONE | 无套餐且无有效 Play 投影 |
| expired | 否 | ENTITLEMENT_EXPIRED | 合并后的到期时间已过 |
| exhausted | 否 | ENTITLEMENT_EXHAUSTED | 服务端计费剩余流量为 0 |
| active | 是 | 无 | 其余条件均满足 |

Play 发行包可售套餐 = `PlanService::getAvailablePlans()` 与已启用 Play 商品映射的交集。Web 权益可连接，但不返回外部购买入口。

`playStatus` 只返回当前账号最近一次经 Google Developer API 重查并写入账本的状态：`none`、`pending`、`purchased`、`canceled`、`expired`、`refunded`、`revoked`、`grace`、`account_hold` 或 `restored`。该字段用于展示生命周期，不替代 `status`/`connectAllowed` 的统一权益裁决，也不包含 purchase token。

恢复接口把 `purchased`、`grace`、`restored` 和仍在有效期内的 `canceled` 视为可恢复；重复恢复仍由全局令牌账本和幂等投影保证不重复延长。
