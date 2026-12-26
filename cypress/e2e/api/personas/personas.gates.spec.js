/// <reference types="cypress" />

import { runApiGates } from "../../../support/gate-runner";

[
    "church-admin",
    "core-administrator",
    "finance-no-fundraisers",
    "finance-only",
    "groups-only",
    "notes-only-staff",
    "office-staff",
    "staff-all-but-admin",
    "zero-permission-staff",
].forEach((persona) => runApiGates(persona));
