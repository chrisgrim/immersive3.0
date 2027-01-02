/**
 * Where the search price slider stops, in US dollars. "$1000+" means no
 * upper limit: nearly every ticket costs far less, and letting one dear (or
 * mistyped) listing set the top crams every ordinary price into the slider's
 * first few pixels.
 *
 * Must match EventSearchFilterBuilder::PRICE_TOP (asserted by
 * tests/Feature/Search/PriceFilterUsdTest.php).
 */
export const PRICE_TOP = 1000;

/** An upper limit at or past the top is no limit at all; $0 is one (free only). */
export const isPriceLimit = (max) => Number.isFinite(max) && max >= 0 && max < PRICE_TOP;

/** A price from the address, or NaN unless all of it is a number ("50abc" is not), as the server reads it. */
export const priceParam = (value) => (/^[\d.e+-]+$/i.test(value ?? '') && Number.isFinite(Number(value)) ? Math.trunc(Number(value)) : NaN);

/**
 * The price pair to save with a search. The slider's top is the dearest
 * ticket in the results on screen, so a handle left there means "no limit";
 * saving the number would hold later, dearer events back from the search.
 */
export const savedPrice = ({ price, maxPrice }) => {
    const [min, max] = price ?? [];
    const atTop = Number.isFinite(maxPrice) && max >= maxPrice;

    return [min ?? 0, isPriceLimit(max) && !atTop ? max : null];
};

/**
 * Where the slider ends: the dearest ticket in the results, except when the
 * person's own range reaches that far. A handle at the end reads as "no
 * limit", so an $800 limit over results that stop at $200 needs the full
 * slider to stay a limit.
 */
export const sliderTop = (resultsMax, min, max) => {
    const dearest = resultsMax || 0;
    const reachesEnd = (isPriceLimit(max) && max >= dearest) || (min > 0 && min >= dearest);

    return reachesEnd ? PRICE_TOP : resultsMax || null;
};
