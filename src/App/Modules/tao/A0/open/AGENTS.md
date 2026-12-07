# AGENTS.md — tao / A0 / open 开放平台模块

本文件供 AI 编码代理理解 `A0/open` 模块。层级：仓库 `AGENTS.md` > `src/App/Modules/tao/AGENTS.md`（若有）> 本文件。

## 定位与边界

开放平台接入模块，负责：

- 第三方账号登录/绑定：微信公众号网页授权、小程序、微信开放平台**移动应用（App）**、抖音小程序
- 微信支付：JSAPI（公众号网页）、小程序、APP 三种场景的下单/回调/退款/查询
- 商户、应用、用户绑定关系、订单的持久化与后台管理

路由前缀：`tao.open`（例：`tao.open/weixin.mini/code2session`、`tao.open/app.pay/prepay`）。

代码根在 `src/`；EasyWeChat **不在 vendor**，而是 `src/App/Modules/tao/sdk/easywechat.phar`（6.17.5），由 `SdkHelper::easyWechat()` 按需加载。不要 `composer require` 覆盖。

## 目录地图

```text
A0/open/
  AGENTS.md                       # 本文件
  BaseOpenMiniController.php      # 小程序/开放接口基类：getAppid/getMchid/getNextId/getLimit/mustGetPlatform
  BaseOpenAppController.php       # App 接口基类：强制 App Token 适配器（不依赖 kind=app 参数）
  Controllers/
    AuthController.php            # open 根：puid 登录、账号密码登录（验证码）
    UserController.php            # open 根：用户资料、退出登录
    admin/                        # 后台管理：App / Config / Mch / Order / Goods（多 App 多 SKU）
    weixin/
      AuthController.php          # 公众号 OAuth 跳转与回调
      MiniController.php          # 小程序 code2Session、小程序码
      OfficialController.php      # 公众号消息/事件接入
      AppController.php           # 开放平台移动应用 App 微信登录
    app/PayController.php         # APP 微信支付：prepay / query / notify
    demo/PayController.php        # JSAPI 支付示例
  ExtendControllers/              # 订单、支付扩展控制器
  Helper/
    ApplicationHelper.php         # getOfficial / getMini / getPay（EasyWeChat 实例工厂）
    MiniAppHelper.php             # code2Session（微信小程序 / 抖音）
    WechatAppHelper.php           # App 登录：code → sns/oauth2/access_token（可注入 HttpClient）
    WechatHelper.php              # 微信浏览器判断、跳转、二维码
    TiktokHelper.php              # 抖音开放接口
    OpenUrlHelper.php             # moduleUrl / notifyDemoURL / appNotifyURL / refundNotifyDemoURL
    WepayHelper.php               # prepay / appPrepay / notify / refundNotify
    Libs/WepayServer.php          # 与微信支付 API 交互（下单/通知/退款/查询/关单）
    Libs/WepayServerInterface.php # 可 mock 的支付服务接口
    Libs/PayCertHelper.php        # 证书目录 PATH_STORAGE_DATA.'pay/'
    Libs/CertSecretHelper.php     # 证书加密存储
    wepay/AbstractWepay.php       # 下单/通知公共基类（setWechatServer 注入 mock）
    wepay/Prepay.php              # JSAPI / 小程序下单
    wepay/AppPrepay.php           # APP 下单（/v3/pay/transactions/app）
    wepay/Notify.php              # 支付结果通知处理
    wepay/RefundNotify.php        # 退款通知
    sdk/easytiktok/               # 抖音 SDK
  Models/                         # OpenApp / OpenMch / OpenOrder / OpenConfig / OpenGoods / OpenUserOpenid / OpenUserUnionid / OpenUserWork
  Service/                        # OpenAppService / OpenUserService / OpenOrderService / OpenMchService / OpenConfigService / OpenGoodsService
  Logic/WepayOrderLogic.php       # 订单状态推进、查询、退款
  views/layui/                    # 后台页面（app/config/mch/order）与 demo 支付页
  （常量位于 tao/Data/UserBindPlatform.php） # 平台/应用类型常量与映射
```

测试目录：`src/App/Modules/tao/tests/PHPUnit/A0/open/`（含 `TEST_PLAN.md`）。

## 路由与认证约定

- 路由格式 `tao.open/<目录>.<控制器>/<action>`；目录即子命名空间，如 `weixin/MiniController.php` → `tao.open/weixin.mini`。
- 对外接口必须声明 `$openActions`（`[]` 默认拒绝；`'*'` 全部开放；数组白名单）。新增对外 action 时同时更新它。
- `getAppid()` 从 query 取 appid，并校验「已配置且启用」；所有开放接口都应复用它，避免任意 appid 探测。
- 登录适配器：
  - 普通 App/Open 接口按请求自动选择，客户端需传 `data=jsonbody` 或 `kind=app`（或带 `Authorization` 头）才会走 App Token；仅 JSON Content-Type 不够。
  - **新增纯 App 接口请继承 `BaseOpenAppController`**，它在 `initialize()` 里按 `Config::authAdapter()` 强制设为 `LoginAppAuthAdapter` / `LoginAppDbAuthAdapter`。
- Token 通过 `tryGetLoginAuth()->getAdapter()->saveUser($user, ['EX' => $ttl])` 签发，`ttl` 取 `Config::appAuthTokenTtl()`。

## 配置与数据

| 表 | 作用 | 关键字段 |
|---|---|---|
| `tao_open_app` | 开放平台应用 | `platform`（1 微信/2 抖音）、`kind`、`appid`、`secret`、`status` |
| `tao_open_mch` | 微信支付商户 | `mchid`、证书文件名、`secret_key`（APIv3 key 本身，非文件）、`pubkey_id` |
| `tao_open_config` | 公共配置 | `pay_mchid`（默认商户号）、`proxy_origin`（对外域名）、`gzh_appid`、`web_appid` |
| `tao_open_order` | 支付订单 | `trade_type`（1 JSAPI/2 Mini/3 APP）、`status`、`response`、`out_trade_no` |
| `tao_open_goods` | 多 App 多 SKU 商品 | `appid` + `product_id`、`amount`（分）、`period`、`status` |
| `tao_open_user_openid` / `tao_open_user_unionid` | 用户绑定关系 | `appid`、`openid`、`unionid`、`user_id` |

`kind` 取值来自 `UserBindPlatform::MapAppKinds`：`gzh/dyh/fwh/web/mini/work/app`。**新增 kind 必须同时改三处**：`UserBindPlatform` 常量 + Map、`OpenAppService::kindCompare/isXxx`、`OpenApp::beforeValidation()` 的校验由 Map 自动覆盖。

证书文件保存在 `PATH_STORAGE_DATA . 'pay/'`，数据库只存 `md5_file()` 文件名；`private_key` / `certificate` / `platform_cert` / `pubkey` 是文件，`secret_key` 是 APIv3 key 字符串。`OpenAppService` 和 `OpenConfigService` 用 `AppService::cache()` 缓存（键 `tao_open_app` / `tao_open_config`），直接改库后需调用 `findCache()` 刷新。

## 关键业务流

### 微信登录

| 场景 | 入口 | 服务端调用 |
|---|---|---|
| 公众号网页授权 | `weixin.auth` → `code` | EasyWeChat OAuth `userFromCode` |
| 小程序 | `weixin.mini/code2session` | `MiniAppHelper::code2Session()` → `/sns/jscode2session` |
| **开放平台 App** | `weixin.app/login` | `WechatAppHelper::code2Session()` → `/sns/oauth2/access_token` |
| 抖音小程序 | `weixin.mini/code2session`（platform=tt） | 抖音 `jscode2session` |

### Google 登录 / 绑定微信 / 通用商品

- `auth/google`：校验 Google ID Token（`GoogleAuthHelper`，经 `google_proxy`）→ 按 gmail 绑定查用户，再按邮箱自动绑定，最后创建 → 复用 App Token
- `auth/bind-wechat`：已登录用户提交微信 code → 绑定到当前用户；微信 openid/unionid 属于其他用户时报错
- `goods/list`（`tao.open/goods/list`）：通用商品列表，按 appid 隔离，必须登录
- `app.pay/google`：Google Play 订阅校验并写入 `tao_open_order`（channel=3），同时保存 `purchase_token` 供 RTDN 定位
- `app.pay/google-notify`：Google Play RTDN（Pub/Sub 推送）：
  - 推送地址：`https://<域名>/api/m/tao.open/app.pay/google-notify?appid=<appid>&token=<rtdn_secret>`
  - `rtdn_secret` 配在 `config.php` 的 `androidapp.apps[appid]['rtdn_secret']`（或全局 `androidapp.rtdn_secret`）
  - 推送鉴权（OIDC）：`rtdn_oidc=true` 时校验 `Authorization: Bearer <JWT>`（Google JWKS 经 `google_proxy` 获取并缓存 1h）；`rtdn_oidc_audience` 填推送地址、`rtdn_oidc_email` 填推送服务账号
  - 续费/恢复/宽限期：重新校验并更新订单 `expires_at`；REVOKED / voidedPurchase：标记退款，恢复购买时跳过；EXPIRED：到期时间置为当前
  - 配置在 `config.php` 的 `androidapp`：service_account、google_proxy、google_proxy_password、`apps[appid]`（package_name / Google client ids / mchid / rtdn_secret / rtdn_oidc*）

统一走 `OpenUserService::save($app, $data, $userInfo)` 注册/更新用户，再签发 App Token。

### 商品与定价（多 App / 多 SKU）

- `OpenGoods` / `OpenGoodsService`：一个 `appid` 可配多个 `product_id`，`products(appid)` 只读 `status=1`，`mustGet(appid, product_id)` 用于下单定价；数据量小，**不做缓存**，改价立即生效。
- 后台 `admin/goods` 维护商品；同 appid 下 `product_id` 不允许重复（在 `beforeModelSave` 校验，软删除记录不参与）。
- 对 App 的商品列表：新客户端统一使用 `tao.open/goods/list`（`GoodsController`，必须登录）；`book/open.vip/products`（`book/Controllers/open/VipController.php`）为旧版客户端兼容保留，确认旧版本归零后可删除并移除 `book` 模块。
- `app.pay/prepay` 只收 `product_id`，金额与描述由服务端解析，**禁止客户端传 amount**。

### 微信支付

- `WepayServer` 是唯一与微信支付 API 交互的实现，所有调用都应通过 `WepayServerInterface` 以便测试注入。
- JSAPI / 小程序：`Prepay` + `WepayServer::prepay()`（`/v3/pay/transactions/jsapi`）+ `repay()`（`buildBridgeConfig`）。
- APP：`AppPrepay` + `WepayServer::appPrepay()`（`/v3/pay/transactions/app`）+ `appPayParams()`（`buildAppConfig`，`package=Sign=WXPay`，RSA-SHA256 签名）。
  - **APP 下单不能带 `payer.openid`**，openid 由微信在支付时获取。
- 回调统一由 `WepayHelper::notify(...)->response()` → `Notify::handlePaid()` → `WepayOrderLogic::payResponse($data, true)` 推进订单状态。
- 客户端**不能只凭支付界面返回判断成功**，App 应调用 `app.pay/query` 主动查单确认。
- `notify_url` 必须公网可达的 HTTPS；`OpenUrlHelper` 在 `proxy_origin` 为空时取当前请求域名，部署在反向代理后需配置 `proxy_origin`。

## 测试

测试未登记在 `src/phpunit.xml` 的 testsuite 中（该文件只含 phax/traits/demo），需显式指定路径：

```bash
cd src
vendor\bin\phpunit -c phpunit.xml App/Modules/tao/tests/PHPUnit/A0/open
# 当前：OK (96 tests, 218 assertions)
```

约定：

- 控制器测试用 `MyTestControllerHelper` / `MyTestTaoControllerHelper`；需要 DB 的用例跑在 `phalcon-admin-test` 库。
- 外部 HTTP 一律 mock，不连真实微信：`WechatAppHelper` 构造可注入 `HttpClientInterface`；支付用 `WepayServerInterface` + `Mockery`。
- mock EasyWeChat 类前先 `SdkHelper::easyWechat()`（类在 phar 中）；`getClient()` 的 mock 必须返回 `AccessTokenAwareClient`，`get()` 返回 `EasyWeChat\Kernel\HttpClient\Response`，否则触发返回类型 TypeError。
- 详细分层策略见 `src/App/Modules/tao/tests/PHPUnit/A0/open/TEST_PLAN.md`。

## 反模式 / 注意事项

1. 新增开放接口忘记声明 `$openActions` → 接口被 RBAC 拦截。
2. 用 `new WepayServer()` 直接调用 → 无法注入 mock；应走 `WepayServerInterface` / `setWechatServer()`。
3. 修改 `OpenApp`/`OpenMch` 后忘记刷新 `AppService::cache()` → 读到旧配置。
4. APP 下单带 `payer` → 微信接口报错；APP 签名套用 JSAPI 的 `buildBridgeConfig` → 参数名不对（`appid/partnerid/prepayid/package=Sign=WXPay/noncestr/timestamp/sign`）。
5. 把 `secret_key` 当证书文件拼进 `PayCertHelper::dir()` → 它是 APIv3 key 字符串。
6. 支付成功后不落 `OpenOrder` 状态就发货 → 以 `WepayOrderLogic::payResponse()` 的落库结果为准。
7. 通过 composer 另装 EasyWeChat 覆盖版本 → 本模块绑定 phar 内的 6.17.5 API。

## 新增功能检查清单

- [ ] 明确场景属于公众号 / 小程序 / App / 抖音，选对基类与 Helper
- [ ] 新增开放 action 更新 `$openActions`
- [ ] App 接口继承 `BaseOpenAppController`（或显式设置 App 适配器）
- [ ] appid 通过 `getAppid()` 获取并校验 `kind`
- [ ] 新增应用类型同步 `UserBindPlatform`、`OpenAppService::kindCompare`
- [ ] 支付区分 `trade_type`，APP 用 `AppPrepay`，回调地址公网可达
- [ ] 新增 SKU 在 `admin/goods` 按 appid 配置；下单只传 `product_id`，金额服务端解析
- [ ] 所有微信 API 调用可 mock，补 `tests/PHPUnit/A0/open/` 对应用例
- [ ] `php -l` 语法检查 + `vendor\bin\phpunit -c phpunit.xml App/Modules/tao/tests/PHPUnit/A0/open`
