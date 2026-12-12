<script setup lang="ts">
/**
 * "添加模块" panel: a right-hand drawer with a search box, categories and a wireframe thumbnail per
 * block (inline SVG, no image files). Blocks that can't be added (over their limit, not for this page)
 * stay visible but greyed out, with the reason. 「已收藏」 lists the store's saved sections (SavedSectionsPanel).
 */
import { computed, ref, watch } from 'vue'
import { NDrawer, NDrawerContent, NEmpty, NIcon, NInput } from 'naive-ui'
import { SearchOutline } from '@vicons/ionicons5'
import { SECTION_CATEGORIES, filterSections, sectionCategory, type PickerItem, type SavedSection, type ThemeSchema } from '@/api/theme'
import SavedSectionsPanel from './SavedSectionsPanel.vue'
import { t } from '@/i18n'

const props = defineProps<{
  items: PickerItem[]
  /** For 「已收藏」: the theme's schema, the kind of page being designed and why a type can't be added now */
  schema?: ThemeSchema | null
  placeKind?: string
  addReason?: (type: string) => string
}>()
const show = defineModel<boolean>('show', { required: true })
const emit = defineEmits<{ pick: [type: string]; pickSaved: [saved: SavedSection] }>()

const query = ref('')
const category = ref('all')
const pane = ref<'sections' | 'saved'>('sections')
const savedEnabled = computed(() => props.schema !== undefined && !!props.placeKind)
watch(show, (v) => { if (v) { query.value = ''; category.value = 'all' } })

const categories = computed(() => [
  { key: 'all', label: t('全部'), count: props.items.length },
  ...SECTION_CATEGORIES.map((c) => ({ ...c, count: props.items.filter((i) => sectionCategory(i.key) === c.key).length })).filter((c) => c.count),
])
const shown = computed(() => {
  const list = filterSections(props.items, query.value, category.value)
  // Addable blocks first, then the greyed-out ones (each group keeps the schema order)
  return [...list.filter((i) => !i.disabled), ...list.filter((i) => i.disabled)]
})

function pick(i: PickerItem) {
  if (i.disabled) return
  emit('pick', i.key)
}

/** Which wireframe to draw for a block type */
const WIRE: Record<string, string> = {
  hero: 'hero', line_hero: 'hero', collection_banner: 'banner', slideshow: 'slides', promo_grid: 'mosaic',
  featured_products: 'grid', market_bestsellers: 'grid', recently_viewed: 'grid', related_products: 'grid', cart_upsell: 'grid', line_showcase: 'tiles',
  product_tabs: 'tabs', frequently_bought: 'bundle', flash_sale: 'countdown',
  collection_list: 'tiles', gift_guide: 'tiles', category_circles: 'circles',
  image_text: 'split', brand_story: 'split', rich_text: 'text', newsletter: 'form',
  features: 'icons', materials: 'icons', stats_band: 'stats', trust_bar: 'band', marquee: 'band', coupon_bar: 'band',
  certifications_bar: 'logos', press_logos: 'logos', testimonials: 'quote', product_reviews: 'quote',
  featured_product: 'single', custom_html: 'code',
  before_after: 'split', comparison_table: 'list', timeline: 'list', team: 'circles', blog_posts: 'grid',
  video: 'video', hotspots: 'pins', ugc_wall: 'masonry', faq: 'list', product_qa: 'list', product_specs: 'list', shipping_eta: 'band', store_locator: 'map',
}
const wire = (type: string) => WIRE[type] ?? 'text'
</script>

<template>
  <NDrawer v-model:show="show" :width="440" placement="right">
    <NDrawerContent :title="t('添加模块')" closable :native-scrollbar="false" body-content-style="padding: 0">
      <div v-if="savedEnabled" class="panes" role="tablist" :aria-label="t('添加模块')">
        <button type="button" role="tab" class="pane" :class="{ on: pane === 'sections' }" :aria-selected="pane === 'sections'" @click="pane = 'sections'">{{ t('模块') }}</button>
        <button type="button" role="tab" class="pane" :class="{ on: pane === 'saved' }" :aria-selected="pane === 'saved'" @click="pane = 'saved'">{{ t('已收藏') }}</button>
      </div>
      <SavedSectionsPanel v-if="savedEnabled && pane === 'saved'" :schema="schema ?? null" :place-kind="placeKind!" :add-reason="addReason" @pick="(x) => emit('pickSaved', x)" />
      <template v-else>
      <div class="top">
        <NInput v-model:value="query" clearable :placeholder="t('搜索模块名称或用途')" :aria-label="t('搜索模块')">
          <template #prefix><NIcon><SearchOutline /></NIcon></template>
        </NInput>
        <div class="cats" role="tablist" :aria-label="t('模块分类')">
          <button v-for="c in categories" :key="c.key" type="button" role="tab" class="cat" :class="{ on: category === c.key }"
            :aria-selected="category === c.key" @click="category = c.key">
            {{ c.label }}<span class="cnt">{{ c.count }}</span>
          </button>
        </div>
      </div>

      <NEmpty v-if="!shown.length" :description="t('没有找到匹配的模块')" style="padding: 48px 0" />
      <div v-else class="grid">
        <button v-for="i in shown" :key="i.key" type="button" class="card" :class="{ off: i.disabled }" :disabled="i.disabled"
          :title="i.disabled ? i.reason : i.hint" @click="pick(i)">
          <svg class="wf" viewBox="0 0 120 72" aria-hidden="true">
            <rect class="bg" x="0" y="0" width="120" height="72" rx="4" />
            <template v-if="wire(i.key) === 'hero'">
              <rect class="img" x="6" y="6" width="108" height="60" rx="3" />
              <rect class="ink" x="34" y="26" width="52" height="5" rx="2" />
              <rect class="line" x="42" y="35" width="36" height="3" rx="1.5" />
              <rect class="acc" x="48" y="44" width="24" height="7" rx="3.5" />
            </template>
            <template v-else-if="wire(i.key) === 'banner'">
              <rect class="img" x="6" y="14" width="108" height="36" rx="3" />
              <rect class="ink" x="16" y="26" width="44" height="5" rx="2" />
              <rect class="line" x="16" y="35" width="60" height="3" rx="1.5" />
            </template>
            <template v-else-if="wire(i.key) === 'slides'">
              <rect class="img" x="6" y="6" width="108" height="52" rx="3" />
              <rect class="ink" x="18" y="24" width="40" height="5" rx="2" />
              <rect class="acc" x="18" y="34" width="20" height="6" rx="3" />
              <circle class="acc" cx="54" cy="64" r="2" /><circle class="line" cx="60" cy="64" r="2" /><circle class="line" cx="66" cy="64" r="2" />
            </template>
            <template v-else-if="wire(i.key) === 'mosaic'">
              <rect class="img" x="6" y="6" width="64" height="60" rx="3" />
              <rect class="img" x="74" y="6" width="40" height="28" rx="3" />
              <rect class="img" x="74" y="38" width="40" height="28" rx="3" />
              <rect class="ink" x="12" y="52" width="30" height="4" rx="2" />
            </template>
            <template v-else-if="wire(i.key) === 'grid'">
              <rect class="ink" x="40" y="6" width="40" height="4" rx="2" />
              <template v-for="n in 4" :key="n">
                <rect class="img" :x="6 + (n - 1) * 27.5" y="16" width="24" height="32" rx="2" />
                <rect class="line" :x="6 + (n - 1) * 27.5" y="52" width="20" height="3" rx="1.5" />
                <rect class="acc" :x="6 + (n - 1) * 27.5" y="58" width="10" height="3" rx="1.5" />
              </template>
            </template>
            <template v-else-if="wire(i.key) === 'tabs'">
              <rect class="acc" x="30" y="6" width="18" height="6" rx="3" /><rect class="line" x="51" y="6" width="18" height="6" rx="3" /><rect class="line" x="72" y="6" width="18" height="6" rx="3" />
              <template v-for="n in 3" :key="n">
                <rect class="img" :x="10 + (n - 1) * 35" y="18" width="30" height="36" rx="2" />
                <rect class="line" :x="10 + (n - 1) * 35" y="58" width="22" height="3" rx="1.5" />
              </template>
            </template>
            <template v-else-if="wire(i.key) === 'bundle'">
              <rect class="img" x="8" y="14" width="26" height="30" rx="2" /><rect class="img" x="46" y="14" width="26" height="30" rx="2" />
              <rect class="ink" x="37" y="27" width="6" height="2" /><rect class="ink" x="39" y="25" width="2" height="6" />
              <rect class="line" x="80" y="16" width="32" height="3" rx="1.5" /><rect class="line" x="80" y="24" width="24" height="3" rx="1.5" />
              <rect class="acc" x="80" y="36" width="32" height="8" rx="4" />
              <rect class="line" x="8" y="52" width="64" height="3" rx="1.5" />
            </template>
            <template v-else-if="wire(i.key) === 'countdown'">
              <template v-for="n in 4" :key="'c' + n"><rect class="ink" :x="33 + (n - 1) * 14" y="6" width="11" height="11" rx="2" /></template>
              <template v-for="n in 4" :key="n">
                <rect class="img" :x="6 + (n - 1) * 27.5" y="24" width="24" height="28" rx="2" />
                <rect class="acc" :x="6 + (n - 1) * 27.5" y="56" width="14" height="3" rx="1.5" />
              </template>
            </template>
            <template v-else-if="wire(i.key) === 'tiles'">
              <template v-for="n in 3" :key="n">
                <rect class="img" :x="6 + (n - 1) * 37" y="8" width="34" height="46" rx="3" />
                <rect class="ink" :x="12 + (n - 1) * 37" y="58" width="22" height="4" rx="2" />
              </template>
            </template>
            <template v-else-if="wire(i.key) === 'circles'">
              <template v-for="n in 5" :key="n">
                <circle class="img" :cx="16 + (n - 1) * 22" cy="30" r="9" />
                <rect class="line" :x="9 + (n - 1) * 22" y="45" width="14" height="3" rx="1.5" />
              </template>
            </template>
            <template v-else-if="wire(i.key) === 'split'">
              <rect class="img" x="6" y="8" width="52" height="56" rx="3" />
              <rect class="ink" x="66" y="18" width="40" height="5" rx="2" />
              <rect class="line" x="66" y="28" width="46" height="3" rx="1.5" /><rect class="line" x="66" y="34" width="40" height="3" rx="1.5" /><rect class="line" x="66" y="40" width="44" height="3" rx="1.5" />
              <rect class="acc" x="66" y="50" width="22" height="6" rx="3" />
            </template>
            <template v-else-if="wire(i.key) === 'form'">
              <rect class="ink" x="36" y="14" width="48" height="5" rx="2" />
              <rect class="line" x="28" y="24" width="64" height="3" rx="1.5" />
              <rect class="field" x="24" y="36" width="52" height="11" rx="3" />
              <rect class="acc" x="79" y="36" width="18" height="11" rx="3" />
            </template>
            <template v-else-if="wire(i.key) === 'icons'">
              <template v-for="n in 3" :key="n">
                <circle class="acc" :cx="24 + (n - 1) * 36" cy="22" r="6" />
                <rect class="ink" :x="12 + (n - 1) * 36" y="34" width="24" height="4" rx="2" />
                <rect class="line" :x="10 + (n - 1) * 36" y="42" width="28" height="3" rx="1.5" />
                <rect class="line" :x="13 + (n - 1) * 36" y="48" width="22" height="3" rx="1.5" />
              </template>
            </template>
            <template v-else-if="wire(i.key) === 'stats'">
              <rect class="dark" x="0" y="14" width="120" height="44" />
              <template v-for="n in 3" :key="n">
                <rect class="acc" :x="14 + (n - 1) * 36" y="26" width="20" height="8" rx="2" />
                <rect class="soft" :x="12 + (n - 1) * 36" y="40" width="24" height="3" rx="1.5" />
              </template>
            </template>
            <template v-else-if="wire(i.key) === 'band'">
              <rect class="dark" x="0" y="28" width="120" height="16" />
              <template v-for="n in 4" :key="n"><rect class="soft" :x="8 + (n - 1) * 28" y="34.5" width="20" height="3" rx="1.5" /></template>
            </template>
            <template v-else-if="wire(i.key) === 'logos'">
              <rect class="ink" x="40" y="14" width="40" height="4" rx="2" />
              <template v-for="n in 5" :key="n"><rect class="img" :x="8 + (n - 1) * 21.5" y="30" width="18" height="12" rx="2" /></template>
            </template>
            <template v-else-if="wire(i.key) === 'quote'">
              <text class="q" x="52" y="26">&#8220;</text>
              <rect class="line" x="26" y="32" width="68" height="3" rx="1.5" /><rect class="line" x="32" y="38" width="56" height="3" rx="1.5" />
              <template v-for="n in 5" :key="n"><circle class="acc" :cx="48 + (n - 1) * 6" cy="50" r="2" /></template>
              <rect class="ink" x="48" y="56" width="24" height="3" rx="1.5" />
            </template>
            <template v-else-if="wire(i.key) === 'video'">
              <rect class="dark" x="10" y="8" width="100" height="56" rx="3" />
              <circle class="soft" cx="60" cy="36" r="10" />
              <path class="acc" d="M57 31 L66 36 L57 41 Z" />
            </template>
            <template v-else-if="wire(i.key) === 'pins'">
              <rect class="img" x="6" y="6" width="108" height="60" rx="3" />
              <circle class="acc" cx="34" cy="28" r="4" /><circle class="acc" cx="78" cy="44" r="4" /><circle class="acc" cx="92" cy="20" r="4" />
              <rect class="field" x="40" y="22" width="26" height="12" rx="2" />
            </template>
            <template v-else-if="wire(i.key) === 'masonry'">
              <rect class="img" x="6" y="6" width="34" height="38" rx="2" /><rect class="img" x="6" y="48" width="34" height="18" rx="2" />
              <rect class="img" x="43" y="6" width="34" height="22" rx="2" /><rect class="img" x="43" y="32" width="34" height="34" rx="2" />
              <rect class="img" x="80" y="6" width="34" height="30" rx="2" /><rect class="img" x="80" y="40" width="34" height="26" rx="2" />
            </template>
            <template v-else-if="wire(i.key) === 'list'">
              <rect class="ink" x="10" y="8" width="44" height="5" rx="2" />
              <template v-for="n in 4" :key="n">
                <rect class="field" x="10" :y="18 + (n - 1) * 12" width="100" height="9" rx="2" />
                <rect class="line" x="14" :y="21 + (n - 1) * 12" width="50" height="3" rx="1.5" />
                <rect class="acc" x="102" :y="21 + (n - 1) * 12" width="4" height="3" rx="1" />
              </template>
            </template>
            <template v-else-if="wire(i.key) === 'single'">
              <rect class="img" x="6" y="8" width="50" height="56" rx="3" />
              <rect class="line" x="64" y="12" width="20" height="3" rx="1.5" />
              <rect class="ink" x="64" y="20" width="44" height="5" rx="2" />
              <rect class="acc" x="64" y="30" width="16" height="4" rx="2" />
              <rect class="line" x="64" y="39" width="46" height="3" rx="1.5" /><rect class="line" x="64" y="45" width="38" height="3" rx="1.5" />
              <rect class="acc" x="64" y="54" width="40" height="8" rx="4" />
            </template>
            <template v-else-if="wire(i.key) === 'code'">
              <rect class="field" x="10" y="8" width="100" height="56" rx="3" />
              <path class="acc-stroke" d="M26 28 L18 36 L26 44 M94 28 L102 36 L94 44 M66 24 L54 48" />
              <rect class="line" x="34" y="30" width="16" height="3" rx="1.5" /><rect class="line" x="70" y="39" width="16" height="3" rx="1.5" />
            </template>
            <template v-else-if="wire(i.key) === 'map'">
              <rect class="field" x="6" y="8" width="40" height="12" rx="2" /><rect class="field" x="6" y="24" width="40" height="12" rx="2" /><rect class="field" x="6" y="40" width="40" height="12" rx="2" />
              <rect class="img" x="50" y="8" width="64" height="56" rx="3" />
              <circle class="acc" cx="72" cy="28" r="4" /><circle class="acc" cx="96" cy="46" r="4" />
            </template>
            <template v-else>
              <rect class="ink" x="34" y="18" width="52" height="5" rx="2" />
              <rect class="line" x="20" y="30" width="80" height="3" rx="1.5" /><rect class="line" x="26" y="36" width="68" height="3" rx="1.5" /><rect class="line" x="32" y="42" width="56" height="3" rx="1.5" />
            </template>
          </svg>
          <span class="name">{{ i.label }}</span>
          <span class="sub" :class="{ reason: i.disabled }">{{ i.disabled ? i.reason : i.hint }}</span>
        </button>
      </div>
      </template>
    </NDrawerContent>
  </NDrawer>
</template>

<style scoped>
.panes { display: flex; gap: 4px; padding: 10px 20px 0; border-bottom: 1px solid var(--border); background: var(--surface); }
.pane { border: none; background: none; padding: 8px 10px; margin-bottom: -1px; font: inherit; font-size: 13.5px; color: var(--ink-muted); cursor: pointer; border-bottom: 2px solid transparent; }
.pane.on { color: var(--brand-700); border-bottom-color: var(--brand-500, #12A06B); font-weight: 500; }
.top { position: sticky; top: 0; z-index: 1; background: var(--surface); padding: 14px 20px 10px; border-bottom: 1px solid var(--border); display: grid; gap: 10px; }
.cats { display: flex; flex-wrap: wrap; gap: 6px; }
.cat {
  display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 999px; border: 1px solid var(--border);
  background: var(--surface); color: var(--ink); font: inherit; font-size: 12.5px; cursor: pointer;
}
.cat:hover { border-color: var(--brand-300); }
.cat.on { border-color: var(--brand-500, #12A06B); background: var(--brand-50); color: var(--brand-700); }
.cnt { font-size: 11px; color: var(--ink-muted); }
.cat.on .cnt { color: var(--brand-700); }
.grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; padding: 16px 20px 24px; }
.card {
  display: grid; gap: 4px; align-content: start; text-align: start; padding: 8px 8px 10px; border-radius: 10px;
  border: 1px solid var(--border); background: var(--surface); cursor: pointer; font: inherit; color: var(--ink);
}
.card:hover:not(:disabled) { border-color: var(--brand-500, #12A06B); box-shadow: 0 2px 10px rgba(18, 160, 107, .1); }
.card:focus-visible { outline: 2px solid var(--brand-500, #12A06B); outline-offset: 2px; }
.card.off { cursor: not-allowed; opacity: .55; }
.wf { display: block; width: 100%; height: auto; margin-bottom: 4px; }
.wf .bg { fill: #F4F7F5; }
.wf .img { fill: #DDE5E1; }
.wf .field { fill: #FFFFFF; stroke: #DDE5E1; }
.wf .line { fill: #CBD5D0; }
.wf .ink { fill: #8C9A94; }
.wf .dark { fill: #3B4A44; }
.wf .soft { fill: #E9EFEC; }
.wf .acc { fill: var(--brand-500, #12A06B); }
.wf .acc-stroke { fill: none; stroke: var(--brand-500, #12A06B); stroke-width: 3; stroke-linecap: round; stroke-linejoin: round; }
.card.off .wf .acc-stroke { stroke: #B5C0BB; }
.wf .q { fill: var(--brand-500, #12A06B); font: 700 22px Georgia, serif; }
.card.off .wf .acc, .card.off .wf .acc-stroke { fill: none; stroke: var(--brand-500, #12A06B); stroke-width: 3; stroke-linecap: round; stroke-linejoin: round; }
.card.off .wf .acc-stroke { stroke: #B5C0BB; }
.wf .q { fill: #B5C0BB; }
.name { font-size: 13.5px; font-weight: 500; }
.sub { font-size: 12px; color: var(--ink-muted); line-height: 1.45; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.sub.reason { color: var(--ink-muted); font-style: italic; }
</style>
