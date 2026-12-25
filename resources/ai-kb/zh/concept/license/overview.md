---
id: license.concept
title: License Key 是什么
type: concept
feature: license
scope: super-admin
locale: zh
aliases:
  - License
  - 授权码
  - 许可证
  - License Key 是什么
  - 多少人能用
  - 用户上限
  - 终端授权
  - 怎么算授权
  - SN 是什么
  - 绑定 MAC
related_tools: []
related_pages: []
prerequisites:
  - 需要系统管理员权限才能查看
  - 仅超级管理员能保存 License
negative:
  - 当前本地认证构建不校验官方 License，不限制用户人数
  - 官方 License 原文无法在本地认证构建中解析或保存
  - 旧 doo.so 登录 Token 不兼容，升级后需要重新登录
last_verified: v1.13.0
---

# License Key 是什么

## 定义
License Key 是 DooTask 终端的授权凭证，决定一个部署允许多少注册用户、绑定哪台机器、有效期到何时。它是一段加密字符串，由官方根据「终端 SN + MAC + 人数 + 过期时间」签发。

后端通过 `api/system/license` 接口读写，存储在主程序根目录的 License 文件中（由 `Doo::licenseSave/licenseContent` 管理）。

## 当前构建：本地认证

当前分支已移除 `doo.so` / FFI 依赖，改用纯 PHP 本地认证（`App\Module\LocalAuth`）。`Doo::license()` 返回 `mode=local`、`people=0`（无限制）、`expired_at=null`，注册和登录不再受官方 License 或 3 人上限约束。现有账号密码哈希保持兼容，升级后旧登录 Token 需要重新登录。

## 关键属性

- **license（content）** — License 原文字符串（本地认证模式下可为空）
- **info.mode** — `local` 表示本地认证模式
- **info.people** — 允许的最大用户数；本地认证固定为 0（无限制）
- **info.sn** — 授权绑定的终端 SN
- **info.mac** — 授权允许的 MAC 列表（数组）
- **info.expired_at** — 过期时间（字符串，空字符串/0 表示永久）
- **doo_sn / doo_version** — 当前终端的 SN 与主程序版本
- **macs** — 当前服务器实际网卡 MAC 列表
- **user_count** — 当前非机器人、未禁用的活跃用户数

## 与其他概念的关系

- **本地认证**：`mode=local` 时 `people=0` 表示无限制，不校验官方 License 的 SN / MAC / 过期时间
- **用户数展示**：`user_count` 仅用于展示，不再触发人数上限
- **官方模式说明**：上游官方 `doo.so` 模式才会出现 SN / MAC / 过期 / 人数超限校验

## 使用场景
- 管理后台「License」页显示本地认证与无限制人数；无需申请或导入官方 License
- 官方 License 模式说明：见 [[license.howto]]、[[license.expire.faq]]
