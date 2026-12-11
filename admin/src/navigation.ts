/**
 * The admin's menu, defined once: the sidebar shows the sections, a section's pages appear as tabs above the page,
 * Settings has its own grouped menu, and Ctrl+K searches all of them. Route names only — URLs don't change.
 *
 * To add a page: put it in the `pages` of the section (or settings group) it belongs to. Don't add sidebar items.
 */
import type { Component } from 'vue'
import {
  HomeOutline, ReceiptOutline, PricetagOutline, PeopleOutline, MegaphoneOutline, BarChartOutline,
  StorefrontOutline, SettingsOutline, AppsOutline, BulbOutline, BriefcaseOutline, CashOutline, VideocamOutline,
} from '@vicons/ionicons5'
import { t } from '@/i18n'

export interface NavPage {
  name: string
  label: string
  /** Other route names shown as this tab (e.g. automatic discounts inside "Discounts") */
  also?: string[]
  /** Extra words people may search for (Ctrl+K) */
  keywords?: string   // Chinese and English, not translated: search works in either language
}
export interface NavSection {
  key: string
  label: string
  icon: Component
  pages: NavPage[]
  /** Printed under a divider: sales channels */
  channel?: boolean
  /** Route names that belong here without being a tab (embedded apps, charges…) */
  also?: string[]
}

export const sections: NavSection[] = [
  { key: 'home', label: t('首页'), icon: HomeOutline, pages: [
    { name: 'dashboard', label: t('首页') },
    { name: 'ai-manager', label: t('AI 店长'), keywords: '自动运营 自动上架 托管 AI operator autopilot store manager' },
    { name: 'ai-manager-goals', label: t('经营目标'), keywords: 'AI 店长 目标拆解 利润目标 广告预算 每日配额 goals targets profit plan quotas' },
    { name: 'ai-manager-chat', label: t('对话'), keywords: 'AI 店长 聊天 问答 布置任务 chat ask store manager' },
    { name: 'ai-manager-approvals', label: t('审批'), keywords: 'AI 店长 审批队列 批准 approvals approve queue' },
    { name: 'ai-manager-log', label: t('工作日志'), keywords: 'AI 店长 日报 运行记录 撤销 log runs undo' },
    { name: 'ai-manager-settings', label: t('目标与权限'), keywords: 'AI 店长 目标 KPI 权限 预算 排班 goals permissions budget schedule' },
  ] },
  {
    key: 'orders', label: t('订单'), icon: ReceiptOutline,
    pages: [
      { name: 'orders', label: t('全部订单') },
      { name: 'dropship', label: t('代发采购'), keywords: '一件代发 采购 供应商下单 1688 发货 dropship supplier purchase fulfil' },
      { name: 'abandoned-checkouts', label: t('弃单'), keywords: '未完成结账 挽回 abandoned checkout recovery' },
      { name: 'returns', label: t('退货'), keywords: '退款 售后 refund return' },
      { name: 'subscriptions', label: t('订阅订单'), keywords: '订阅 续订 subscriptions recurring' },
    ],
  },
  {
    key: 'products', label: t('商品'), icon: PricetagOutline,
    pages: [
      { name: 'products', label: t('全部商品'), keywords: '库存 规格 inventory stock variants' },
      { name: 'collections', label: t('分类') },
      { name: 'product-lines', label: t('产品线 / 品牌'), keywords: '品牌 系列 产品线 品牌页 brands lines series' },
      { name: 'product-attributes', label: t('规格参数'), keywords: '参数 属性 规格表 认证 对比 attributes specs specifications compare' },
      { name: 'locations', label: t('门店与仓库'), keywords: 'warehouse store location 仓库 门店 库位' },
      { name: 'transfers', label: t('库存调拨'), also: ['transfer-detail'], keywords: 'stock transfer 调货 调拨' },
      { name: 'reviews', label: t('评论') },
      { name: 'product-questions', label: t('商品问答'), keywords: '问答 提问 买家问题 FAQ questions answers Q&A' },
      { name: 'gift-cards', label: t('礼品卡') },
    ],
  },
  {
    key: 'sourcing', label: t('选品与采购'), icon: BulbOutline,
    pages: [
      { name: 'research', label: t('选品雷达'), keywords: '爆款 潜力商品 research winning products trends' },
      { name: 'collect', label: t('采集'), keywords: '导入 1688 速卖通 import collect aliexpress 1688' },
      { name: 'content', label: t('内容工坊'), keywords: '文案 图片 AI content copy images ai' },
      { name: 'testing', label: t('测款') },
      { name: 'purchasing', label: t('采购单'), keywords: '供应商 进货 purchase orders suppliers' },
    ],
  },
  {
    key: 'customers', label: t('客户'), icon: PeopleOutline,
    pages: [
      { name: 'customers', label: t('全部客户') },
      { name: 'privacy-requests', label: t('隐私请求'), keywords: '删除数据 GDPR privacy gdpr delete data' },
    ],
  },
  {
    key: 'marketing', label: t('营销'), icon: MegaphoneOutline,
    pages: [
      { name: 'campaigns', label: t('营销活动'), keywords: '邮件 群发 email campaigns newsletter' },
      { name: 'flows', label: t('自动化'), keywords: '欢迎邮件 召回 automation flows welcome winback' },
      { name: 'marketing', label: t('折扣'), also: ['promotions'], keywords: '折扣码 优惠券 自动折扣 满减 discount codes coupons automatic promotions' },
      { name: 'affiliates', label: t('联盟营销'), keywords: '推广员 佣金 affiliates commission' },
      { name: 'creators', label: t('达人合作'), keywords: '网红 博主 KOL 带货 influencers creators instagram tiktok youtube' },
      { name: 'seo-pages', label: t('SEO 落地页'), keywords: '搜索引擎 关键词 谷歌 自然流量 seo landing pages google organic' },
      { name: 'loyalty', label: t('积分') },
      { name: 'leads', label: t('获客雷达'), keywords: 'B2B 客户开发 线索 leads prospecting b2b' },
      { name: 'outreach', label: t('开发信'), keywords: '邮件序列 跟进 冷邮件 自动发送 outreach cold email sequences follow-up' },
    ],
  },
  {
    key: 'social', label: t('社媒'), icon: VideocamOutline,
    pages: [
      { name: 'social-videos', label: t('视频素材'), keywords: '短视频 图生视频 Klipmill 社媒 TikTok Reels social videos image to video' },
      { name: 'social-posts', label: t('发布计划'), keywords: '发布 定时 排期 日历 GeeLark 云手机 TikTok Instagram YouTube social posts schedule calendar publish' },
      { name: 'social-report', label: t('视频效果'), keywords: '效果 归因 点击 订单 销售额 UTM 追踪链接 social video results attribution' },
      { name: 'social-comments', label: t('评论机会'), keywords: '评论 引流 截流 视频评论 监控 关键词 comments video comment opportunities engage youtube tiktok instagram' },
      { name: 'social-accounts', label: t('社媒账号'), keywords: '账号 连接 授权 Instagram Facebook YouTube Meta Google OAuth social accounts connect' },
    ],
  },
  {
    key: 'analytics', label: t('数据分析'), icon: BarChartOutline,
    pages: [
      { name: 'analytics', label: t('概览'), keywords: '访客 转化 报表 analytics visitors conversion reports' },
      { name: 'profit', label: t('利润'), keywords: '利润台账 毛利 净利润 成本 手续费 运费 亏损 profit margin costs fees loss' },
      { name: 'ad-performance', label: t('广告效果'), keywords: 'ROAS 广告花费 投放 每单成本 ads roas spend campaigns google meta tiktok' },
      { name: 'design-performance', label: t('装修效果'), keywords: 'A/B 测试 改版建议 design ab test insights' },
    ],
  },
  {
    key: 'online-store', label: t('在线商店'), icon: StorefrontOutline, channel: true,
    pages: [
      { name: 'online-store', label: t('主题'), keywords: '装修 模板 编辑器 themes editor design templates' },
      { name: 'theme-templates', label: t('模板库'), keywords: '行业模板 模板 预览 饰品 服装 美妆 家居 templates presets industry gallery' },
      { name: 'assistant', label: t('AI 导购'), keywords: '聊天 客服 ai assistant chat' },
      { name: 'pages', label: t('页面') },
      { name: 'blog', label: t('博客') },
      { name: 'navigation', label: t('导航菜单') },
      { name: 'redirects', label: t('网址重定向') },
    ],
  },
  {
    key: 'pos', label: t('门店 POS'), icon: CashOutline, channel: true,
    pages: [
      { name: 'pos', label: t('收银台'), keywords: 'pos 收银 线下 门店 register in-store' },
      { name: 'pos-shifts', label: t('班次与对账'), keywords: '交班 对账 Z 报表 shift cash drawer' },
      { name: 'pos-registers', label: t('收银机'), keywords: '收银机 小票 till receipt' },
    ],
  },
  {
    key: 'b2b', label: t('B2B 批发'), icon: BriefcaseOutline, channel: true,
    pages: [
      { name: 'companies', label: t('公司'), keywords: '批发客户 companies wholesale customers' },
      { name: 'quotes', label: t('询价单'), keywords: '报价 quotes' },
      { name: 'price-lists', label: t('批发价'), keywords: '价格表 price lists wholesale' },
      { name: 'wholesale-catalogs', label: t('批发目录'), keywords: '分销商 catalogs distributors' },
    ],
  },
]

export const appsSection: NavSection = { key: 'apps', label: t('应用'), icon: AppsOutline, pages: [{ name: 'apps', label: t('应用') }], also: ['app-charge', 'app-embedded'] }
export const settingsSection: NavSection = { key: 'settings', label: t('设置'), icon: SettingsOutline, pages: [] }

/** Settings, grouped. */
export const settingsGroups: { label: string; pages: NavPage[] }[] = [
  { label: t('店铺'), pages: [
    { name: 'settings-general', label: t('店铺信息') },
    { name: 'settings-billing', label: t('套餐与账单'), keywords: '订阅 付费 发票 billing plan invoices' },
    { name: 'settings-domains', label: t('域名') },
  ] },
  { label: t('收款与配送'), pages: [
    { name: 'settings-payments', label: t('收款'), keywords: 'Stripe PayPal 支付 payments stripe paypal' },
    { name: 'settings-shipping', label: t('运费'), keywords: '物流 配送 自提 shipping delivery pickup' },
    { name: 'settings-taxes', label: t('税费') },
    { name: 'settings-risk', label: t('风控'), keywords: '欺诈 黑名单 risk fraud blocklist' },
  ] },
  { label: t('国际化'), pages: [
    { name: 'settings-markets', label: t('市场'), keywords: '国家 站点 markets countries' },
    { name: 'settings-currencies', label: t('多币种'), keywords: '汇率 currencies exchange rates' },
    { name: 'settings-languages', label: t('语言') },
    { name: 'translations', label: t('翻译') },
  ] },
  { label: t('通知与追踪'), pages: [
    { name: 'settings-notifications', label: t('邮件通知') },
    { name: 'settings-tracking', label: t('追踪代码'), keywords: 'Google Analytics Meta 像素 tracking pixels google analytics meta' },
  ] },
  { label: t('团队与安全'), pages: [
    { name: 'settings-staff', label: t('员工'), keywords: '权限 staff permissions' },
    { name: 'settings-security', label: t('账户安全'), keywords: '两步验证 密码 security 2fa password' },
    { name: 'settings-activity', label: t('操作日志') },
  ] },
  { label: t('开发者'), pages: [{ name: 'settings-developers', label: t('开发者'), keywords: 'API Webhook developers api webhooks' }] },
]

/** Which section a route belongs to (detail pages map to their list page through meta.menu first). */
export function sectionOf(routeName: string): NavSection | null {
  for (const s of [...sections, appsSection]) {
    if (s.pages.some((p) => p.name === routeName || p.also?.includes(routeName)) || s.also?.includes(routeName)) return s
  }
  if (routeName === 'settings' || settingsGroups.some((g) => g.pages.some((p) => p.name === routeName))) return settingsSection
  return null
}

/** The tab (page) of its section a route belongs to. */
export function pageOf(routeName: string): NavPage | null {
  for (const s of [...sections, appsSection]) {
    const p = s.pages.find((x) => x.name === routeName || x.also?.includes(routeName))
    if (p) return p
  }
  return null
}
