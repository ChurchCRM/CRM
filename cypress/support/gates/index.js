import { ADMIN_GATES } from "./admin";
import { EVENT_GATES } from "./event";
import { FINANCE_GATES } from "./finance";
import { FUNDRAISER_GATES } from "./fundraiser";
import { GROUPS_GATES } from "./groups";
import { NOTES_GATES } from "./notes";
import { ADDRESS_SUGGESTION_GATES, EMAIL_GATES, FAMILY_CREATE_GATES, PEOPLE_GATES, RECORD_GATES, SIGN_IN_EMAIL_GATES, STATUS_MISMATCH_GATES } from "./people";
import { PLACES_GATES } from "./places";

export const GATES = [
    ...ADMIN_GATES,
    ...FINANCE_GATES,
    ...FUNDRAISER_GATES,
    ...GROUPS_GATES,
    ...NOTES_GATES,
    ...PEOPLE_GATES,
    ...RECORD_GATES,
    ...FAMILY_CREATE_GATES,
    ...SIGN_IN_EMAIL_GATES,
    ...STATUS_MISMATCH_GATES,
    ...ADDRESS_SUGGESTION_GATES,
    ...EMAIL_GATES,
    ...EVENT_GATES,
    ...PLACES_GATES,
];
