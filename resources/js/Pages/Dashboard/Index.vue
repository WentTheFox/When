<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { BCard } from 'bootstrap-vue-next';
import AgendaWidget from '../../dashboard/AgendaWidget.vue';
import AvailabilityStats from '../../dashboard/AvailabilityStats.vue';
import ConnectionsGraph from '../../dashboard/ConnectionsGraph.vue';
import PageHeader from '../../Components/PageHeader.vue';
import DashboardLayout from '../../Layouts/DashboardLayout.vue';

defineOptions({ layout: DashboardLayout });

interface UnsupportedLocale {
  language: string;
  count: number;
}

defineProps<{
  userName: string;
  shareLinkCount: number;
  usersCount: number;
  connectionCount: number;
  hasCalendarUrl: boolean;
  unsupportedVisitorLocales: UnsupportedLocale[];
}>();

/** Best-effort human-readable name for a bare BCP-47 language subtag (e.g. "sq" -> "Albanian") — Intl.DisplayNames can throw on a code it doesn't recognize, so this just falls back to the raw code rather than the widget erroring out. */
function languageName(code: string): string {
  try {
    return new Intl.DisplayNames(['en'], { type: 'language' }).of(code) ?? code;
  } catch {
    return code;
  }
}
</script>

<template>
  <Head title="Dashboard" />

  <PageHeader
    :title="`Welcome, ${userName}`"
    subtitle="Your share links, connections and availability at a glance."
  />

  <div v-if="unsupportedVisitorLocales.length" class="alert alert-danger">
    <h2 class="h6 mb-2">Visitors are using languages this app doesn't support yet</h2>
    <ul class="mb-0">
      <li v-for="entry in unsupportedVisitorLocales" :key="entry.language">
        {{ languageName(entry.language) }} ({{ entry.language }}) — {{ entry.count }}
        visit{{ entry.count === 1 ? '' : 's' }}
      </li>
    </ul>
  </div>

  <div v-if="!hasCalendarUrl" class="alert alert-info">
    You haven't added a calendar yet. Head to
    <Link href="/settings">Settings</Link>
    to
    paste your calendar's ICS URL and preview it.
  </div>

  <div class="row">
    <div class="col-md-8 mb-3">
      <BCard class="h-100">
        <div class="row justify-content-center text-center text-md-start">
          <div class="col-6 col-sm-4 col-md mb-3 mb-md-0">
            <h2 class="h5">Connections</h2>
            <p class="display-4 mb-2">{{ connectionCount }}</p>
          </div>
          <div class="col-6 col-sm-4 col-md mb-3 mb-md-0">
            <h2 class="h5">Share links</h2>
            <p class="display-4 mb-2">{{ shareLinkCount }}</p>
          </div>
          <div class="col-6 col-sm-4 col-md mb-3 mb-md-0">
            <h2 class="h5">Global users</h2>
            <p class="display-4 mb-2">{{ usersCount }}</p>
          </div>
        </div>
        <template #footer>
          <Link href="/dashboard/connections" class="btn btn-outline-secondary btn-sm">Manage</Link>
        </template>
      </BCard>
    </div>
    <div class="col-md-4 mb-3">
      <div class="card h-100">
        <div class="card-body">
          <h2 class="h5">Settings</h2>
          <p class="small text-muted mb-2">Calendar, sleep windows, page colors, and more.</p>
        </div>
        <div class="card-footer">
          <Link href="/settings" class="btn btn-outline-secondary btn-sm">Open</Link>
        </div>
      </div>
    </div>
  </div>

  <div class="row g-4">
    <div v-if="hasCalendarUrl" class="col-md-6">
      <BCard class="h-100">
        <h2 class="h5 mb-3">Today and tomorrow</h2>
        <AgendaWidget />
      </BCard>
    </div>

    <div class="col-md-6">
      <BCard v-if="hasCalendarUrl" class="h-100">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h2 class="h5 mb-0">Availability</h2>
          <Link href="/settings" class="btn btn-sm btn-outline-secondary">Manage</Link>
        </div>
        <AvailabilityStats />
      </BCard>
    </div>

    <div class="col-md-6">
      <BCard class="h-100" body-class="d-flex flex-column">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h2 class="h5 mb-0">Connections</h2>
          <div class="d-flex gap-2">
            <Link v-if="connectionCount > 0" href="/dashboard/connections?tab=map" class="btn btn-sm btn-outline-secondary">Open map</Link>
            <Link href="/dashboard/connections" class="btn btn-sm btn-outline-secondary">Manage</Link>
          </div>
        </div>
        <p v-if="connectionCount === 0" class="text-muted mb-0">
          No connections tracked yet. Add some on the
          <Link href="/dashboard/connections">Connections page</Link>
          to see your network graph
          here.
        </p>
        <ConnectionsGraph v-else />
      </BCard>
    </div>
  </div>
</template>
