export const PLACES_GATES = [
    {
        id: "places-app",
        audience: "standard",
        classification: "places",
        page: "/locations/",
        allow: ["church-admin", "core-administrator", "places-manager"],
        deny: ["staff-all-but-admin", "zero-permission-staff"],
    },
];
