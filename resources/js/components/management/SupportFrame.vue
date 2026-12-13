<script setup lang="ts">
import { computed } from 'vue';
import FinanceFrame from './FinanceFrame.vue';
import type { SupportLink } from '../../lib/support-tickets';

const props = defineProps<{ buildingId?: string; title: string; description: string; resourceKey: string; navigation: SupportLink[] }>();
const initialBuilding = new URLSearchParams(location.search).get('building_id') || '';
const workspace = computed(() => ({
    navigation: props.navigation,
    groups: [{ title: props.description, resources: props.navigation.map(link => link.key) }],
    buildings: [],
}));
</script>

<template>
    <FinanceFrame :workspace="workspace" :resource-key="resourceKey" :title="title" section="پشتیبانی" :building-id="buildingId ?? initialBuilding">
        <template #icon>
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7">
                <path d="M4 13v-2a8 8 0 0 1 16 0v2M4 12H3v6h4v-6H4Zm16 0h1v6h-4v-6h3Zm0 6a4 4 0 0 1-4 4h-4"/>
            </svg>
        </template>
        <slot />
    </FinanceFrame>
</template>
