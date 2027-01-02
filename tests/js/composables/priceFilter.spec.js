import { describe, it, expect } from 'vitest';
import { PRICE_TOP, isPriceLimit, priceParam, savedPrice, sliderTop } from '@/composables/priceFilter';

describe('isPriceLimit', () => {
    it('is a limit below the slider\'s top, $0 included (free only)', () => {
        expect(isPriceLimit(0)).toBe(true);
        expect(isPriceLimit(50)).toBe(true);
        expect(isPriceLimit(PRICE_TOP - 1)).toBe(true);
    });

    it('is no limit at the top, past it (old links and saved searches), or when unset', () => {
        for (const max of [PRICE_TOP, 720000, null, undefined, NaN]) {
            expect(isPriceLimit(max)).toBe(false);
        }
    });
});

describe('savedPrice', () => {
    it('saves no limit for a handle left at the slider\'s top, whatever the top is', () => {
        expect(savedPrice({ price: [0, 200], maxPrice: 200 })).toEqual([0, null]);
        expect(savedPrice({ price: [20, 1000], maxPrice: 1000 })).toEqual([20, null]);
        expect(savedPrice({ price: [0, null], maxPrice: null })).toEqual([0, null]);
    });

    it('saves a limit the person chose, $0 included', () => {
        expect(savedPrice({ price: [0, 150], maxPrice: 200 })).toEqual([0, 150]);
        expect(savedPrice({ price: [0, 0], maxPrice: 200 })).toEqual([0, 0]);
    });
});

describe('sliderTop', () => {
    it('ends at the dearest result when the range sits inside it', () => {
        expect(sliderTop(200, 0, null)).toBe(200);
        expect(sliderTop(200, 20, 150)).toBe(200);
        expect(sliderTop(200, 0, 0)).toBe(200);
        expect(sliderTop(0, 0, null)).toBe(null);
    });

    it('opens up when the range reaches the end, so a chosen limit survives saving', () => {
        expect(sliderTop(200, 0, 800)).toBe(PRICE_TOP);
        expect(sliderTop(200, 0, 200)).toBe(PRICE_TOP);
        expect(sliderTop(100, 200, null)).toBe(PRICE_TOP);
        expect(sliderTop(0, 0, 50)).toBe(PRICE_TOP);
        expect(savedPrice({ price: [0, 800], maxPrice: sliderTop(200, 0, 800) })).toEqual([0, 800]);
    });
});

describe('priceParam', () => {
    it('reads a whole number from the address and refuses anything else', () => {
        expect(priceParam('50')).toBe(50);
        expect(priceParam('50.75')).toBe(50);
        expect(priceParam('0')).toBe(0);
        for (const value of ['50abc', 'abc', '', ' ', '1e999', '0b110010', '0x32', null]) {
            expect(priceParam(value)).toBeNaN();
        }
    });
});
