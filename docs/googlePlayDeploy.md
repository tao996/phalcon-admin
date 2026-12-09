# jbook 正式环境部署文档

> 适用：`phalcon-admin` 服务端（PHP/Phalcon）+ jbook Flutter App（Google Play / 微信渠道）
> 本文档随代码提交；所有密钥/口令以占位符表示，真实值放在服务器 `config.php` 与 `storage/data/` 中，**不要提交到 git**。
> 最近更新：2026-12-07

---

## 0. 本次上线包含的变更

| 变更 | 说明 |
|---|---|
| Google 登录 | `tao.open/auth/google`，服务端校验 Google ID Token |
| 微信绑定 | `tao.open/auth/bind-wechat`，登录用户绑定微信 |
| 通用商品 | `tao.open/goods/list`，按 appid 隔离 |
| Google Play 下单 | `tao.open/app.pay/google`，写入 `tao_open_order`（channel=3）并保存 `purchase_token` |
| 恢复购买 | `tao.open/app.pay/restore`，返回订单与 `expires_at` |
| RTDN | `tao.open/app.pay/google-notify`，处理续费 / 退款 / 过期，支持 Pub/Sub OIDC 校验 |
| 数据库 | `tao_open_order` 新增 `purchase_token` 列 + 索引（migration `1.0.2`） |

---

## 1. 服务器要求

- PHP **8.3+**（代码使用 typed class constants，建议 8.4/8.5）
- 扩展：`openssl`、`curl`、`json`、`mbstring`、`pdo_mysql`、`redis`、`phalcon` 5.x
- MySQL **8.0+**（`tao_open_order.metadata` 为 JSON 列）
- Redis 5+
- Nginx + **公网 HTTPS**（Google 登录校验、Pub/Sub 推送都要求公网可达）
- `storage/` 目录可写；出站访问 Google 需经代理（`google_proxy`）

---

## 2. 代码部署

```bash
cd /path/to/phalcon-admin/src
git pull origin main

# 如服务器未安装 vendor
composer install --no-dev --optimize-autoloader

# 目录权限（按实际运行用户调整）
chown -R www-data:www-data storage
chmod -R 775 storage
```

> 注意：本次服务端新增了 `App/Modules/tao/A0/open/Helper/GoogleRtdnHelper.php`、
> `data/migration/1.0.2/`，部署后需执行第 4 节的迁移与元数据刷新。

---

## 3. 配置文件（`src/config/config.php`）

`config.php` 已被 `.gitignore` 忽略，**每个环境手工维护**。以下为本次相关的完整片段：

```php
$data['database']['stores']['mysql']['host']     = '127.0.0.1';
$data['database']['stores']['mysql']['dbname']   = '<生产库名>';
$data['database']['stores']['mysql']['username'] = '<用户>';
$data['database']['stores']['mysql']['password'] = '<密码>';

$data['redis']['host']     = '127.0.0.1';
$data['redis']['auth']     = '<Redis 密码>';
$data['redis']['index']    = 0;

$data['app']['modules'] = [
    'tao',
    // 'yihe' => [], 'today', 'demo',
    'book', // 旧版 App 仍调用 book/open.vip/products 时保留，见第 12 节
];

$data['androidapp'] = [
    // 服务账号（Google Play Developer API），文件放 storage/data/，权限 600
    'service_account' => 'storage/data/jbook-revenuecat-api.json',

    // 访问 Google API 的代理
    'google_proxy'          => env('GOOGLE_PROXY', 'https://<代理域名>/<路径>/'),
    'google_proxy_password' => env('GOOGLE_PROXY_PASSWORD', '<代理口令>'),
    'google_proxy_header'   => 'dspassword',

    'apps' => [
        'wx5cafcf44cbde0db9' => [
            'name'        => 'jbook',
            'package_name' => 'cn.gu19.jbook',

            // Google OAuth（Android / Web）
            'google_android_client_id'  => env('GOOGLE_ANDROID_CLIENT_ID_JBOOK', '<android-client-id>.apps.googleusercontent.com'),
            'google_web_client_id'      => env('GOOGLE_WEB_CLIENT_ID_JBOOK', '<web-client-id>.apps.googleusercontent.com'),
            'google_web_client_secret'  => env('GOOGLE_WEB_CLIENT_SECRET_JBOOK', '<web-client-secret>'),

            // 微信支付商户号
            'mchid' => '1584129731',

            // RTDN 推送校验（URL token）
            'rtdn_secret' => env('GOOGLE_RTDN_SECRET_JBOOK', '<32位随机串>'),

            // RTDN OIDC 校验（Pub/Sub 推送身份验证）
            'rtdn_oidc'          => env('GOOGLE_RTDN_OIDC_JBOOK', true),
            'rtdn_oidc_audience' => env(
                'GOOGLE_RTDN_OIDC_AUDIENCE_JBOOK',
                'https://<正式域名>/api/m/tao.open/app.pay/google-notify?appid=wx5cafcf44cbde0db9&token=<rtdn_secret>'
            ),
            'rtdn_oidc_email'    => env(
                'GOOGLE_RTDN_OIDC_EMAIL_JBOOK',
                'revenuecat-api@jbook-backend.iam.gserviceaccount.com'
            ),

            // Google Play 订阅的基础方案白名单
            'play_store' => [
                'jbook_pro' => ['plan-7d', 'plan-1m', 'plan-1y'],
            ],
        ],
    ],
];
```

> 同时确认数据库 `tao_open_app` 中 `wx5cafcf44cbde0db9` 的 `secret` 是微信开放平台正确的 AppSecret（微信登录依赖它）。
> 微信支付相关表：`tao_open_mch`（id=5 的 `done=1`）。

---

## 4. 数据库迁移

```bash
cd /path/to/phalcon-admin/src

# 查看待执行版本
php artisan migration l --m=tao

# 执行迁移（会把版本推进到 1.0.2）
php artisan migration r --m=tao

# 刷新模型元数据（新增 purchase_token 后必须执行，否则 ORM 不识别新列）
php artisan metadata
```

如不使用 migration 工具，可手工执行（二选一，**不要重复执行**）：

```sql
ALTER TABLE tao_open_order
  ADD COLUMN purchase_token VARCHAR(255) NOT NULL DEFAULT '' AFTER transaction_id,
  ADD INDEX idx_purchase_token (purchase_token);
```

迁移后自检：

```sql
SHOW COLUMNS FROM tao_open_order LIKE 'purchase_token'; -- 应存在
SHOW INDEX FROM tao_open_order WHERE Key_name = 'idx_purchase_token'; -- 应存在
```

新库还需要 `tao_open_goods`（商品表）等基础表，执行 `php artisan migration r` 会一并创建。
Google Play 商品价格以 Google 为准，`tao_open_goods` 中没有 `jbook_pro` 时订单金额记 0，不影响权益发放。

---

## 5. Google Cloud 配置

1. **OAuth 客户端**
   - Android 客户端（包名 `cn.gu19.jbook`）登记签名 SHA-1：
     - 上传密钥：`BB:A0:5D:9A:57:4E:6D:8F:7A:D1:24:9F:81:70:B4:07:B7:C8:24:1A`
     - Play 旧签名（存量安装包）：`D0:B5:E1:A7:33:28:E8:F3:B6:0D:04:DC:E5:B0:F2:73:93:73:31:F0`
   - Web 客户端：作为 App 的 `serverClientId`，ID 填到 `config.php`
2. **服务账号**：`revenuecat-api@jbook-backend.iam.gserviceaccount.com`
   - 在 Google Cloud 启用 **Google Play Android Developer API**
   - JSON 密钥放到服务器 `storage/data/jbook-revenuecat-api.json`，`chmod 600`
3. **Pub/Sub**
   - 创建主题，如 `jbook-play-rtdn`
   - 创建**推送**订阅，端点：
     `https://<正式域名>/api/m/tao.open/app.pay/google-notify?appid=wx5cafcf44cbde0db9&token=<rtdn_secret>`
   - 启用推送身份验证，服务账号选 `revenuecat-api@jbook-backend.iam.gserviceaccount.com`
   - 确认主题已授权 Play Console 发布

> 服务端通过 `google_proxy` 拉取 Google 公钥（`oauth2/v3/certs`）并缓存 Redis 1 小时；
> 代理不可用时 OIDC 校验会失败，请确保代理稳定。

---

## 6. Google Play Console 配置

1. **订阅商品**：`jbook_pro`，基础方案 `plan-7d` / `plan-1m` / `plan-1y`，状态为有效
2. **实时开发者通知**：填写主题 `jbook-play-rtdn`，勾选「订阅」「作废的购买交易」「一次性商品」
3. **测试人员**：设置 → 许可测试，加入测试 Google 账号
4. **应用签名**：已切换为上传密钥（`CN=lvshutao`），后续上传 AAB 需使用同一 `key.jks`
5. **内部测试**：上传 AAB、发布，并用测试账号从 Play 安装（真支付/订阅必须走 Play 安装）

> 微信开放平台「移动应用」的签名 MD5 与上传密钥一致：
> `e1266ccb95babf1149f771abf122095c`，无需修改。

---

## 7. Flutter App 构建

**Google Play 渠道**

```bash
cd projects/jbook
flutter build appbundle --release \
  --dart-define=APP_CHANNEL=google \
  --dart-define=PAYMENT_PROVIDER=googlePlay \
  --dart-define=API_BASE_URL=https://<正式域名>/api/m/ \
  --dart-define=GOOGLE_SERVER_CLIENT_ID=<web-client-id>.apps.googleusercontent.com
```

**国内渠道（微信支付）**

```bash
flutter build apk --release \
  --dart-define=APP_CHANNEL=cn \
  --dart-define=PAYMENT_PROVIDER=wechat \
  --dart-define=API_BASE_URL=https://<正式域名>/api/m/ \
  --dart-define=WECHAT_APP_ID=wx5cafcf44cbde0db9
```

- 版本号在 `pubspec.yaml` 的 `version:`（`1.0.5+3` = versionName+versionCode），每次上架递增
- 签名配置：`android/key.properties`（不进 git）+ `android/app/key.jks`
- Android 12+ 需要 `minSdk` 满足依赖要求（当前 32）

---

## 8. 部署后验证清单

### 8.1 接口连通

```bash
BASE=https://<正式域名>/api/m
APPID=wx5cafcf44cbde0db9

# 未登录访问商品 → 应返回未登录业务错误（说明路由/鉴权生效）
curl -s "$BASE/tao.open/goods/list?appid=$APPID"

# RTDN：错误 token → 校验失败
curl -s -X POST "$BASE/tao.open/app.pay/google-notify?appid=$APPID&token=bad" \
  -H 'Content-Type: application/json' -d '{"message":{"data":""}}'

# RTDN：正确 token 但无 Authorization → OIDC 缺失
curl -s -X POST "$BASE/tao.open/app.pay/google-notify?appid=$APPID&token=<rtdn_secret>" \
  -H 'Content-Type: application/json' -d '{"message":{"data":""}}'
```

### 8.2 Google / RTDN

1. Play Console「发送测试通知」→ `storage/logs/app_YYYYMM.log` 出现 `Google RTDN 测试通知` 且无异常
2. 真机（Play 安装包）：
   - Gmail 登录成功，账号页显示「Google 登录」
   - 微信登录后能绑定/显示「已绑定微信」
   - 会员中心出现 `7 天 / 1 个月 / 1 年` 三个方案
   - 购买 `plan-7d` → 服务端 `tao_open_order` 新增记录：`channel=3`、`purchase_token` 非空、`response.expires_at` 有值
   - 退出后微信登录 → 恢复购买成功

### 8.3 日志检查

```bash
tail -f storage/logs/app_$(date +%Y%m).log
# 关注关键字：Google RTDN、Google Play 订阅校验失败、RTDN OIDC
```

Redis 缓存键（异常时可删除重建）：

| Key | 用途 |
|---|---|
| `tao_open_app` | 应用配置缓存（改配置后删除） |
| `tao_google_play_token` | Play 服务账号 access token |
| `tao_google_oidc_certs` | Google OIDC 公钥 |

---

## 9. 回滚方案

- 代码：`git checkout <上一个发布 commit>`，重启 PHP-FPM
- 数据库：`purchase_token` 为新增可空默认列，旧代码不读取，**回滚时无需删列**
- RTDN：可在 Play Console 清空主题或在 Pub/Sub 停用订阅，服务端接口可保留
- OIDC 出问题时：把 `androidapp.apps[appid]['rtdn_oidc']` 置为 `false`（仍保留 URL token 校验）

---

## 10. 安全注意事项

- `config.php`、`storage/data/*.json`、`android/key.properties`、`key.jks` **禁止提交 git**
- 服务账号 JSON 权限 600，仅运行用户可读
- `rtdn_secret` 轮换：同时更新 `config.php` 与 Pub/Sub 推送 URL（否则推送会被拒绝）
- `rtdn_oidc` 保持开启；`rtdn_oidc_email` 与推送服务账号一致
- Play Console / Google Cloud 账号开启两步验证，限制成员权限
- 生产日志不要打印 token / secret（现有 `Logger` 未输出凭证）

---

## 11. 常用接口清单

| 方法 | 路径 | 说明 | 鉴权 |
|---|---|---|---|
| POST | `tao.open/auth/google` | Gmail 登录（ID Token） | 否 |
| POST | `tao.open/auth/bind-wechat` | 绑定微信 | 是 |
| GET | `tao.open/goods/list` | 通用商品列表 | 是 |
| POST | `tao.open/app.pay/google` | Google Play 订阅校验/下单 | 是 |
| POST | `tao.open/app.pay/restore` | 恢复购买 | 是 |
| POST | `tao.open/app.pay/google-notify` | RTDN 推送 | URL token + OIDC |
| POST | `tao.open/app.pay/prepay` | 微信 APP 下单 | 是 |
| POST | `tao.open/app.pay/query` | 微信订单查询 | 是 |

> 所有接口都需带 `appid` 查询参数（`?appid=wx5cafcf44cbde0db9`）。

---

## 附录 A：部署检查表

- [ ] 代码已更新，`vendor` 完整
- [ ] `config.php` 已同步（数据库 / Redis / androidapp / modules）
- [ ] 服务账号 JSON 已上传且权限 600
- [ ] `php artisan migration r --m=tao` 成功
- [ ] `php artisan metadata` 成功
- [ ] `tao_open_app.secret` 是正确微信 AppSecret
- [ ] Google Cloud 已启用 Android Publisher API
- [ ] Pub/Sub 推送订阅 + OIDC 已配置
- [ ] Play Console RTDN 主题已填写
- [ ] 测试通知在日志中出现且无异常
- [ ] 真机 Gmail 登录 / 微信绑定 / 订阅购买 / 恢复购买全部通过
- [ ] 日志、Redis 缓存、订单表已抽查
