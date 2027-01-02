const allow = ["church-admin", "core-administrator", "staff-all-but-admin", "office-staff"];
const deny = ["finance-only", "finance-no-fundraisers", "groups-only", "notes-only-staff", "zero-permission-staff"];

const row = (id, url) => ({
    id,
    audience: "standard",
    classification: "people-records",
    api: { method: "GET", url },
    allow,
    deny,
});

export const PEOPLE_GATES = [
    row("people-properties-person-definitions-api", "/api/people/properties/person"),
    row("people-properties-family-definitions-api", "/api/people/properties/family"),
    row("people-properties-person-api", "/api/people/properties/person/2"),
    row("people-properties-family-api", "/api/people/properties/family/1"),
];

// Per-route record gates. A refused call stops in the middleware, so every refusal is safe to
// send to a seeded record. A route that mutates is denyOnly: the runner sends it to the refused
// personas and leaves the allowed ones to the functional specs.
const editAllow = ["church-admin", "core-administrator", "staff-all-but-admin", "office-staff"];
const editDeny = ["finance-no-fundraisers", "groups-only", "zero-permission-staff"];
const deleteAllow = ["church-admin", "core-administrator", "staff-all-but-admin", "finance-no-fundraisers"];
const deleteDeny = ["office-staff", "zero-permission-staff"];

const recordRow = (id, method, url, gate, body = {}) => ({
    id,
    audience: "standard",
    classification: gate === "delete" ? "record-delete" : "record-edit",
    api: { method, url, body },
    denyOnly: true,
    allow: gate === "delete" ? deleteAllow : editAllow,
    deny: gate === "delete" ? deleteDeny : editDeny,
});

// Edit Records on an API group and on its page (Email needs attention, address suggestions).
const editRecordsRow = (id, probe) => ({
    id,
    audience: "standard",
    classification: "people-records",
    ...probe,
    allow: editAllow,
    deny: editDeny,
});

export const SIGN_IN_EMAIL_GATES = [
    editRecordsRow("sign-in-email-api", { api: { method: "GET", url: "/api/persons/sign-in-email/attention/counts" } }),
    editRecordsRow("sign-in-email-page", { page: "/people/sign-in-email" }),
];

export const ADDRESS_SUGGESTION_GATES = [
    editRecordsRow("address-suggestions-api", { api: { method: "GET", url: "/api/address-suggestions" } }),
    editRecordsRow("address-suggestions-page", { page: "/people/address-suggestions" }),
];

export const STATUS_MISMATCH_GATES = [
    {
        id: "status-mismatches-page",
        audience: "standard",
        classification: "people-records",
        page: "/people/reports/status-mismatches",
        allow: editAllow,
        deny: editDeny,
    },
];

// Adding a person or family is its own gate: Add Records, not Edit Records.
const addAllow = ["church-admin", "core-administrator", "staff-all-but-admin", "office-staff"];
const addDeny = ["finance-only", "finance-no-fundraisers", "groups-only", "notes-only-staff", "zero-permission-staff"];

export const RECORD_CREATE_GATES = [
    {
        id: "family-create-api",
        audience: "standard",
        classification: "record-add",
        api: { method: "POST", url: "/api/families", body: {} },
        denyOnly: true,
        allow: addAllow,
        deny: addDeny,
    },
    {
        id: "family-wizard-page",
        audience: "standard",
        classification: "record-add",
        page: "/people/family/wizard",
        allow: addAllow,
        deny: addDeny,
    },
    {
        id: "person-create-api",
        audience: "standard",
        classification: "record-add",
        api: { method: "POST", url: "/api/persons", body: {} },
        denyOnly: true,
        allow: addAllow,
        deny: addDeny,
    },
    {
        id: "person-wizard-page",
        audience: "standard",
        classification: "record-add",
        page: "/people/person/wizard",
        allow: addAllow,
        deny: addDeny,
    },
];

export const RECORD_GATES = [
    recordRow("person-photo-upload-api", "POST", "/api/person/2/photo", "edit"),
    recordRow("why-came-api", "POST", "/api/person/2/why-came", "edit"),
    recordRow("person-activate-api", "POST", "/api/person/2/activate/false", "edit"),
    recordRow("person-directory-api", "POST", "/api/person/2/directory", "edit", { listed: false }),
    recordRow("person-role-api", "POST", "/api/person/2/role/1", "edit"),
    recordRow("person-approve-review-api", "POST", "/api/person/2/approve-review", "edit"),
    recordRow("person-add-to-cart-api", "POST", "/api/person/2/addToCart", "edit"),
    recordRow("person-photo-delete-api", "DELETE", "/api/person/2/photo", "delete"),
    recordRow("person-delete-api", "DELETE", "/api/person/2", "delete"),
    recordRow("person-important-date-add-api", "POST", "/api/person/2/important-dates", "edit"),
    recordRow("person-important-date-update-api", "PUT", "/api/person/2/important-dates/1", "edit"),
    recordRow("person-important-date-remove-api", "DELETE", "/api/person/2/important-dates/1", "edit"),
    recordRow("family-important-date-add-api", "POST", "/api/family/1/important-dates", "edit"),
    recordRow("family-important-date-update-api", "PUT", "/api/family/1/important-dates/1", "edit"),
    recordRow("family-important-date-remove-api", "DELETE", "/api/family/1/important-dates/1", "edit"),
    recordRow("family-photo-upload-api", "POST", "/api/family/1/photo", "edit"),
    recordRow("family-photo-delete-api", "DELETE", "/api/family/1/photo", "edit"),
    recordRow("family-verify-api", "POST", "/api/family/1/verify", "edit"),
    recordRow("family-verify-now-api", "POST", "/api/family/1/verify/now", "edit"),
    recordRow("family-activate-api", "POST", "/api/family/1/activate/false", "edit"),
    recordRow("family-approve-review-api", "POST", "/api/family/1/approve-review", "edit"),
    recordRow("family-geocode-api", "POST", "/api/family/1/geocode", "edit"),
    recordRow("family-relationship-create-api", "POST", "/api/family/1/relationships", "edit", { relatedFamilyId: 2, type: "sibling" }),
    recordRow("family-relationship-next-of-kin-api", "PATCH", "/api/family/1/relationships/1", "edit", { nextOfKin: true }),
    recordRow("family-relationship-delete-api", "DELETE", "/api/family/1/relationships/1", "edit"),
    recordRow("geocoder-address-api", "POST", "/api/geocoder/address", "edit", { address: "1 Main St" }),
    recordRow("address-suggestion-accept-api", "POST", "/api/address-suggestions/1/accept", "edit"),
    recordRow("address-suggestion-dismiss-api", "POST", "/api/address-suggestions/1/dismiss", "edit"),
    recordRow("family-delete-api", "DELETE", "/api/family/1", "delete"),
    recordRow("persons-duplicate-emails-api", "GET", "/api/persons/duplicate/emails", "edit", null),
    recordRow("persons-self-register-approve-api", "POST", "/api/persons/self-register/approve", "edit"),
    recordRow("families-self-verify-api", "GET", "/api/families/self-verify", "edit", null),
    recordRow("families-verify-email-preview-api", "GET", "/api/families/verify-email-preview", "edit", null),
];

const emailAllow = ["church-admin", "core-administrator", "staff-all-but-admin", "office-staff"];
const emailDeny = ["finance-no-fundraisers", "groups-only", "zero-permission-staff"];

const emailRow = (id, probe) => ({
    id,
    audience: "standard",
    classification: "email",
    ...probe,
    ...(probe.api ? { denyOnly: true } : {}),
    allow: emailAllow,
    deny: emailDeny,
});

export const EMAIL_GATES = [
    emailRow("email-send-api", { api: { method: "POST", url: "/api/email/send", body: {} } }),
    emailRow("email-preview-api", { api: { method: "POST", url: "/api/email/preview", body: {} } }),
    emailRow("email-batch-api", { api: { method: "GET", url: "/api/email/batches/00000000000000000000000000000000" } }),
    emailRow("email-batch-send-api", {
        api: { method: "POST", url: "/api/email/batches/00000000000000000000000000000000/send", body: {} },
    }),
    emailRow("cart-emails-api", { api: { method: "GET", url: "/api/cart/emails" } }),
    emailRow("people-emails-api", { api: { method: "GET", url: "/api/people/emails" } }),
    emailRow("group-emails-api", { api: { method: "GET", url: "/api/groups/1/emails" } }),
    emailRow("group-sundayschool-emails-api", { api: { method: "GET", url: "/api/groups/1/sundayschool/emails" } }),
    emailRow("people-email-page", { page: "/people/email/dashboard" }),
    emailRow("people-text-page", { page: "/people/text/dashboard" }),
];
