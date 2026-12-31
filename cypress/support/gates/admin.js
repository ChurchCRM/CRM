import { STAFF, except } from "./personas";

export const ADMIN_GATES = [
    {
        id: "admin-app",
        audience: "admin",
        classification: "configuration",
        api: { method: "GET", url: "/admin/api/system/config/sChurchName" },
        // The /admin root is the authenticated admin dashboard.
        page: "/admin/system/users",
        allow: ["church-admin", "core-administrator"],
        deny: except(STAFF, "church-admin"),
    },
    {
        id: "access-history",
        audience: "admin",
        classification: "configuration",
        page: "/admin/system/access/history",
        allow: ["church-admin", "core-administrator"],
        deny: except(STAFF, "church-admin"),
    },
    {
        id: "people-csv-export",
        audience: "admin",
        classification: "people-records",
        page: "/admin/export/csv",
        allow: ["church-admin", "core-administrator"],
        deny: except(STAFF, "church-admin"),
    },
    {
        id: "chmeetings-export",
        audience: "admin",
        classification: "people-records",
        api: { method: "GET", url: "/admin/api/database/people/export/chmeetings" },
        allow: ["church-admin", "core-administrator"],
        deny: except(STAFF, "church-admin"),
    },
    {
        id: "import-batches",
        audience: "admin",
        classification: "configuration",
        page: "/admin/import/batches",
        allow: ["church-admin"],
        deny: except(STAFF, "church-admin"),
    },
    {
        id: "finance-import",
        audience: "admin",
        classification: "configuration",
        page: "/admin/import/finance",
        allow: ["church-admin"],
        deny: except(STAFF, "church-admin"),
    },
    {
        id: "finance-statement-settings",
        audience: "admin",
        classification: "configuration",
        api: { method: "GET", url: "/finance/api/config/sTaxSigner" },
        page: "/finance/statements/settings",
        allow: ["church-admin"],
        deny: except(STAFF, "church-admin"),
    },
    {
        id: "people-property-lists",
        audience: "admin",
        classification: "configuration",
        page: "/people/properties/p",
        allow: ["church-admin", "core-administrator"],
        deny: except(STAFF, "church-admin"),
    },

    // People settings (#14933). The seeded core administrator holds the Administrator role.
    ...[
        ["people-settings", "/admin/people", { method: "GET", url: "/admin/api/system/config/iPersonNameStyle" }],
        ["people-settings-important-dates", "/admin/people/important-dates", { method: "GET", url: "/admin/api/important-date-types" }],
        ["people-settings-family-properties", "/people/properties/f", null],
    ].map(([id, page, api]) => ({
        id,
        audience: "admin",
        classification: "configuration",
        page,
        ...(api ? { api } : {}),
        allow: ["church-admin", "core-administrator"],
        deny: except(STAFF, "church-admin"),
    })),
    {
        id: "people-settings-group-properties",
        audience: "admin",
        classification: "configuration",
        page: "/people/properties/g",
        allow: ["church-admin", "core-administrator"],
        deny: except(STAFF, "church-admin"),
    },
];
