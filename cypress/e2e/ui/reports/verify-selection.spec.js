/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

describe("Verify family data group and cart selection (#14680)", () => {
  const testGroupName = `VerifySelection-${Date.now()}`;
  let createdGroupId = null;
  let selectedFamily = null;
  let unselectedFamily = null;
  let selectedPersonId = null;

  before(() => {
    cy.setupAdminSession();

    // Clear cart before seeding
    cy.request({
      method: "DELETE",
      url: "/api/cart/",
      failOnStatusCode: false,
    });

    // Pick two active families with emails from the baseline preview
    cy.request({
      url: "/api/families/verify-email-preview",
      headers: { Accept: "application/json" },
    }).then((previewResp) => {
      expect(previewResp.status).to.eq(200);
      expect(previewResp.body.recipients.length).to.be.greaterThan(1);

      selectedFamily = previewResp.body.recipients[0];
      unselectedFamily = previewResp.body.recipients[1];

      // Fetch a person belonging to the selected family
      cy.request({
        url: `/api/persons/search/${encodeURIComponent(selectedFamily.name)}`,
        headers: { Accept: "application/json" },
      }).then((searchResp) => {
        expect(searchResp.status).to.eq(200);
        const matches = Array.isArray(searchResp.body) ? searchResp.body : [];
        const candidateIds = matches
          .map((entry) => Number(entry.objid))
          .filter((id) => Number.isInteger(id) && id > 0);
        expect(candidateIds.length, "expected person search matches with objid").to.be.greaterThan(0);

        const findMatchingPerson = (index) => {
          if (index >= candidateIds.length) {
            throw new Error(`No person found belonging to family ${selectedFamily.id}`);
          }
          const candidateId = candidateIds[index];
          return cy
            .request({
              url: `/api/person/${candidateId}`,
              headers: { Accept: "application/json" },
            })
            .then((personResp) => {
              expect(personResp.status).to.eq(200);
              const famId = Number(
                personResp.body.FamId ?? personResp.body.famId ?? personResp.body.familyId
              );
              if (famId === Number(selectedFamily.id)) {
                selectedPersonId = candidateId;
                return;
              }
              return findMatchingPerson(index + 1);
            });
        };

        return findMatchingPerson(0).then(() => {
          // Create a deterministic test group
          cy.request({
            method: "POST",
            url: "/api/groups/",
            body: {
              groupName: testGroupName,
              description: "Deterministic E2E test group for PR #14695",
            },
          }).then((groupResp) => {
            expect(groupResp.status).to.eq(200);
            createdGroupId = groupResp.body.Id || groupResp.body.id;
            expect(createdGroupId).to.be.a("number");

            // Add only the selected family's person to the test group
            cy.request({
              method: "POST",
              url: `/api/groups/${createdGroupId}/addperson/${selectedPersonId}`,
            }).its("status").should("eq", 200);
          });
        });
      });
    });
  });

  beforeEach(() => {
    cy.setupAdminSession();
  });

  after(() => {
    cy.setupAdminSession();
    cy.request({
      method: "DELETE",
      url: "/api/cart/",
      failOnStatusCode: false,
    });
    if (createdGroupId) {
      cy.request({
        method: "DELETE",
        url: `/api/groups/${createdGroupId}`,
        failOnStatusCode: false,
      });
    }
  });

  it("renders group multi-select and cart filter controls on /people/verify", () => {
    cy.visit("/people/verify");
    cy.get('[data-cy="verify-group-select"]').should("exist");
    cy.get('[data-cy="verify-cart-checkbox"]').should("exist");
    cy.get("#verifyLettersLink")
      .should("have.attr", "href")
      .and("include", "/people/report/verify");
  });

  it("filters preview and PDF to only the selected group family", () => {
    cy.visit("/people/verify");
    cy.get('[data-cy="verify-group-select"]').select(String(createdGroupId));
    cy.get("#verifyLettersLink")
      .should("have.attr", "href")
      .and("include", `groupIds%5B%5D=${createdGroupId}`);

    cy.request({
      url: `/api/families/verify-email-preview?groupIds[]=${createdGroupId}`,
      headers: { Accept: "application/json" },
    }).then((response) => {
      expect(response.status).to.eq(200);
      expect(response.body.recipientCount).to.eq(1);
      const ids = response.body.recipients.map((r) => r.id);
      expect(ids).to.include(selectedFamily.id);
      expect(ids).to.not.include(unselectedFamily.id);
    });

    cy.downloadExport({
      url: `/people/report/verify?groupIds[]=${createdGroupId}`,
      encoding: "binary",
    }).then((response) => {
      expect(response.status).to.eq(200);
      expect(response.headers["content-type"]).to.eq("application/pdf");
      expect(response.body.slice(0, 5)).to.eq("%PDF-");

      return pdfText(response.body).then((lines) => {
        const pdfContent = lines.join(" ");
        expect(pdfContent).to.include(selectedFamily.name);
        expect(pdfContent).to.not.include(unselectedFamily.name);
      });
    });
  });

  it("returns zero recipients for an empty cart and filters accurately when populated", () => {
    cy.request({
      method: "DELETE",
      url: "/api/cart/",
      failOnStatusCode: false,
    });

    cy.request({
      url: "/api/families/verify-email-preview?cart=1",
      headers: { Accept: "application/json" },
    }).then((response) => {
      expect(response.status).to.eq(200);
      expect(response.body.recipientCount).to.eq(0);
      expect(response.body.recipients).to.have.length(0);
    });

    cy.request({
      method: "POST",
      url: `/api/person/${selectedPersonId}/addToCart`,
      body: {},
    }).its("status").should("eq", 200);

    cy.request({
      url: "/api/families/verify-email-preview?cart=1",
      headers: { Accept: "application/json" },
    }).then((response) => {
      expect(response.status).to.eq(200);
      expect(response.body.recipientCount).to.eq(1);
      const ids = response.body.recipients.map((r) => r.id);
      expect(ids).to.include(selectedFamily.id);
      expect(ids).to.not.include(unselectedFamily.id);
    });
  });
});
