<script setup lang="ts">
/**
 * Ops: payment provider and service keys for the whole platform, set here instead of the server .env.
 * Saved values are encrypted and win over .env; clearing one goes back to the .env value.
 */
import { onMounted, reactive, ref } from 'vue'
import { NAlert, NButton, NCard, NInput, NSelect, NSpin, NSwitch, NTag, useMessage } from 'naive-ui'
import { errorMessage } from '@/api/http'
import { ops } from '@/api/ops'
import { t } from '@/i18n'

interface Field {
  key: string; label: string; type: 'secret' | 'text' | 'select' | 'bool'; env: string; hint: string | null
  options: string[] | null; source: 'db' | 'env' | null; value: string | boolean | null; preview: string | null
}
interface Group { key: string; label: string; webhook_url: string | null; ready: boolean | null; fields: Field[] }

const message = useMessage()
const groups = ref<Group[]>([])
const loading = ref(true)
const saving = ref<string | null>(null)
/** What the inputs hold. Secrets start empty: typing one replaces the saved key. */
const draft = reactive<Record<string, string | boolean | null>>({})

const titles: Record<string, string> = {
  stripe: t('Stripe（信用卡 / 借记卡）'), paypal: 'PayPal', airwallex: t('Airwallex 空中云汇'), razorpay: t('Razorpay（印度）'), momo: t('MoMo（越南）'), zalopay: t('ZaloPay（越南）'), mail: t('邮件发送（SMTP）'), services: t('其他服务'),
}
const notes: Record<string, string> = {
  stripe: t('在 Stripe 后台 → 开发者 → API 密钥 获取 Secret key；在 Webhooks 中添加下面的地址，再把签名密钥填进来。'),
  paypal: t('在 developer.paypal.com → Apps & Credentials 创建应用获取 Client ID 和 Secret；在应用的 Webhooks 中添加下面的地址，填入 Webhook ID。'),
  airwallex: t('在 Airwallex 后台 → 设置 → 开发者 → API 密钥 获取；在 Webhooks 中添加下面的地址，再把密钥填进来。'),
  razorpay: t('在 Razorpay 后台 → Account & Settings → API Keys 获取。仅适用于以印度卢比（INR）结算的店铺。'),
  momo: t('在 MoMo 商户后台 business.momo.vn → 集成信息 获取 Partner code、Access key、Secret key。付款结果会回调到各店铺自己的 /webhooks/momo，无需另外配置。仅适用于越南盾（VND）订单。'),
  zalopay: t('在 ZaloPay 商户后台 merchant.zalopay.vn 获取 App ID、Key1、Key2。付款结果会回调到各店铺自己的 /webhooks/zalopay，无需另外配置。仅适用于越南盾（VND）订单。'),
  mail: t('所有店铺的订单确认、发货通知、账户和提醒邮件都从这里发出。Mailer 选 smtp，填写发信服务（Resend、Amazon SES、Gmail、腾讯企业邮等）的 SMTP 地址、端口、用户名和密码。发件地址的域名要在发信服务里验证过，否则邮件容易进垃圾箱。保存后点「发送测试邮件」确认能收到。'),
  services: t('物流追踪、AI、选品雷达、获客雷达、Google 登录使用的平台级密钥。店铺自己填写的密钥优先。'),
}

function reset(list: Group[]) {
  groups.value = list
  for (const g of list) for (const f of g.fields) draft[f.key] = f.type === 'secret' ? '' : (f.value ?? (f.type === 'bool' ? false : ''))
}

async function load() {
  loading.value = true
  try {
    reset((await ops.get('/settings')).data.groups)
  } finally {
    loading.value = false
  }
}

/** Only what changed in this group: a typed secret, or an edited text / select / switch. */
function changes(g: Group): Record<string, string | boolean | null> {
  const out: Record<string, string | boolean | null> = {}
  for (const f of g.fields) {
    const v = draft[f.key]
    if (f.type === 'secret') { if (typeof v === 'string' && v.trim()) out[f.key] = v.trim() }
    else if (v !== (f.value ?? (f.type === 'bool' ? false : ''))) out[f.key] = v === '' ? null : v
  }
  return out
}

async function send(g: Group, values: Record<string, string | boolean | null>) {
  saving.value = g.key
  try {
    reset((await ops.put('/settings', { values })).data.groups)
    message.success(t('已保存'))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    saving.value = null
  }
}

const testTo = ref('')
const testingMail = ref(false)
async function testMail() {
  if (!testTo.value.trim()) return message.warning(t('请填写收件邮箱'))
  testingMail.value = true
  try {
    message.success((await ops.post('/settings/test-mail', { to: testTo.value.trim() })).data.message)
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    testingMail.value = false
  }
}

function save(g: Group) {
  const values = changes(g)
  if (!Object.keys(values).length) return message.info(t('没有修改'))
  send(g, values)
}

async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text)
    message.success(t('已复制'))
  } catch {
    message.error(t('复制失败，请手动选择'))
  }
}

function sourceLabel(f: Field) {
  if (f.source === 'db') return f.preview ? t('已设置 {0}', [f.preview]) : t('已在此设置')
  if (f.source === 'env') return f.preview ? t('来自 .env {0}', [f.preview]) : t('来自 .env')
  return t('未设置')
}

onMounted(load)
</script>

<template>
  <div class="page">
    <h1 class="page-title">{{ t('平台设置') }}</h1>
    <p class="muted">{{ t('整个平台共用的收款和服务密钥。在这里保存后立即生效，不用改服务器 .env，也不用重启。密钥加密保存，保存后不会再显示完整内容。') }}</p>

    <div v-if="loading" class="center"><NSpin /></div>
    <template v-else>
      <NCard v-for="g in groups" :key="g.key" size="small">
        <div class="head">
          <div class="title">{{ titles[g.key] ?? g.label }}</div>
          <NTag v-if="g.ready !== null" size="small" :bordered="false" :type="g.ready ? 'success' : 'default'">
            {{ g.ready ? (g.key === 'mail' ? t('已开通') : t('已就绪，店铺可开启')) : t('未配置') }}
          </NTag>
        </div>
        <p class="muted">{{ notes[g.key] }}</p>

        <div v-if="g.webhook_url" class="webhook">
          <span class="muted">{{ t('Webhook 地址') }}</span>
          <code>{{ g.webhook_url }}</code>
          <NButton size="tiny" quaternary @click="copy(g.webhook_url)">{{ t('复制') }}</NButton>
        </div>

        <div class="fields">
          <div v-for="f in g.fields" :key="f.key" class="field">
            <div class="label">
              <span>{{ f.label }}</span>
              <span class="src" :class="f.source ?? 'none'">{{ sourceLabel(f) }}</span>
              <NButton v-if="f.source === 'db'" size="tiny" text type="error" :disabled="saving === g.key" @click="send(g, { [f.key]: null })">{{ t('清除') }}</NButton>
            </div>
            <NInput v-if="f.type === 'secret'" v-model:value="draft[f.key] as string" type="password" show-password-on="click"
              :input-props="{ autocomplete: 'new-password' }"
              :placeholder="f.source ? t('留空则保持不变，输入新值替换') : (f.hint ?? t('粘贴密钥'))" />
            <NInput v-else-if="f.type === 'text'" v-model:value="draft[f.key] as string" :placeholder="f.hint ?? ''" />
            <NSelect v-else-if="f.type === 'select'" v-model:value="draft[f.key] as string"
              :options="(f.options ?? []).map((o) => ({ label: o, value: o }))" />
            <NSwitch v-else v-model:value="draft[f.key] as boolean" />
            <div class="env">.env: {{ f.env }}</div>
          </div>
        </div>

        <NAlert v-if="g.key === 'stripe'" type="default" :bordered="false" class="tip">
          {{ t('开启 Stripe Connect 后，每家店铺的货款进入自己的 Stripe 账户，平台费用作为应用费自动扣除；不开启则所有货款进入平台账户。') }}
        </NAlert>

        <div class="foot">
          <template v-if="g.key === 'mail'">
            <NInput v-model:value="testTo" size="small" class="test-to" :placeholder="t('测试收件邮箱')" />
            <NButton size="small" :loading="testingMail" :disabled="!g.ready" @click="testMail">{{ t('发送测试邮件') }}</NButton>
          </template>
          <NButton type="primary" size="small" :loading="saving === g.key" @click="save(g)">{{ t('保存') }}</NButton>
        </div>
      </NCard>
    </template>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 12px; max-width: 900px; }
.page-title { margin: 0; }
.center { display: flex; justify-content: center; padding: 40px; }
.head { display: flex; align-items: center; gap: 10px; }
.title { font-weight: 600; font-size: 15px; }
.muted { color: var(--ink-muted); font-size: 12px; line-height: 1.7; margin: 4px 0 0; }
.webhook { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 10px; font-size: 12px; }
.webhook code { background: var(--surface-muted, #F4F6F5); padding: 2px 8px; border-radius: 4px; word-break: break-all; }
.fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 14px 20px; margin-top: 14px; }
.label { display: flex; align-items: center; gap: 8px; font-size: 13px; margin-bottom: 6px; flex-wrap: wrap; }
.src { font-size: 11px; color: var(--ink-muted); }
.src.db { color: var(--primary, #16A34A); }
.env { font-size: 11px; color: var(--ink-muted); margin-top: 4px; font-family: ui-monospace, monospace; }
.tip { margin-top: 14px; font-size: 12px; }
.foot { display: flex; justify-content: flex-end; align-items: center; gap: 8px; margin-top: 14px; }
.test-to { max-width: 240px; }
</style>
