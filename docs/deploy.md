# 生产环境部署：让系统 24 小时自己跑

网站本身由 Caddy + PHP-FPM 提供（HTTPS 见 [https.md](https.md)）。下单后的邮件、AI 店长、未付款订单核对、物流跟踪、开发信等，都依赖**队列**和**定时任务**两个后台进程。少了它们，前台看起来正常，但系统其实什么都不会做。

## 0. 一键安装（推荐）

准备一台全新的 **Ubuntu 22.04 或 24.04** 服务器（2 核 4G 起步，美西或新加坡机房），然后按顺序做：

1. **DNS**：在域名服务商那里添加两条 A 记录，都指向服务器的公网 IP：
   - `yourbrand.com`
   - `*.yourbrand.com`（店铺子域名，也包括 `admin.` 和 `stores.`）
2. **安装**：用 SSH 登录服务器，执行：
   ```bash
   curl -fsSL https://raw.githubusercontent.com/jakonwang/lumee/main/deploy/install.sh -o install.sh
   sudo DOMAIN=yourbrand.com EMAIL=you@example.com bash install.sh
   ```
   脚本会自动完成这些事（大约 10–15 分钟）：
   - 安装 PHP 8.2、MySQL、Node 20、Caddy、Supervisor；
   - 拉取代码到 `/var/www/lumee`；
   - 生成生产环境 `.env`，数据库密码随机生成；
   - 执行数据库迁移、打包后台；
   - 配置 HTTPS、队列 worker、定时任务和防火墙。

   最后会运行一次上线检查。脚本可以重复运行，不会覆盖已有的 `.env` 和数据库。
3. **注册**：打开 `https://admin.yourbrand.com`，注册你的店铺。
4. **收款和邮件**：编辑 `/var/www/lumee/backend/.env`：
   - 填正式的收款密钥 `STRIPE_*`、`PAYPAL_*` 或 `AIRWALLEX_*`，以及对应的 webhook 密钥；
   - 填发信服务 `MAIL_*`（Resend、Postmark 或 SES）。

   填完执行 `sudo bash /var/www/lumee/deploy/update.sh` 使配置生效。

以后发布新代码，同样执行：`sudo bash /var/www/lumee/deploy/update.sh`。

随时检查是否可以接真实订单：

```bash
sudo -u www-data php /var/www/lumee/backend/artisan lumee:launch-check
```

它会检查以下几类，最后列出每家店的自检结果。有"✗"的项目没处理完之前，不要开始投广告：
- 生产模式和 HTTPS；
- 域名解析（DNS）；
- 收款是否是正式模式，webhook 是否配好；
- 邮件是否真的能发出；
- 队列和定时任务是否在运行；
- 后台是否已打包。

下面的第 1–3 节是手动安装时的分步说明，用一键安装的话可以跳过。

## 1. 队列 worker（Supervisor 守护，崩溃自动重启）

```bash
sudo apt install supervisor
sudo cp deploy/supervisor-lumee.conf /etc/supervisor/conf.d/lumee.conf   # 先改路径和用户
sudo supervisorctl reread && sudo supervisorctl update
sudo supervisorctl status          # 应看到 lumee-queue_00..02 RUNNING
```

`.env` 里保留 `DB_QUEUE_RETRY_AFTER=3600`。这个值必须大于最长任务的超时时间（获客搜索 3000 秒），否则长任务会被重复执行。

每次发布新代码后执行 `php artisan queue:restart`。

## 2. 定时任务（cron）

```bash
sudo cp deploy/cron-lumee /etc/cron.d/lumee   # 先改路径和用户
```

## 3. 健康检查

在服务器上执行：

```bash
curl -s http://127.0.0.1:8080/internal/health
```

返回 `"ok": true` 表示定时任务和队列 worker 都在运行（心跳在 5 分钟以内）。返回 503 时，`problems` 字段会写明是哪一个停了。

外部监控（如 UptimeRobot，免费）请访问 `https://<平台域名>/internal/health?token=<LUMEE_TLS_ASK_TOKEN>`。需要先把 Caddyfile 中 `respond /internal/* 404` 改成只拦截 `/internal/tls/*`。

## 4. 自检和告警（自动运行）

`lumee:doctor` 每小时检查每家店，后台首页的「上线自检」卡片显示最新一次的结果。检查内容：
- 能不能收款，邮件是否真的发出；
- 在售商品数量、售罄商品、低于毛利底线的商品；
- 定时任务和队列是否在运行，有没有失败的后台任务；
- AI Key 和 AI 预算；
- 浏览器采集插件是否在线。

卡住超过 45 分钟的 AI 店长运行会被自动清理。每日计划或每周复盘失败后，下一小时会自动重试，最多 3 次。
"必须处理"类的问题会发邮件给店主，同一个问题每天最多发一封。

也可以手动运行：`php artisan lumee:doctor --store=<店铺ID>`

## 5. 上线自检清单

- [ ] `supervisorctl status` 全部 RUNNING，`/internal/health` 返回 ok
- [ ] 支付网关后台已配置 webhook，并用真实小额订单走通“下单 → 已付款 → 邮件 → 退款”
- [ ] `MAIL_MAILER` 不是 `log`
- [ ] 采集 › 定价规则 至少有一条（新店会自动创建“默认加价：成本 × 3 + 2，尾数 .99”）

未付款订单在 24 小时后才会取消，取消前会先向 Stripe / PayPal / Airwallex / Razorpay 查询一次付款状态。如果其实已经付款，会改为标记已付款；如果接口暂时连不上，就等下一小时再查。所以 webhook 漏掉，也不会把已付款的订单取消。
