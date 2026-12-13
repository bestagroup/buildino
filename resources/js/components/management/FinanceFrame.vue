<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { InvoiceWorkspace } from '../../lib/invoice-workspace';
import '../../../css/finance-workspace.css';
const props = defineProps<{ title: string; resourceKey: string; section?: string; workspace: {
    navigation: InvoiceWorkspace['navigation'];
    groups: InvoiceWorkspace['groups'];
    chargeTabs?: string[];
    buildings: { id: number; title: string }[];
}; buildingId: string }>();
const groups = computed(() => props.workspace.groups ?? []);
const group = computed(() => groups.value.find(item => item.resources.includes(props.resourceKey)));
const links = computed(() => {
    const keys = props.workspace.chargeTabs?.includes(props.resourceKey) ? props.workspace.chargeTabs : group.value?.resources ?? [props.resourceKey];
    return keys.flatMap(key => props.workspace.navigation.filter(item => item.key === key));
});
const url = (href: string) => props.buildingId ? href + '?building_id=' + encodeURIComponent(props.buildingId) : href;
</script>
<template>
    <Head :title="title" />
    <div class="ownership-page finance-page" data-finance-page>
        <nav class="finance-breadcrumb" aria-label="مسیر صفحه"><a :href="url('/management')">داشبورد</a><span>/</span><span>{{ section || 'امور مالی' }}</span><span>/</span><strong>{{ title }}</strong></nav>
        <header class="ownership-hero"><div class="ownership-hero__icon" aria-hidden="true"><slot name="icon"><svg v-if="!section" width="27" height="27" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="3" y="5" width="18" height="15" rx="3"/><path d="M17 5V3H6a3 3 0 0 0-3 3m13 5h5v5h-5a2.5 2.5 0 0 1 0-5Z"/></svg><svg v-else width="27" height="27" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M5 3h10l4 4v14H5zM9 10h6M9 14h6M9 18h4"/></svg></slot></div><div><h2>{{ title }}</h2><p>{{ group?.title }}<template v-if="workspace.buildings.find(item => String(item.id) === buildingId)"> · {{ workspace.buildings.find(item => String(item.id) === buildingId)?.title }}</template></p></div></header>
        <nav class="finance-navigation" :aria-label="section || 'بخش‌های مالی'" >
            <div class="finance-tabs"><a v-for="item in links" :key="item.key" :href="url(item.url)" :aria-current="item.key === resourceKey ? 'page' : undefined">{{ item.title }}</a></div>
        </nav>
        <slot />
    </div>
</template>
