/// <reference types="cypress" />

import { stripBasePath } from "../../support/urls";
import { editorAccess, saveEditorRoles } from "../../support/user-access";

const PERSON = 901;
const ROLES = ["administrator", "office-staff", "pastor", "finance-manager", "ministries.manage-mine"];
const HUBS = ["/people/dashboard", "/event/checkin", "/admin/setup", "/admin/settings", "/admin/finance", "/finance/statements/settings"];
const SKIP = /\/session\/|\/api\/|\/portal|logout|download|export|backup|\.[a-z]{2,4}($|\?)/i;

const pathsIn = (body) =>
    [...new DOMParser().parseFromString(body, "text/html").querySelectorAll("a[href^='/']")]
        .map((link) => stripBasePath(link.getAttribute("href")).split("#")[0])
        .filter((path) => path !== "" && !path.startsWith("//") && !SKIP.test(path));
const open = (url) => cy.request({ url, failOnStatusCode: false, log: false });
const refused = ({ status, redirects = [] }) => status === 403 || redirects.some((redirect) => redirect.includes("access-denied"));

describe("Every link a role is shown opens for that role", () => {
    let previousRoles;

    before(() => {
        editorAccess(PERSON).then(({ roles }) => {
            previousRoles = roles;
        });
    });

    after(() => {
        cy.then(() => saveEditorRoles(PERSON, previousRoles));
    });

    for (const role of ROLES) {
        it(role, () => {
            saveEditorRoles(PERSON, [role]);
            cy.setupPersonaSession("zero-permission-staff", { forceLogin: true });
            const shownOn = new Map();
            const collect = (page) => (response) => {
                if (!refused(response)) {
                    pathsIn(response.body).forEach((path) => shownOn.has(path) || shownOn.set(path, page));
                }
            };
            HUBS.forEach((page) => open(page).then(collect(page)));
            cy.then(() => {
                expect(shownOn.size).to.be.greaterThan(10);
                const dead = [];
                [...shownOn].forEach(([path, page]) =>
                    open(path).then((response) => {
                        if (refused(response) || response.status >= 400) {
                            dead.push(`${path} on ${page}`);
                        }
                    }),
                );
                cy.then(() => expect(dead, "links that are refused or missing").to.deep.eq([]));
            });
        });
    }
});
