/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { editorAccess, saveEditorRoles } from "../../../support/user-access";

const ANGELS_CLASS_GROUP_ID = 1;
const CLASS_NAMES = ["Angels class", "Class 1-3", "Class 4-5", "Class 6-7"];
const classList = (groupIds) => `groups/sundayschool/reports/class-list?GroupID=${groupIds}&FYID=&pictures=1`;

describe("Sunday School class list", () => {
    it("a group manager gets the PDF", () => {
        cy.setupAdminSession();
        cy.downloadExport({ url: classList(ANGELS_CLASS_GROUP_ID), encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.include("application/pdf");
            expect(response.body.slice(0, 5)).to.eq("%PDF-");
        });
    });

    it("prints the church header on every class's page", () => {
        cy.setupAdminSession();
        cy.request("/admin/api/system/config/sChurchName").its("body.value").then((churchName) => {
            cy.downloadExport({ url: classList("1,2,3,4"), encoding: "binary" })
                .then((response) => pdfText(response.body))
                .then((lines) => {
                    const classes = CLASS_NAMES.filter((name) => lines.some((line) => line.includes(name)));
                    expect(classes.length).to.be.greaterThan(1);
                    expect(lines.filter((line) => line.includes(churchName)).length).to.be.at.least(classes.length);
                });
        });
    });

    describe("student custom fields", () => {
        const pdfLines = () =>
            cy.downloadExport({ url: classList(ANGELS_CLASS_GROUP_ID), encoding: "binary" }).then((response) => pdfText(response.body));
        // The name cell is 45mm, so mPDF splits a label and its value across runs.
        const text = (lines) => lines.join(" ").replace(/\s+/g, " ");

        it("prints the filled fields an administrator may see and skips empty ones", () => {
            cy.setupAdminSession();
            pdfLines().then((lines) => {
                const pdf = text(lines);
                expect(pdf).to.include("Highest Degree Received: Peanut allergy");
                expect(pdf).to.include("Baptism Year: 2018");
                expect(pdf).to.include("Giving Review Note: Scholarship reviewed");
                expect(pdf).to.include("Pastoral Care Notes: Meets weekly with the pastor.");
                expect(pdf).to.include("Highest Degree Received: Asthma inhaler in backpack");
                expect(pdf.match(/Baptism Year:/g)).to.have.length(1);
            });
        });

        it("leaves out fields the signed-in user's permissions hide", () => {
            cy.setupPersonaSession("groups-only");
            pdfLines().then((lines) => {
                const pdf = text(lines);
                expect(pdf).to.include("Highest Degree Received: Peanut allergy");
                expect(pdf).to.include("Baptism Year: 2018");
                expect(pdf).to.not.include("Giving Review Note");
                expect(pdf).to.not.include("Scholarship reviewed");
                expect(pdf).to.not.include("Pastoral Care Notes");
                expect(pdf).to.not.include("Meets weekly with the pastor.");
            });
        });
    });

    describe("a Sunday School teacher without group management", () => {
        const TEACHER = 901;
        const SCOUTS_GROUP_ID = 7;
        const attendance = (groupId) =>
            `groups/sundayschool/reports/class-attendance?GroupID=${groupId}&FirstSunday=2026-09-06&LastSunday=2026-09-27`;
        let previousRoles;

        before(() => {
            editorAccess(TEACHER).then(({ roles }) => {
                previousRoles = roles;
            });
            saveEditorRoles(TEACHER, ["sunday-school-teacher"]);
        });

        beforeEach(() => cy.setupPersonaSession("zero-permission-staff", { forceLogin: true }));

        after(() => {
            cy.then(() => saveEditorRoles(TEACHER, previousRoles));
        });

        it("gets the class list, the attendance sheet and the roster CSV", () => {
            [classList(ANGELS_CLASS_GROUP_ID), attendance(ANGELS_CLASS_GROUP_ID)].forEach((url) => {
                cy.downloadExport({ url, encoding: "binary" }).its("headers.content-type").should("include", "application/pdf");
            });
            cy.downloadExport("/api/groups/sundayschool/export/classlist").its("headers.content-type").should("include", "text/csv");
        });

        it("is refused a sheet for a group that is not a class", () => {
            cy.downloadExport({ url: attendance(SCOUTS_GROUP_ID), failOnStatusCode: false }).its("status").should("eq", 403);
        });
    });

    it("a user without group management is sent to access denied", () => {
        cy.setupPersonaSession("finance-only");
        cy.downloadExport({ url: classList(ANGELS_CLASS_GROUP_ID), followRedirect: false, failOnStatusCode: false }).then((response) => {
            expect(response.status).to.eq(302);
            expect(response.headers.location).to.include("system/access-denied");
        });
    });
});
