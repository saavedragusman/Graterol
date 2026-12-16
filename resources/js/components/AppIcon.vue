<script setup lang="ts">
// Íconos en SVG en línea, estilo Lucide, trazo de 2 px. Sin librería ni CDN (BR-26).
import { computed } from 'vue';

export type IconName =
    | 'arrow-left'
    | 'alert-triangle'
    | 'check'
    | 'info'
    | 'chevron-right'
    | 'package'
    | 'truck'
    | 'scale'
    | 'search'
    | 'scan-barcode'
    | 'shopping-cart'
    | 'x'
    | 'plus'
    | 'minus'
    | 'backspace'
    | 'trash'
    | 'receipt'
    | 'user'
    | 'home'
    | 'scissors'
    | 'bar-chart'
    | 'wifi'
    | 'wifi-off'
    | 'refresh-cw'
    | 'clock'
    | 'lock'
    | 'tag'
    | 'wallet'
    | 'banknotes'
    | 'currency-dollar'
    | 'smartphone'
    | 'credit-card'
    | 'building-library'
    | 'arrow-left-right'
    | 'bolt'
    | 'download'
    | 'bell'
    | 'volume-2'
    | 'volume-x';

const paths: Record<IconName, string[]> = {
    'arrow-left': ['M19 12H5', 'M11 18l-6-6 6-6'],
    'alert-triangle': ['M12 3 2 20h20z', 'M12 10v4', 'M12 17h.01'],
    check: ['M20 6 9 17l-5-5'],
    info: ['M3 12a9 9 0 1 0 18 0a9 9 0 1 0-18 0', 'M12 11v5', 'M12 8h.01'],
    'chevron-right': ['m9 18 6-6-6-6'],
    package: ['M21 8l-9-5-9 5v8l9 5 9-5z', 'M3.3 7.5 12 12.5l8.7-5', 'M12 22V12'],
    truck: [
        'M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2',
        'M15 18H9',
        'M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.624l-3.48-4.35A1 1 0 0 0 17.52 8H14',
        'M15 18a2 2 0 1 0 4 0a2 2 0 1 0-4 0',
        'M5 18a2 2 0 1 0 4 0a2 2 0 1 0-4 0',
    ],
    scale: ['M5 21h14', 'M12 3v18', 'M5 7h14', 'M5 7l-3 7a3 3 0 0 0 6 0z', 'M19 7l-3 7a3 3 0 0 0 6 0z'],
    search: ['M11 4a7 7 0 1 0 0 14a7 7 0 1 0 0-14', 'm20 20-3.5-3.5'],
    'scan-barcode': ['M3 7V4h3', 'M21 7V4h-3', 'M3 17v3h3', 'M21 17v3h-3', 'M7 8v8', 'M10 8v8', 'M13 8v8', 'M17 8v8'],
    'shopping-cart': [
        'M2 3h3l2.6 12.4a1 1 0 0 0 1 .8h9.7a1 1 0 0 0 1-.8L21 7H6',
        'M9 20a1.5 1.5 0 1 0 0 .01',
        'M18 20a1.5 1.5 0 1 0 0 .01',
    ],
    x: ['M6 6l12 12', 'M18 6 6 18'],
    plus: ['M12 5v14', 'M5 12h14'],
    minus: ['M5 12h14'],
    backspace: ['M21 5H8l-6 7 6 7h13z', 'm12 9 6 6', 'm18 9-6 6'],
    trash: ['M3 6h18', 'M8 6V4h8v2', 'M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6', 'M10 11v6', 'M14 11v6'],
    receipt: ['M6 2h12v20l-3-2-3 2-3-2-3 2z', 'M9 7h6', 'M9 11h6', 'M9 15h4'],
    user: ['M12 4a4 4 0 1 0 0 8a4 4 0 1 0 0-8', 'M4 21a8 8 0 0 1 16 0'],
    home: ['M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z'],
    scissors: ['M4 20l7-7', 'M11 13 19 5a2 2 0 0 1 2 2l-7 9z'],
    'bar-chart': ['M4 20V10', 'M10 20V4', 'M16 20v-7', 'M22 20H2'],
    wifi: ['M5 12.55a11 11 0 0 1 14.08 0', 'M1.42 9a16 16 0 0 1 21.16 0', 'M8.53 16.11a6 6 0 0 1 6.95 0', 'M12 20h.01'],
    'wifi-off': [
        'M2 2l20 20',
        'M8.5 16.5a5 5 0 0 1 7 0',
        'M2 8.82a15 15 0 0 1 4.17-2.65',
        'M10.66 5c4.01-.36 8.14.9 11.34 3.76',
        'M16.85 11.25a10 10 0 0 1 2.22 1.68',
        'M5 13a10 10 0 0 1 5.24-2.76',
        'M12 20h.01',
    ],
    'refresh-cw': ['M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8', 'M3 3v5h5', 'M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16', 'M16 16h5v5'],
    clock: ['M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18', 'M12 7v5l3 2'],
    lock: ['M5 11h14a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2z', 'M7 11V7a5 5 0 0 1 10 0v4'],
    tag: ['M12 2H2v10l9.29 9.29a1 1 0 0 0 1.42 0l8.58-8.58a1 1 0 0 0 0-1.42z', 'M7 7h.01'],
    wallet: ['M3 7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z', 'M16 12h5', 'M16 12a1 1 0 1 0 0 .01'],
    banknotes: ['M4 6h16a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2z', 'M12 9.5a2.5 2.5 0 1 0 0 5a2.5 2.5 0 1 0 0-5', 'M6 12h.01', 'M18 12h.01'],
    'currency-dollar': ['M12 2v20', 'M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6'],
    smartphone: ['M9 2h6a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z', 'M11 18h2'],
    'credit-card': ['M4 5h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z', 'M2 10h20'],
    'building-library': ['M3 21h18', 'M3 10h18', 'M5 6l7-3 7 3', 'M4 10v11', 'M20 10v11', 'M8 14v3', 'M12 14v3', 'M16 14v3'],
    'arrow-left-right': ['M4 7h16', 'M4 7l4-4', 'M20 17H4', 'M20 17l-4 4'],
    bolt: ['M13 2 3 14h9l-1 8 10-12h-9z'],
    download: ['M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4', 'M7 10l5 5 5-5', 'M12 15V3'],
    bell: [
        'M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9',
        'M10.3 21a1.94 1.94 0 0 0 3.4 0',
    ],
    'volume-2': [
        'M11 5 6 9H2v6h4l5 4z',
        'M15.54 8.46a5 5 0 0 1 0 7.07',
        'M19.07 4.93a10 10 0 0 1 0 14.14',
    ],
    'volume-x': [
        'M11 5 6 9H2v6h4l5 4z',
        'M22 9l-6 6',
        'M16 9l6 6',
    ],
};

const props = withDefaults(defineProps<{ name: IconName; size?: number }>(), { size: 22 });

const shapes = computed(() => paths[props.name]);
</script>

<template>
    <svg
        :width="size"
        :height="size"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
        class="shrink-0"
    >
        <path v-for="d in shapes" :key="d" :d="d" />
    </svg>
</template>
