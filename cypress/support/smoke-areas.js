// The main area of every app and the personas that work in it. The smoke suite opens each area a
// persona reaches and checks it renders; it opens the persona's refused areas and checks the wall.
const ALL_STAFF = [
    "church-admin",
    "core-administrator",
    "staff-all-but-admin",
    "office-staff",
    "finance-only",
    "finance-no-fundraisers",
    "groups-only",
    "notes-only-staff",
    "places-manager",
    "zero-permission-staff",
];

export const SMOKE_AREAS = [
    { area: "Dashboard", page: "/people/dashboard", personas: ALL_STAFF },
    { area: "People list", page: "/people/list", personas: ALL_STAFF },
    { area: "Person", page: "/people/view/2", personas: ALL_STAFF },
    { area: "Family", page: "/people/family/1", personas: ALL_STAFF },
    { area: "Reports", page: "/people/reports", personas: ALL_STAFF },
    { area: "Events", page: "/event/dashboard", personas: ALL_STAFF },
    { area: "Account", page: "/account/", personas: ALL_STAFF },
    { area: "Groups", page: "/groups/dashboard", personas: ["church-admin", "core-administrator", "staff-all-but-admin", "groups-only"] },
    {
        area: "Finance",
        page: "/finance/",
        personas: ["church-admin", "staff-all-but-admin", "finance-only", "finance-no-fundraisers"],
    },
    { area: "Fundraisers", page: "/fundraiser/", personas: ["church-admin", "staff-all-but-admin"] },
    { area: "Ministries", page: "/ministries/dashboard", personas: ["church-admin", "core-administrator"] },
    { area: "Places", page: "/locations/", personas: ["church-admin", "core-administrator", "places-manager"] },
    { area: "Admin", page: "/admin/", personas: ["church-admin", "core-administrator"] },
];

// Areas behind a permission wall: a persona outside `personas` is sent to the access-denied page.
export const WALLED_AREAS = ["/groups/dashboard", "/finance/", "/fundraiser/", "/ministries/dashboard", "/locations/"];

export const PORTAL_PAGES = ["/portal/", "/portal/profile"];
