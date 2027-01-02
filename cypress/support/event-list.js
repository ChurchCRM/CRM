/**
 * GET /api/events lists the events within 12 months of today unless the
 * request gives start and end (#14030). Specs that look up or clean up the
 * events they create ask for the whole calendar, so they pass on any date.
 */
export const ALL_EVENTS = "/api/events?start=1900-01-01&end=2100-12-31";
