import { absoluteUrl, stripBasePath } from "../../support/urls";

describe("List skipped people rows and download them to fix", () => {
    const surname = `SkipRows${Date.now()}`;
    const header = "FirstName,LastName,Email";
    const missingFirst = `,${surname},nofirst@example.com`;
    const missingLast = `NoLast,,nolast@example.com`;

    const upload = (rows) => {
        cy.get("#csvFile").selectFile({
            contents: Cypress.Buffer.from([header, ...rows].join("\n")),
            fileName: "people.csv",
            mimeType: "text/csv",
        }, { force: true });
        cy.get("#csv-import-form button[type=submit]").click();
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        cy.get("#mapping-card").should("be.visible");
    };

    after(() => {
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${surname}`, null, 200).then(({ body }) => {
            cy.cleanupImportedPeople((body || []).map(({ objid }) => objid));
        });
    });

    beforeEach(() => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        cy.visit("/admin/import/people");
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
    });

    it("names the skipped row numbers and downloads those rows as a CSV that imports after they are corrected", () => {
        upload([
            `Ada,${surname},ada@example.com`,
            missingFirst,
            missingLast,
            `Grace,${surname},grace@example.com`,
        ]);
        cy.get("#execute-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "2");
        cy.get("#summary-skipped").should("have.text", "2");
        cy.get("#summary-skipped-reasons").should("be.visible");
        cy.get('#summary-skipped-reasons [data-reason="noName"]').should("have.text", "2");
        cy.get('#summary-skipped-reasons [data-rows="noName"]').should("have.text", "3, 4");
        cy.get("#summary-skipped-download").should("be.visible").invoke("attr", "href").then((href) => {
            cy.request(absoluteUrl(stripBasePath(href))).then(({ headers, body }) => {
                expect(headers["content-type"]).to.include("text/csv");
                expect(headers["content-disposition"]).to.include("people-skipped.csv");
                expect(body.replace(/\r\n/g, "\n")).to.eq(`${header}\n${missingFirst}\n${missingLast}\n`);
            });
        });

        cy.get("#summary-check-import").click();
        cy.get('#importBatchSkipped [data-reason="noName"]').should("have.text", "2");
        cy.get('#importBatchSkipped [data-rows="noName"]').should("contain", "3").and("contain", "4");
        cy.get("#importBatchSkippedDownload").should("be.visible").invoke("attr", "href").then((href) => {
            cy.request(absoluteUrl(stripBasePath(href))).its("body").should("include", missingFirst).and("include", missingLast);
        });

        cy.visit("/admin/import/people");
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        upload([
            `Pat,${surname},nofirst@example.com`,
            `NoLast,${surname},nolast@example.com`,
        ]);
        cy.get("#execute-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "2");
        cy.get("#summary-skipped").should("have.text", "0");
        cy.get("#summary-skipped-reasons").should("not.be.visible");
        cy.get("#summary-skipped-download").should("not.be.visible");
        cy.request(`/api/persons/search/${surname}`).its("body").should((people) => {
            const names = people.map(({ text }) => text);
            expect(names.some((name) => name.startsWith("Pat "))).to.eq(true);
            expect(names.some((name) => name.startsWith("NoLast "))).to.eq(true);
            expect(names.filter((name) => name.includes(surname))).to.have.length(4);
        });
    });
});
