/// <reference types="cypress" />

import { absoluteUrl } from "../../../support/urls";

describe("Versioned skin asset Cache-Control (#14288)", () => {
    const assetPath = "/skin/js/notifier.js";

    it("sends public immutable Cache-Control for numeric ?v= queries", () => {
        cy.request(absoluteUrl(`${assetPath}?v=123`)).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["cache-control"]).to.eq("public, max-age=31536000, immutable");
        });
    });

    it("does not send immutable Cache-Control without a numeric ?v= query", () => {
        cy.request(absoluteUrl(assetPath)).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["cache-control"] || "").not.to.contain("immutable");
        });

        cy.request(absoluteUrl(`${assetPath}?v=abc`)).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["cache-control"] || "").not.to.contain("immutable");
        });
    });
});
