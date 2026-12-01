<template>
    <!-- Capacity, as Airbnb's price range: a thin line with two round handles,
         then Minimum and Maximum boxes under it that can be typed in too. The
         top end is 1000, shown as "1000+". Optional: nothing is saved until a
         handle is moved or a number typed, and Clear takes it back off. Moving
         one handle sets that end only: the top alone reads "Up to 80", the
         bottom alone "At least 50". -->
    <div data-venue-capacity>
        <div class="px-[1.6rem]">
            <VueSlider
                v-model="positions"
                :min="0"
                :max="STOPS.length - 1"
                :interval="1"
                tooltip="none"
                :enable-cross="false"
                :dot-size="32"
                :height="2"
                :rail-style="{ backgroundColor: '#dddddd' }"
                :process-style="{ backgroundColor: isSet ? '#222222' : '#dddddd' }"
                :dot-style="{ backgroundColor: '#ffffff', border: '1px solid #b0b0b0', boxShadow: '0 2px 4px rgba(0,0,0,0.18)' }"
                :tooltip-formatter="[(i) => `Minimum capacity ${spoken(min, i)}`, (i) => `Maximum capacity ${spoken(max, i)}`]"
                class="py-[1.6rem]"
            />
        </div>

        <div class="mt-[2.4rem] flex items-center gap-[1.6rem]">
            <label v-for="end in ENDS" :key="end.key" class="flex-1 flex flex-col items-center px-[2rem] py-[1rem] rounded-full border border-[#b0b0b0] focus-within:border-[#222222] focus-within:shadow-focus-black cursor-text">
                <span class="text-[1.2rem] leading-[1.6rem] text-[#6a6a6a] font-normal">{{ end.label }}</span>
                <input
                    :value="shown(end.key)"
                    type="text"
                    inputmode="numeric"
                    autocomplete="off"
                    :placeholder="end.placeholder"
                    class="w-full p-0 border-0 bg-transparent text-center text-[1.6rem] leading-[2.2rem] font-normal text-[#222222] focus:ring-0 focus:outline-none"
                    :data-capacity="end.key"
                    @change="typed(end.key, $event)"
                >
            </label>
        </div>

        <div class="mt-[1.2rem] flex items-center justify-between min-h-[2.4rem]">
            <p class="text-[1.4rem] text-[#6a6a6a] font-normal">{{ isSet ? summary : 'Not set yet. Drag the circles or type the numbers.' }}</p>
            <button v-if="isSet" type="button" class="text-[1.4rem] font-semibold text-[#222222] underline" data-capacity-clear @click="clear">Clear</button>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import VueSlider from 'vue-slider-component';
import 'vue-slider-component/theme/default.css';
import { CAPACITY_TOP as TOP, capacityLine } from './amenity-icons.js';

// Where the handles can stop: every number to 100 (most venues are small),
// then tens to 500, then fifties to 1000+. A typed number is kept as typed;
// the handle just sits at the nearest stop.
const STOPS = [
    ...Array.from({ length: 100 }, (_, i) => i + 1),
    ...Array.from({ length: 40 }, (_, i) => 110 + i * 10),
    ...Array.from({ length: 10 }, (_, i) => 550 + i * 50),
];

const ENDS = [
    { key: 'min', label: 'Minimum', placeholder: '1' },
    { key: 'max', label: 'Maximum', placeholder: `${TOP}+` },
];

const min = defineModel('min', { type: Number, default: null });
const max = defineModel('max', { type: Number, default: null });

const isSet = computed(() => min.value !== null || max.value !== null);

const nearest = (value) => {
    let best = 0;
    STOPS.forEach((stop, i) => {
        if (Math.abs(stop - value) < Math.abs(STOPS[best] - value)) best = i;
    });
    return best;
};

const positions = computed({
    get: () => [nearest(min.value ?? 1), nearest(max.value ?? TOP)],
    // Only the end that moved: a typed 105 at the other end stays 105, and an
    // end never set stays unset. A moved end stops at the other end's real
    // number: dragging the top down to 100 against a typed 105 gives 105, not 105 to 100.
    set: ([low, high]) => {
        const [wasLow, wasHigh] = positions.value;
        if (low !== wasLow) min.value = max.value !== null ? Math.min(STOPS[low], max.value) : STOPS[low];
        if (high !== wasHigh) max.value = min.value !== null ? Math.max(STOPS[high], min.value) : STOPS[high];
    },
});

// What a screen reader says for a handle: people, not the stop's number.
// (The template hands over the number itself, not the model.)
const spoken = (saved, index) => {
    if (saved === null && (index === 0 || index === STOPS.length - 1)) return 'not set';
    const value = saved !== null && nearest(saved) === index ? saved : STOPS[index];
    return value >= TOP ? `${TOP} or more` : String(value);
};

const shown = (key) => {
    const value = key === 'min' ? min.value : max.value;
    return value === null ? '' : (value >= TOP ? `${TOP}+` : String(value));
};

const summary = computed(() => capacityLine(min.value, max.value));

// A typed number: digits only, 1 to 1000; the other end moves if they would cross.
const typed = (key, event) => {
    // "1,250" is 1250; "12.5" is 12; "-40" is 1 (the smallest).
    const number = Number.parseInt(String(event.target.value).replace(/[,\s]/g, ''), 10);
    const value = Number.isNaN(number) ? null : Math.min(TOP, Math.max(1, number));
    if (key === 'min') {
        min.value = value;
        if (value !== null && max.value !== null && max.value < value) max.value = value;
    } else {
        max.value = value;
        if (value !== null && min.value !== null && min.value > value) min.value = value;
    }
    // Shows the tidied number even when the model did not change (typed "abc", or 2000 at the top already).
    event.target.value = shown(key);
};

const clear = () => {
    min.value = null;
    max.value = null;
};
</script>
