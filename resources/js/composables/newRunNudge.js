// "Want to start this as a new run?" A suggestion on saving the Dates or
// Location step of a published listing, when the city changes or the new
// dates only start more than 90 days after its last one. It blocks nothing.
const NEW_RUN_GAP_DAYS = 90;

const dayOf = (value) => new Date(String(value).slice(0, 10)).getTime();

export function wantsNewRun(event, step, submitData, savedCity) {
    if (event.status !== 'p') return false;

    if (step === 'Location') {
        // A picked venue sends no address: the form holds the city it brought.
        const city = submitData?.location?.city ?? event.location?.city;
        return Boolean(city && savedCity && city.trim().toLowerCase() !== savedCity.trim().toLowerCase());
    }

    if (step === 'Dates' && event.closingDate) {
        // A gap, not a long run: a show extended straight on into next year
        // has its first new date right after the old last one.
        const closing = dayOf(event.closingDate);
        const added = (submitData?.dateArray ?? []).map(dayOf).filter((day) => day > closing);
        return added.length > 0 && Math.min(...added) > closing + NEW_RUN_GAP_DAYS * 86400000;
    }

    return false;
}
