/// <reference types="cypress" />

import { runStaffSmoke } from "../../support/smoke-runner";

runStaffSmoke("staff-all-but-admin");
