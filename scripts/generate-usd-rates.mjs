/**
 * Regenerates resources/data/usd-rates.json — how many units of each ticket
 * currency one US dollar buys — for the search price filter, which compares
 * every listing in rough dollars (App\Support\Currency::toUsd).
 *
 *   node scripts/generate-usd-rates.mjs
 *
 * Rough is the point: the filter sorts a $40 ticket from a $400 one, so a
 * refresh a few times a year is plenty. Listings never show a converted
 * price. After deploying new rates, re-index the listings not priced in
 * dollars (see "Price filter" in CLAUDE.md).
 *
 * Rates: github.com/fawazahmed0/exchange-api, CC0.
 */
import { readFileSync, writeFileSync } from 'node:fs';

const SOURCE = 'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/usd.json';

const codes = JSON.parse(readFileSync(new URL('../resources/data/currencies.json', import.meta.url)));
const response = await fetch(SOURCE);
if (!response.ok) throw new Error(`${SOURCE} answered ${response.status}`);
const { date, usd } = await response.json();

const missing = codes.filter((code) => !(usd[code.toLowerCase()] > 0));
if (missing.length) throw new Error(`No rate for ${missing.join(', ')}; file left as it was.`);

const rates = Object.fromEntries(codes.map((code) => [code, Number(usd[code.toLowerCase()].toPrecision(4))]));
rates.USD = 1;

writeFileSync(
    new URL('../resources/data/usd-rates.json', import.meta.url),
    JSON.stringify({ date, rates }, null, 1) + '\n',
);

console.log(`${codes.length} rates written, as of ${date}.`);
