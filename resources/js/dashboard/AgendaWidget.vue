<script setup lang="ts">
/** The /free page's mobile agenda, for the owner: today and tomorrow (DashboardController::agenda). */
import { TZDate } from '@date-fns/tz';
import axios from 'axios';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useResolvedTheme } from '../composables/useTheme';
import AgendaView from '../free/AgendaView.vue';
import type { EventSlot } from '../free/nuxt-blocks';
import { pageIcons, pageStyle } from '../free/pageTheme';
import type { PageColors, PageIcons } from '../free/pageTheme';
import ViewErrorBoundary from '../free/ViewErrorBoundary.vue';

interface AgendaResponse {
  error?: string;
  events: EventSlot[];
  timezone: string | null;
  colors: PageColors;
  icons: PageIcons;
}

const resolvedTheme = useResolvedTheme();
const data = ref<AgendaResponse | null>(null);
const failed = ref(false);
const now = ref(new Date());

const timezone = computed(() => data.value?.timezone ?? Intl.DateTimeFormat().resolvedOptions().timeZone);
const zonedNow = computed(() => new TZDate(now.value, timezone.value));
const days = computed(() => [0, 1].map(offset => new TZDate(
  zonedNow.value.getFullYear(), zonedNow.value.getMonth(), zonedNow.value.getDate() + offset, 12, timezone.value,
)));
const currentTimePct = computed(() => ((zonedNow.value.getHours() * 60 + zonedNow.value.getMinutes()) / 1440) * 100);

let timer: ReturnType<typeof setInterval> | undefined;

onMounted(async () => {
  timer = setInterval(() => {
    now.value = new Date();
  }, 30_000);

  try {
    const response = await axios.get<AgendaResponse>('/dashboard/agenda');
    if (response.data.error) failed.value = true;
    else data.value = response.data;
  } catch (error) {
    console.error(error);
    failed.value = true;
  }
});
onUnmounted(() => clearInterval(timer));
</script>

<template>
  <p v-if="failed" class="text-muted mb-0">Couldn't load your calendar. Please try again later.</p>
  <p v-else-if="!data" class="text-muted mb-0">
    <span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true" />Loading…
  </p>
  <div v-else class="wtf-agenda-widget" :style="pageStyle(data.colors, resolvedTheme)">
    <ViewErrorBoundary label="agenda">
      <AgendaView
        :days="days"
        :events="data.events"
        :icons="pageIcons(data.icons)"
        :pending="false"
        :has-error="false"
        :timezone="timezone"
        :show-blocks="true"
        :show-current-time="true"
        :current-time-pct="currentTimePct"
      />
    </ViewErrorBoundary>
  </div>
</template>
