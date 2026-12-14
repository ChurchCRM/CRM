/// <reference types="cypress" />

import { createPersonInEditor } from "../../../support/person-editor";
import { stripBasePath } from "../../../support/urls";

describe("Family editor marks members who have died", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const ids = {};
    let familyId;
    const editUrl = () => `/people/family/${familyId}/edit`;
    const badgeFor = ($page, personId) => $page.find(`input[name^="PersonID"][value="${personId}"]`).closest(".family-member").find(".badge");

    before(() => {
        cy.setupAdminSession();
        createPersonInEditor({ FirstName: `Robin${suffix}`, LastName: "Famdeceased", Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 })
            .then((id) => {
                ids.living = id;
                return cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200);
            })
            .then(({ body }) => {
                familyId = Number(body.FamId);
                return createPersonInEditor({
                    FirstName: `Sam${suffix}`,
                    LastName: "Famdeceased",
                    Gender: 2,
                    Classification: 1,
                    Family: familyId,
                    FamilyRole: 3,
                    IsDeceased: true,
                    DateDeceased: "2020-01-01",
                });
            })
            .then((id) => {
                ids.deceased = id;
            });
    });

    after(() => {
        cy.cleanupFamilies([familyId].filter(Boolean));
    });

    beforeEach(() => cy.setupAdminSession());

    it("shows the Deceased badge on the deceased member's block only", () => {
        cy.visit(editUrl());
        cy.get("#familyMembersList").then(($list) => {
            expect(badgeFor($list, ids.deceased).text()).to.eq("Deceased");
            expect(badgeFor($list, ids.living)).to.have.length(0);
        });
        cy.get("#familyMembersList .badge").should("have.length", 1);
    });

    it("keeps the badge when the form comes back with a validation error", () => {
        cy.visit(editUrl());
        cy.get("#familyEditor").then(($form) => {
            const body = new URLSearchParams(new FormData($form[0]));
            body.set("Name", "");
            body.set("FamilySubmit", "");
            cy.request({
                method: "POST",
                // the action carries the install path, which cy.request adds again from baseUrl
                url: stripBasePath($form.attr("action")),
                headers: { "content-type": "application/x-www-form-urlencoded" },
                body: body.toString(),
                followRedirect: false,
            }).then((response) => {
                expect(response.status).to.eq(200);
                const $page = Cypress.$(new DOMParser().parseFromString(response.body, "text/html"));
                expect($page.find("#familyEditor .invalid-feedback, #familyEditor .text-danger").length, "validation error shown").to.be.greaterThan(0);
                expect(badgeFor($page, ids.deceased).text()).to.eq("Deceased");
                expect(badgeFor($page, ids.living)).to.have.length(0);
            });
        });
    });
});
