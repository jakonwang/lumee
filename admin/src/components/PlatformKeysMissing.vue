<script setup lang="ts">
/** Store payment settings: a provider the platform hasn't set keys for. Platform staff get a link to set them. */
import { RouterLink } from 'vue-router'
import { useAuth } from '@/stores/auth'
import { t } from '@/i18n'

defineProps<{ provider: string }>()
const auth = useAuth()
</script>

<template>
  <span v-if="auth.user?.is_platform_admin">
    {{ t('平台还没有配置 {0} 密钥。', [provider]) }}
    <RouterLink :to="{ name: 'ops-settings' }">{{ t('去平台设置填写') }}</RouterLink>
  </span>
  <span v-else>{{ t('平台还没有开通 {0}，开通后即可开启。', [provider]) }}</span>
</template>
