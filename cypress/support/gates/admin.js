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
        allow: ["church-admin"],
        deny: except(STAFF, "church-admin"),
    },
];
