// Pages of every staff MVC app that sits behind AuthMiddleware, first entry being the app's home.
// kiosk, external, session and setup are public or use their own authentication. portal is the
// member's own app: its pages take a member session, and /portal/login, /portal/theme and
// /portal/email/confirm are public.

export const MVC_PAGES = {
    v2: ["/v2/search"],
    account: ["/account", "/account/password", "/account/2fa"],
    people: [
        "/people/",
        "/people/dashboard",
        "/people/list",
        "/people/family",
        "/people/family/new",
        "/people/family/wizard",
        "/people/verify",
        "/people/email",
        "/people/text",
        "/people/reports",
        "/people/reports/letters-and-labels",
        "/people/reports/directory",
        "/people/map",
        "/people/photos",
        "/people/important-dates",
        "/people/self-register",
        "/people/email/duplicate",
        "/people/email/missing",
        "/people/cart/to-family",
        "/people/reports/status-mismatches",
    ],
    groups: ["/groups/", "/groups/dashboard", "/groups/reports", "/groups/sundayschool/dashboard"],
    finance: ["/finance/", "/finance/reports", "/finance/reports/giving-statements", "/finance/reports/year-end", "/finance/reports/family-pledge-summary", "/finance/reports/giving-by-person", "/finance/reports/zero-givers", "/finance/reports/pledge-reminders", "/finance/funds", "/finance/envelopes", "/finance/pledge/new", "/finance/payment/new"],
    event: ["/event/dashboard", "/event/types", "/event/audit", "/event/calendars"],
    fundraiser: ["/fundraiser/", "/fundraiser/editor"],
    ministries: ["/ministries/", "/ministries/dashboard"],
    locations: ["/locations/", "/locations/new"],
    plugins: ["/plugins/management"],
    admin: [
        "/admin/",
        "/admin/people",
        "/admin/people/merge",
        "/admin/families/merge",
        "/admin/people/custom-fields",
        "/admin/people/family-custom-fields",
        "/admin/finance",
        "/admin/properties/person/new",
        "/admin/export",
        "/admin/export/csv",
        "/admin/system/users",
        "/admin/system/users/new",
        "/admin/system/options",
        "/admin/system/backup",
        "/admin/system/logs",
        "/admin/system/debug",
        "/admin/system/upgrade",
        "/admin/system/church-info",
        "/admin/property-types/new",
    ],
};

export const LEGACY_PAGES = [
    "/people/person/2/edit",
    "/people/family/1/edit",
];
