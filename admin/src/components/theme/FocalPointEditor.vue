<script setup lang="ts">
/**
 * Focal point of a picture: the spot that stays in view when the storefront crops it. Click or drag the
 * dot; phones can have their own spot. Live crops at 16:9 and 4:5 show the result.
 */
import { computed, ref, watch } from 'vue'
import { NButton, NModal, NSwitch, useMessage } from 'naive-ui'
import { errorMessage } from '@/api/http'
import { updateMedia, type MediaItem } from '@/api/theme'
import { t } from '@/i18n'

const show = defineModel<boolean>('show', { required: true })
const props = defineProps<{ item: MediaItem | null }>()
const emit = defineEmits<{ saved: [item: MediaItem] }>()
const message = useMessage()

const desk = ref({ x: 50, y: 50 })
const phone = ref({ x: 50, y: 50 })
const separate = ref(false)
const which = ref<'desktop' | 'mobile'>('desktop')
const saving = ref(false)

watch(() => [show.value, props.item] as const, ([open, item]) => {
  if (!open || !item) return
  desk.value = { x: item.focal_x ?? 50, y: item.focal_y ?? 50 }
  separate.value = item.focal_mobile_x != null && item.focal_mobile_y != null
  phone.value = separate.value ? { x: item.focal_mobile_x!, y: item.focal_mobile_y! } : { ...desk.value }
  which.value = 'desktop'
}, { immediate: true })

const point = computed(() => (which.value === 'mobile' && separate.value ? phone.value : desk.value))
const pos = (p: { x: number; y: number }) => `${p.x}% ${p.y}%`
const clamp = (n: number) => Math.max(0, Math.min(100, Math.round(n)))

const stage = ref<HTMLDivElement>()
let dragging = false
function setFrom(e: PointerEvent) {
  const r = stage.value?.getBoundingClientRect()
  if (!r || !r.width || !r.height) return
  const p = { x: clamp(((e.clientX - r.left) / r.width) * 100), y: clamp(((e.clientY - r.top) / r.height) * 100) }
  if (which.value === 'mobile' && separate.value) phone.value = p
  else desk.value = p
}
function down(e: PointerEvent) { dragging = true; (e.currentTarget as HTMLElement).setPointerCapture?.(e.pointerId); setFrom(e) }
function move(e: PointerEvent) { if (dragging) setFrom(e) }
function up() { dragging = false }
function nudge(e: KeyboardEvent) {
  const step = e.shiftKey ? 10 : 2
  const p = { ...point.value }
  if (e.key === 'ArrowLeft') p.x = clamp(p.x - step)
  else if (e.key === 'ArrowRight') p.x = clamp(p.x + step)
  else if (e.key === 'ArrowUp') p.y = clamp(p.y - step)
  else if (e.key === 'ArrowDown') p.y = clamp(p.y + step)
  else return
  e.preventDefault()
  if (which.value === 'mobile' && separate.value) phone.value = p
  else desk.value = p
}
watch(separate, (on) => { if (on) { phone.value = { ...desk.value }; which.value = 'mobile' } else which.value = 'desktop' })

async function save() {
  if (!props.item) return
  saving.value = true
  try {
    const item = await updateMedia(props.item.id, {
      focal_x: desk.value.x, focal_y: desk.value.y,
      focal_mobile_x: separate.value ? phone.value.x : null, focal_mobile_y: separate.value ? phone.value.y : null,
    })
    emit('saved', { ...props.item, ...item })
    show.value = false
    message.success(t('焦点已保存'))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <NModal v-model:show="show" preset="card" :title="t('设置焦点')" style="max-width: 720px">
    <template v-if="item">
      <p class="hint">{{ t('点击或拖动圆点，选出图片中最重要的位置；店铺裁剪图片时会让这个位置保持可见。') }}</p>
      <div class="row">
        <div class="main">
          <div v-if="separate" class="which" role="tablist">
            <button type="button" role="tab" :class="{ on: which === 'desktop' }" :aria-selected="which === 'desktop'" @click="which = 'desktop'">{{ t('电脑') }}</button>
            <button type="button" role="tab" :class="{ on: which === 'mobile' }" :aria-selected="which === 'mobile'" @click="which = 'mobile'">{{ t('手机') }}</button>
          </div>
          <div ref="stage" class="stage" @pointerdown="down" @pointermove="move" @pointerup="up" @pointercancel="up">
            <img :src="item.url" :alt="item.alt ?? ''" draggable="false" />
            <span class="dot" :style="{ left: point.x + '%', top: point.y + '%' }" role="slider" tabindex="0"
              :aria-label="t('焦点位置')" :aria-valuetext="`${point.x}% ${point.y}%`" @keydown="nudge" />
          </div>
          <label class="sep"><NSwitch v-model:value="separate" size="small" /> {{ t('手机单独设置') }}</label>
        </div>
        <div class="crops">
          <div class="crop-label">16:9</div>
          <div class="crop wide"><img :src="item.url" alt="" :style="{ objectPosition: pos(desk) }" /></div>
          <div class="crop-label">4:5 · {{ separate ? t('手机') : t('电脑和手机') }}</div>
          <div class="crop tall"><img :src="item.url" alt="" :style="{ objectPosition: pos(separate ? phone : desk) }" /></div>
        </div>
      </div>
    </template>
    <template #footer>
      <div class="foot">
        <NButton @click="show = false">{{ t('取消') }}</NButton>
        <NButton type="primary" :loading="saving" @click="save">{{ t('保存') }}</NButton>
      </div>
    </template>
  </NModal>
</template>

<style scoped>
.hint { margin: 0 0 12px; font-size: 12.5px; color: var(--ink-muted); }
.row { display: grid; grid-template-columns: 1fr 180px; gap: 16px; align-items: start; }
.main { display: grid; gap: 8px; }
.which { display: inline-flex; border: 1px solid var(--border); border-radius: 8px; overflow: hidden; justify-self: start; }
.which button { border: none; background: var(--surface); padding: 4px 12px; cursor: pointer; font: inherit; font-size: 12.5px; color: var(--ink-muted); }
.which button.on { background: var(--brand-100); color: var(--brand-700); }
.stage { position: relative; cursor: crosshair; user-select: none; touch-action: none; border-radius: 8px; overflow: hidden; background: #F4F7F5; }
.stage img { display: block; width: 100%; max-height: 420px; object-fit: contain; pointer-events: none; }
.dot {
  position: absolute; width: 22px; height: 22px; margin: -11px 0 0 -11px; border-radius: 50%;
  border: 3px solid #fff; background: var(--brand-500, #12A06B); box-shadow: 0 0 0 1px rgba(0, 0, 0, .25), 0 2px 8px rgba(0, 0, 0, .3); cursor: grab;
}
.dot:focus-visible { outline: 2px solid var(--brand-700); outline-offset: 2px; }
.sep { display: flex; align-items: center; gap: 8px; font-size: 13px; }
.crops { display: grid; gap: 6px; }
.crop-label { font-size: 11.5px; color: var(--ink-muted); }
.crop { overflow: hidden; border-radius: 6px; border: 1px solid var(--border); background: #F4F7F5; }
.crop img { display: block; width: 100%; height: 100%; object-fit: cover; }
.crop.wide { aspect-ratio: 16 / 9; }
.crop.tall { aspect-ratio: 4 / 5; width: 75%; }
.foot { display: flex; justify-content: flex-end; gap: 8px; }
@media (max-width: 640px) { .row { grid-template-columns: 1fr; } }
</style>
