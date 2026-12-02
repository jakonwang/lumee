# Lumée 全自动盈利作战方案

> 依据：三份只读代码审计（autopilot / first-order / profit-cost），日期 2026-12-02。所有结论都对应到代码文件。标"未验证"的项目在仓库里无法确认，例如线上环境、第三方计费档位、实际 token 花费。流量和转化数字是行业经验假设，不是系统数据。

---

## 1. 一句话结论与现实预期

**结论：Lumée 的"AI 店长"骨架已经搭好，有预算、权限和撤销机制。但目前还不能放手让它跑。** 原因有四个：
- 有几个阻断问题会让"全自动"变成"自动亏钱"或"自动丢单"：成本价上架、库存默认 0、已付款订单可能被自动取消。
- 生产环境没有守护进程，也没有告警。
- 每小时一次的 Opus 运行在月中就把预算花光。
- 利润无法度量。

所以第一步是修这些阻断项，并把部署和收款打通，然后用约 14 天、小额付费流量去拿首单。

**现实预期（要诚实）：**
- 全自动不等于零投入。系统能自动做日常运营：上架、SEO、调价建议、弃单召回、物流跟踪、异常巡检。下面这些事永远需要店主本人：
  - **开户与 KYC**：Stripe（中国大陆主体通常不能直接开，需要香港或美国公司，或改用 Airwallex）、PayPal live、发信服务、Google Merchant Center、Search Console、17TRACK Key、1688 开放平台。
  - **花钱的决定**：购买域名和 VPS、给广告账户充值、批准广告日预算、批准采购单。代码里广告区域默认关闭（areas.ads=false），AI 只能给建议。
  - **法律合规**：政策页如实写明发货地和时效（7–12 个工作日）、退货条款；开发信要符合 CAN-SPAM/GDPR；排查商品图片侵权。
  - **人工介入点**：采集插件需要店主浏览器在线并已登录，遇到验证码要人处理；首批订单要店主到供应商处手动下单，回填物流单号。
- 首单时间：14 天是有条件的目标。前提是第 1–3 天完成基建和收款，并且第 6–14 天投入约 $70–100 广告费。只靠 SEO 和开发信，通常需要 2–4 个月。
- "睡后收入"要在出现 hot 商品、有评价、复购流程跑起来之后才可能实现，现实时间是 2–3 个月以后。

---

## 2. 现状盘点

### 已具备

| 领域 | 能力 | 证据 |
|---|---|---|
| AI 店长调度 | 每小时、每日、每周运行；检查是否启用、Claude Key、月预算；防止重复运行；过期审批自动作废 | backend/routes/console.php、backend/app/Console/Commands/RunStoreOperators.php |
| AI 店长执行 | 工具循环，每轮和每月有美元预算（默认每次 $2、每月 $40）；快照包含近 7 天对比、KPI、记忆、被拒审批；使用 prompt caching（ephemeral，5 分钟） | backend/app/Operator/Operator.php |
| 护栏 | 每日上限（上架 5、下架 3、改价 10 等）；min_margin_pct 40、单次改价 ≤15%、折扣 ≤30%、采购单 ≤2000；可选 auto/approve/off 三种权限；7 天内可撤销 | OperatorSettings.php、Tools.php call()、Toolkit/Pricing.php check() |
| KPI 雏形 | 营收、订单、转化、客单价、ROAS 的周/月目标，并判断 on_track | backend/app/Operator/Memory.php |
| 选品 | 插件自动搜 1688/Temu/SHEIN/AliExpress；采集后进审核池，AI 改写并做风险检查；卡住的任务自动回收 | backend/app/Collect/Sourcing.php、Pipeline.php、Publisher.php、extension/background.js |
| 测款 | hot/cold 判定、市场匹配 | lumee:test-and-learn、lumee:market-fit |
| 收款 | Stripe/PayPal/Airwallex/Razorpay/COD/银行转账，各自有 webhook 路由 | backend/app/Payments/GatewayRegistry.php、routes/web.php |
| 开店即可接单 | 默认运费区、四个政策页 | backend/app/Services/StoreProvisioner.php |
| 转化与复购 | 信任条、预计到达时间、评价邀请、弃单召回、邮件流程、会员积分、联盟和达人 | Marketing/Flows.php、CheckoutRecovery.php、Reviews、Loyalty、Affiliates.php、Creators.php |
| 流量 | Google/Meta/TikTok 商品 feed、sitemap、SEO 落地页、像素与服务端事件 | FeedController.php、Marketing/SeoPages.php、Tracking.php、ServerEvents.php |
| 获客 | 线索雷达、开发信序列、退信识别、退订 | app/LeadFinder、app/Outreach、ReplyChecker.php |
| 品牌 | BrandKit（定位、语气、禁用词、图片规范） | backend/app/Content/BrandKit.php |
| HTTPS | Caddy on-demand TLS | deploy/Caddyfile、docs/https.md |

### 关键缺口（按严重度排序）

| # | 缺口 | 后果 | 证据 | 工作量 |
|---|---|---|---|---|
| 1 | 没有 PricingRule 时 **price = cost**；新店不建默认规则；publish() 不检查毛利 | 零毛利或亏本上架 | Collect/Pricing.php:31-38、Tools.php publish() | S |
| 2 | AI 上架商品**库存默认 0**，前台显示售罄 | 有流量也下不了单 | Publisher.php:59/74、CartService.php:131（Temu/SHEIN 是否解析不到库存：未逐站验证） | S |
| 3 | ExpireUnpaidOrders 24 小时后**不向网关核实就取消** pending 订单 | webhook 配错时，真实付款的订单会被取消 | Console/Commands/ExpireUnpaidOrders.php、StripeGateway | S |
| 4 | deploy/ 里只有 Caddyfile，**没有 supervisor 和 cron** | 生产环境里队列和调度器都不运行 | deploy/、README | S–M |
| 5 | 队列 retry_after 90 秒，远小于长作业的 timeout（1200–3000 秒） | 任务重复执行，或被误判失败 | config/queue.php、RunOperator、RunLeadSearch | S |
| 6 | **没有告警**，也没有自愈：RunOperator tries=1，没有熔断，没有 Queue::failing 监听 | 静默停摆，店主不知道 | RunStoreOperators、RunOperator.php | M |
| 7 | 每小时运行全用 Opus，并带上全部约 55 个工具定义；hourly 和 daily 共用每月 $40 | 估计第 8–15 天预算用完，daily 和 weekly 全部被跳过（估算，未验证） | Operator.php PRICE/MODES、LeadAi.php:23 | S |
| 8 | 所有 AI 调用都用 claude-opus-5-5；LeadAi::json() **不记账**；前台导购没有每日上限 | 真实账单高于后台显示，可能被刷 | LeadAi.php、routes/web.php:86 | S–M |
| 9 | **利润不可度量**：margin KPI 返回 null；订单不存成本；毛利只算采购价（漏掉运费、支付费、广告、退货） | 无法实现"利润最大化" | Memory::actual()、Pricing::margin()（order_items 有没有成本字段：仅 grep 推断） | M |
| 10 | 目标只是自由文本，没有"拆解→度量→调整"的代码闭环 | 自治靠 LLM 发挥，不可复现 | OperatorSettings.goals、Memory.php | L |
| 11 | 付款后不生成代发采购任务；订单页看不到来源链接 | 首单履约全靠手工，容易超出 3 天 SLA | ProductSource 只在 app/Collect 中使用 | M |
| 12 | 自动生成划线价（compare_multiplier），和提示词"不得虚构原价"矛盾 | FTC、欧盟 Omnibus 合规风险，GMC 可能拒登 | Collect/Pricing.php | S |
| 13 | 没有上线就绪自检（支付、发信、定价规则、库存、心跳） | 系统空转 | admin/ 中 grep 不到 checklist | S–M |
| 14 | 不监控供应商下架或涨价 | 接单后无货可发，或亏本 | 未找到 source_url 复查（未完全验证） | M |
| 15 | 选品依赖店主浏览器在线 | 睡着时不会选品 | Sourcing.php、ONLINE_MINUTES=20 | M（需店主配合） |
| 16 | 品类没有白名单；开发信写死"We are a manufacturer"；BrandKit 默认为空 | 店铺容易变成杂货铺，品牌口吻错位 | LeadAi.php、BrandKit.php | M |
| 17 | Places 请求字段过多；SerpApi 没有缓存和配额 | 第三方 API 费用偏高（计费档位未验证） | GooglePlacesSource、Research/SerpApi.php | S |

---

## 3. 北极星目标与 KPI 体系

**北极星指标：月贡献利润（USD）**

贡献利润 = 营收 − 落地成本（采购价 + 国内运费 + 国际小包运费）− 支付手续费（默认 3.5% + $0.30）− 退货预留（5%）− 广告花费 − AI/API 费用

现在系统只能看营收，改成利润口径之后，AI 才不会靠低毛利冲营收。

**店主只设置 5 个数字：**
1. 月贡献利润目标（例如 $1,000）
2. 最低贡献毛利率（例如 30%，按完整口径计算，不是只算采购价）
3. 月广告预算上限（例如 $450）
4. 月 AI 和 API 预算上限（例如 $20）
5. 主营市场和品类白名单

**系统怎么拆解（漏斗反推）：**
- 利润目标 ÷ 单均贡献利润，得到需要的订单数；
- 订单数 ÷ 转化率（冷启动按 1%，之后用实际值），得到需要的访客数；
- 访客数按渠道拆开：付费 UV = 广告预算 ÷ CPC，其余由 GMC 免费展示、SEO、社媒补足；
- 再落成每日配额：新品上架数、SEO 页数、达人联系数、广告日预算建议、外联封数。

| 层级 | KPI | 频率 | 数据源 |
|---|---|---|---|
| 结果 | 贡献利润、订单数、客单价 | 日/周/月 | 新增 ProfitLedger |
| 效率 | 转化率、ROAS、CAC、单均 AI 成本 | 日 | Analytics、AdReport、ai_usage |
| 过程 | 在售商品数（库存 > 0）、hot 商品数、SEO 页数、UV、加购率 | 日 | TestAndLearn、SeoPages |
| 健康 | 队列和调度心跳、失败任务、webhook 最近收到时间、插件在线、预算消耗 | 每小时 | lumee:doctor |

KPI 落后时，系统按规则调整（在店主设定的上下限之内）。例如 UV 不足，就提高 SEO 页配额并建议加广告；转化低，就优先优化商品页和评价；毛利低，就提交调价或下架审批。

---

## 4. 路线图

### 阶段 0：14 天出首单

**系统开发（按影响排序）：**

| 优先级 | 功能 | 规模 |
|---|---|---|
| P0 | 利润护栏：开店自动建默认 PricingRule；publish() 和 Publisher 检查毛利，不达标就存为草稿并生成待办；没有规则时拒绝上架；默认关闭自动划线价 | S |
| P0 | 库存修复：一件代发商品给虚拟库存（如 99），或加"按供应商发货"开关；巡检在售但库存为 0 的商品并自动修复 | S |
| P0 | 支付安全：ExpireUnpaidOrders 取消前向 Stripe/PayPal/Airwallex 查询付款状态；订单成功页 ?paid=1 时主动核实；"有 pending 订单但 24 小时没收到 webhook"时告警 | S |
| P0 | 部署：deploy/ 增加 supervisor 或 systemd 配置（default 和 long 两个队列、--max-time=3600）、cron schedule:run、DB_QUEUE_RETRY_AFTER=3600、调度心跳、/internal/health | S–M |
| P1 | 降本：hourly 先用纯代码检查（attention 计数全为 0 就不调 LLM）；按任务分模型（Opus / Sonnet 级 / Haiku 级）；默认月预算降到 $15–20 | S |
| P1 | 上线就绪卡片和 lumee:doctor 雏形（支付、MAIL 不是 log、定价规则、≥20 个在售商品、HTTPS、心跳、Key、预算） | S–M |
| P1 | 首单履约：订单详情显示来源链接、成本、规格映射；付款后自动生成"代发采购"待办并推送 | M |

**店主要做的事：**
- 第 1 天：买 .com 品牌域名（约 $10/年）和 2C4G VPS（约 $10–20/月，美西或新加坡）；注册 Stripe（或 Airwallex）、PayPal live、Resend/Postmark/SES。
- 第 2 天：完成部署和 HTTPS；配置发信 DNS（SPF/DKIM/DMARC，开发信用独立子域名）；接入 GA4 和 Meta 像素；在两边后台配置 webhook。单店自营时保持 STRIPE_CONNECT=false。
- 第 3 天：用 $1 真实订单走一遍"下单→webhook→已付款→邮件→退款"；用手机完整走一遍结账；核对政策页（退货 30 天、时效 7–12 个工作日、写清发货地）。
- 第 3–5 天：确定单一市场（美国）和单一细分品类；精选 20–30 个 SKU；填写 BrandKit、Logo、品牌故事页。
- 第 4 天：GMC 提交 feed 并开启免费商品展示；Search Console 提交 sitemap.xml。GMC 审核通常需要 3–7 天。
- 第 4–14 天：每天发 1–2 条 Pinterest、TikTok 或 Reels 内容。
- 第 6–14 天：给 3 个主推款投 Google PMax/Shopping 或 Meta Advantage+，每天 $10–15，7 天约 $70–100，预计 150–300 访客、1–3 单（假设）。同时给 10–20 个微型达人寄样，佣金 15%。
- AI 店长目标写成："美国、单一品类、贡献毛利 ≥30%、每日 SEO 页 2 个、每日上架 ≤3 个"；上架和发送类工具设为需审批；月预算 $15–20。

**验收指标：**
- 支付全链路测试通过；
- 在售商品 ≥20 个，库存为 0 的商品数为 0，毛利不达标的在售商品数为 0；
- GMC 审核通过；
- 首单在 14 天内成交；
- 首单在 72 小时内发货；
- 测试期间没有任何已付款订单被自动取消；
- AI 实际花费 ≤ 预算的 50%。

### 阶段 1：稳定盈利（第 30–60 天）

**系统开发：**

| 优先级 | 功能 | 规模 |
|---|---|---|
| P0 | ProfitLedger：下单时把成本快照到 order_items；变体加 landed_cost；店铺设置支付费率和退货率；实现 Memory::actual 的 margin 和 profit；做利润看板（按单、按品、按市场） | M |
| P0 | OpsAlerts：邮件，可选企业微信或 Telegram；告警项包括连续失败、预算达到 80% 或 100%、插件离线超过 24 小时、审批积压或即将过期、failed_jobs、心跳、webhook 签名失败；注册 Queue::failing | M |
| P0 | 自愈：RunOperator 遇限流或连接错误时 release 重试；Key 无效时熔断（paused_reason）并告警；同一工具 24 小时内连续报错就降级为需审批；lumee:self-check 修复卡在 running 的运行和任务 | M |
| P1 | 统一 AI 记账：LeadAi::json() 写入 ai_usage 表，总预算覆盖所有 AI 功能；导购每店每日上限（如 200 次）并缓存相同问题；线索先用规则粗筛，60 分以上才调 AI | M |
| P1 | GoalPlanner 第一版：店主目标 → 每日配额 → 写入 operator_plans 表（目标值和实际值）→ 每日偏差 → 在上下限内调整 limits | L |
| P1 | 选品和淘汰规则与利润挂钩：落地成本 ≤ 售价 25%；售价在价格带内；category_allowlist；上架 21 天、浏览 ≥300 但 0 单，或贡献利润为负，就转为草稿 | M |
| P2 | supplier-watch：每天限速复查有订单商品的供应商价格和库存；下架就停售，涨价就提交调价审批 | M |
| P2 | Places 只请求必要字段；Places 和 SerpApi 结果缓存 7–30 天；每日调用配额 | S |
| P2 | 外联退信率超过 5% 自动暂停该邮箱；开发信读取 BrandKit 和发件人身份 | S |
| P2 | 广告护栏字段：ad_spend_per_day、total_daily_loss_cap；待审批事项每日摘要邮件，附一键批准链接 | S |

**店主要做的事：**每周花 30 分钟看周报并处理审批；只给 hot 商品加广告预算；ROAS < 1.5 就停投；每天花几分钟处理代发采购待办和验证码。

**验收指标：**
- 连续 4 周贡献利润 > 0；
- 实际 ROAS ≥ 盈亏平衡 ROAS（= 1 ÷ 贡献毛利率）；
- 告警覆盖率 100%，人为制造故障后 1 小时内收到告警；
- AI 加 API 费用 ≤ 毛利的 10%；
- 店主每周人工投入 ≤ 3 小时。

### 阶段 2：品牌化与睡后收入（第 60 天以后）

**系统开发：**
- (L) GoalPlanner 完整闭环，周报基于 operator_plans 表，并计算每个动作的 ROI；
- (M) 1688 开放平台或 AliExpress/CJ API 接入，实现无人值守选品和自动下单，需店主申请并授权；
- (M) 划线价改为基于真实价格历史；
- (M) 多市场扩展（英国、澳大利亚），多语言 SEO 页；
- (S) hot 商品自动扩充变体和组合套装；
- (M) 会员、订阅和复购流程的 A/B 测试。

**店主要做的事：**注册商标；拍原创内容；与长期达人合作；决定是否开第二个市场；有条件后可转为小批量备货，以缩短时效。

**验收指标：**复购占比 ≥20%；自然流量（SEO、GMC、社媒）占比 ≥40%；店主每周投入 ≤1 小时；月贡献利润达到店主设定的目标。

---

## 5. 目标驱动自治引擎设计

```
店主目标(5个数字) ──► GoalPlanner(纯代码, 漏斗反推) ──► operator_plans(日配额)
                                                         │
     ┌───────────────────────────────────────────────────┘
     ▼
lumee:doctor(每小时, 纯代码, 0 token) ──有异常──► AI 店长 hourly(Haiku/Sonnet级, 少量工具)
     │无异常→写"正常", 不调LLM
     ▼
AI 店长 daily(Opus, 完整工具, 读配额+偏差+利润账) ──► Tools::call(护栏) ──► 执行/待审批
     ▼
ProfitLedger + KPI 度量 ──► 偏差 > 阈值 ──► 规则调整 limits(在店主上下限内)
     ▼
自愈: 重试 / 熔断 / 工具降级 / 修复卡死任务 ──► 修不好 ──► OpsAlerts + 商家待办
     ▼
weekly(Opus): 复盘 operator_plans、写 lessons、提交下周策略供审批
```

**护栏（全部在代码里硬校验，不只写在提示词里）：**

| 护栏 | 默认值 | 现状 |
|---|---|---|
| 上架时贡献毛利底线 | ≥30%（完整口径），只算采购价时 ≥40% | 缺，需新增到 publish() |
| 改价步长和底线 | ≤15%、≥毛利底线 | 已有（Toolkit/Pricing.php） |
| 折扣上限 | 30% | 已有 |
| 采购单金额 | ≤2000，超过需审批 | 已有 |
| 广告日花费上限、每日亏损上限 | 店主设定 | 缺，新增 ad_spend_per_day、total_daily_loss_cap |
| AI 月预算 | 分账：hourly ≤20%，daily/weekly 留预算，其他功能另算 | 目前共用一池，需改造 |
| 人工审批阈值 | 群发和外联、发消息给客户、采购单、单笔超过 $X 的广告或采购、新市场 | 部分已有（ToolRegistry） |
| 禁止动作 | 退款、删除、改支付、税务、配送设置 | 已有（系统提示）；建议同时在代码里拦截 |
| 外联熔断 | 退信率超过 5% 时暂停 | 缺（未验证） |
| 审批过期 | 过期前提醒，并发每日摘要 | 目前 48 小时静默过期 |

---

## 6. 成本控制

**措施：**
1. **hourly 不调 LLM**：先由 lumee:doctor 和 attention() 用纯代码判断，有异常才启动 LLM，而且只带订单、库存、任务相关的约 10 个工具。估计 hourly 成本减少 85–95%（未验证）。
2. **模型分三档**：
   - MODEL_REASONING（Opus）：只用于 daily 和 weekly；
   - MODEL_WORKER（Sonnet 级）：采集改写、开发信首句、SEO 文案；
   - MODEL_CHEAP（Haiku 级）：线索打分、分类、选图、导购、风险检查。
   给 LeadAi::json() 加一个 tier 参数。按常见价差估算可降 60–80%，价格以 Anthropic 当前价目表为准。
3. **缓存**：system 提示和工具定义改用 1 小时 TTL 缓存；导购相同问题缓存；Places 和 SerpApi 结果缓存 7–30 天。
4. **批处理**：线索先用规则粗筛再调 AI；同一画像的开发信复用模板；SEO 页每天批量生成一次。
5. **配额**：所有 AI 调用写入 ai_usage 表，由一个总预算统一管住；导购每日上限；SerpApi 和 Places 设每日上限。
6. 周报展示单均 AI 成本，以及每个动作的 ROI。

**月成本估算（第一个月，美国单市场；全部为估算，未验证）：**

| 项目 | 金额/月 | 可控方 |
|---|---|---|
| VPS | $10–20 | 店主 |
| 域名 | 约 $1 | 店主 |
| 发信（Resend/Postmark 起步档） | $0–20 | 店主 |
| AI（分档 + 门控后） | $15–20（现状下实际可能明显高于 $40，因为 LeadAi 不记账） | 系统 |
| SerpApi / Places | $0–50（视是否启用线索雷达） | 系统配额 |
| 17TRACK | 免费档或少量付费（未验证） | 店主 |
| **固定成本小计** | **约 $30–110** | |
| 广告测款（可选，但对首单关键） | $300–450（每天 $10–15） | 店主批准 |
| 支付手续费 | 约 3.5% + $0.30 每单 | 按单发生 |

---

## 7. 品牌策略

**合并说明：**审计中有两个方向。docs/PLAN.md 和店长提示词已经按"轻奢珠宝、女性饰品"来写，brand/ 里也有项链 demo 图。first-order 审计建议宠物或家居。**建议沿用现有的珠宝定位**：代码、提示词、素材都已对齐，而且珠宝轻小、毛利高、运费低。宠物配件作为测款失败时的备选。

- **定位**：925 银加 18K 镀金的日常叠戴项链和耳饰，价格带 $29–69。目标受众是 25–40 岁女性，自购和送礼都有。
- **只做 1–2 个子品类**：在 OperatorSettings 里加 category_allowlist 和价格带，由代码拦住不符合的商品，避免自动选品铺成杂货铺。
- **BrandKit 填写完整**：定位、受众、语气、禁用词；背景统一 #F7F5F2，图片比例 3:4。每个子品类选 3–5 个主推款，用 ImageStudio 统一主图风格。
- **信任资产**：真实评价（发货后求评已有）、达人内容、如实的时效和退货政策；不使用虚构划线价。
- **开发信**：改为读取 BrandKit 和发件人身份，删掉写死的"manufacturer"；只用于 B2B 批发获客，不作为首单主渠道。
- **长期**：注册商标；做原创内容；在 hot 商品上做小批量备货、定制包装、礼盒，从代发店转向品牌店。

---

## 8. 风险与对策

| 风险 | 对策 |
|---|---|
| 已付款订单被误取消（ExpireUnpaidOrders） | 取消前向网关核实，加 webhook 静默告警（阶段 0 P0） |
| 零毛利或亏损上架、库存为 0 显示售罄 | 默认定价规则、上架毛利校验、虚拟库存。**修复之前不要开启 AI 店长 autopilot** |
| 静默停摆（预算用完、Key 失效、进程退出、插件离线） | supervisor/cron、心跳、OpsAlerts、熔断 |
| 队列重复执行或误判失败 | retry_after=3600，或者把长作业放到独立的 long 队列 |
| AI 成本失控（hourly Opus 空跑、LeadAi 不记账、导购被刷） | 门控、模型分档、ai_usage 统一记账、导购每日上限 |
| Stripe 开户受限；PayPal 新商户资金冻结 21 天 | 准备 Airwallex 或海外主体；预留现金流 |
| 时效 7–12 天导致争议，GMC 账户被暂停 | 政策页如实写；物流跟踪；优先选海外仓或 10 天到货的线路 |
| 虚假划线价（FTC、欧盟 Omnibus） | 默认关闭 compare_multiplier |
| 抓取 Temu/SHEIN 的侵权和封号风险 | 优先 1688 和 AliExpress；人工复核水印和品牌词；中期改走 API |
| 开发信损害主域名信誉、CAN-SPAM/GDPR | 独立子域名并预热；保留退订；退信率熔断 |
| Operator 使用 beta 参数，失败后降级重发 | 监控降级次数；账号没有权限时直接关闭该参数 |
| 无法验证项：线上环境、实际 token 花费、Places 计费档位、order_items 成本字段 | 部署后由 lumee:doctor 实测；按真实账单校准预算 |

---

## 9. 建议的下一步：最先实现的 3 个开发任务

**任务 1：利润和可售性护栏（S，阻断首单）**
> 在 backend/ 中：
> ① StoreProvisioner 开店时创建默认 PricingRule（成本×3 + $2，尾数 .99，compare_multiplier 置空）。
> ② Collect/Pricing.php 找不到规则时不再让 price = cost，改为返回"无规则"，并让上架失败。
> ③ Operator/Tools.php publish() 和 Collect/Publisher.php 复用 Toolkit/Pricing 的毛利计算，任一变体毛利 < min_margin_pct 就存为草稿，并调用 create_merchant_task 说明原因。
> ④ Publisher 在没有库存数据时，给一件代发商品默认库存 99（店铺设置项 dropship_default_inventory）。
> ⑤ 采集商品默认不生成划线价。
> 补充 Feature 测试：无规则时拒绝上架；毛利低于底线时存为草稿；库存默认值正确。

**任务 2：支付安全与生产运行底座（S–M，阻断首单）**
> ① ExpireUnpaidOrders 取消订单前，按网关查询付款状态（Stripe GET checkout/sessions/{id}、PayPal GET orders/{id}、Airwallex），已付款则 markPaid 并跳过取消；订单成功页 ?paid=1 时也主动核实一次。
> ② 在 deploy/ 新增 supervisor 配置：default 队列 worker 和 long 队列 worker（--timeout=3000 --max-time=3600 --tries=3）、schedule:work 或 cron 行、logrotate；把 RunOperator、RunLeadSearch、RunCollection、PublishCollected 分派到 long 队列；.env.example 加 DB_QUEUE_RETRY_AFTER=3600。
> ③ 调度器每分钟写心跳到 cache；新增 /internal/health，返回心跳、队列积压、failed_jobs 数量、最近一次 webhook 时间。
> ④ 更新 docs/https.md 和部署说明。

**任务 3：lumee:doctor、告警与 AI 降本（M）**
> ① 新增 lumee:doctor（每小时运行，纯 PHP，不调 LLM）。检查项：可用支付方式、MAIL 不是 log、定价规则存在、在售但库存为 0、售价低于底线、failed_jobs、卡在 running 超过 30 分钟的 OperatorRun/SourcingTask/LeadSearch、插件离线超过 24 小时且有排队任务、预算消耗达到 80% 或 100%、"有 pending 订单但 24 小时没收到 webhook"。能自动修的直接修，修不了的生成 merchant task；检查结果写进 Operator snapshot，并在后台首页显示"上线就绪"卡片。
> ② 新增 OpsAlerts（邮件，可选 webhook，带去重），在 AppServiceProvider 注册 Queue::failing；RunOperator 遇限流时 release 重试，遇 Key 无效时设置 paused_reason 熔断。
> ③ hourly 运行改为由 doctor 和 attention() 门控，计数全为 0 时不调 LLM。
> ④ LeadAi 增加 MODEL_REASONING/WORKER/CHEAP 三档和 tier 参数，hourly 和简单任务改用小模型；LeadAi::json() 写入 ai_usage 表，并计入月预算；默认 max_usd_per_month 改为 20。
