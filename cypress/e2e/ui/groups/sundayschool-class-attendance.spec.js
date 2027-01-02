/// <reference types="cypress" />

import { inOwnCookieJar } from "../../../support/cookie-jar";
import { pdfDrawing, pdfFillCount, pdfText } from "../../../support/pdf-text";
import { buildBlankPng } from "../../../support/synthetic-png";

const ANGELS_CLASS_GROUP_ID = 1;
const CLASS_NAMES = ["Angels class", "Class 1-3", "Class 4-5", "Class 6-7"];
const attendance = (query) => `groups/sundayschool/reports/class-attendance?${query}`;
const dates = "FirstSunday=2026-09-06&LastSunday=2026-12-27&NoSchool1=2026-11-29&ExtraStudents=3&ExtraTeachers=1";

describe("Sunday School class attendance sheet", () => {
    it("a group manager gets the PDF", () => {
        cy.setupAdminSession();
        cy.downloadExport({ url: attendance(`GroupID=${ANGELS_CLASS_GROUP_ID}&FYID=&AllRoles=&pictures=&${dates}`), encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.include("application/pdf");
            expect(response.body.slice(0, 5)).to.eq("%PDF-");
        });
    });

    it("prints the church header on every class's page", () => {
        cy.setupAdminSession();
        cy.request("/admin/api/system/config/sChurchName").its("body.value").then((churchName) => {
            cy.downloadExport({ url: attendance(`GroupID=1,2,3,4&FYID=&AllRoles=&pictures=&${dates}`), encoding: "binary" })
                .then((response) => pdfText(response.body))
                .then((lines) => {
                    const classes = CLASS_NAMES.filter((name) => lines.some((line) => line.includes(name)));
                    expect(classes.length).to.be.greaterThan(1);
                    expect(lines.filter((line) => line.includes(churchName)).length).to.be.at.least(classes.length);
                });
        });
    });

    it("an unknown class still returns a PDF instead of an error", () => {
        cy.setupAdminSession();
        cy.downloadExport({ url: attendance(`GroupID=999999&${dates}`), encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.include("application/pdf");
        });
    });

    it("missing dates send the user back to the report form", () => {
        cy.setupAdminSession();
        cy.downloadExport({ url: attendance(`GroupID=${ANGELS_CLASS_GROUP_ID}&FirstSunday=&LastSunday=`), followRedirect: false }).then((response) => {
            expect(response.status).to.eq(302);
            expect(response.headers.location).to.include("groups/sundayschool/reports?error=dates");
        });
    });

    it("a user without group management is sent to access denied", () => {
        cy.setupPersonaSession("finance-only");
        cy.downloadExport({ url: attendance(`GroupID=${ANGELS_CLASS_GROUP_ID}&${dates}`), followRedirect: false, failOnStatusCode: false }).then((response) => {
            expect(response.status).to.eq(302);
            expect(response.headers.location).to.include("system/access-denied");
        });
    });
});


describe("Attendance sheet for a class that does not meet on Sunday (#5314)", () => {
    const CLOSED_SHADE = "0.784 0.784 0.784";
    // 1 September 2026 is a Tuesday, 30 September 2026 a Wednesday.
    const range = "FirstSunday=2026-09-01&LastSunday=2026-09-30";
    const sheet = (query) => cy.downloadExport({ url: attendance(`GroupID=${ANGELS_CLASS_GROUP_ID}&${range}${query}`), encoding: "binary" });
    const columns = (query, count) => sheet(query)
        .then((response) => pdfDrawing(response.body))
        .then((drawing) => {
            const month = drawing.findIndex((item) => item.text === "Sep");
            expect(month, "Sep heading").to.be.at.least(0);
            return drawing.slice(month).filter((item) => /^\d\d$/.test(item.text)).slice(0, count).map((item) => item.text);
        });

    beforeEach(() => cy.setupAdminSession());

    it("every column falls on the chosen weekday", () => {
        columns("&MeetingDay=Wednesday", 5).should("deep.eq", ["02", "09", "16", "23", "30"]);
        columns("&MeetingDay=Saturday", 4).should("deep.eq", ["05", "12", "19", "26"]);
    });

    it("uses Sundays without a meeting day or with an unknown one", () => {
        ["", "&MeetingDay=Sunday", "&MeetingDay=Someday"].forEach((query) => {
            columns(query, 4).should("deep.eq", ["06", "13", "20", "27"]);
        });
    });

    it("marks a no-class date on the chosen weekday only", () => {
        const shaded = (query) => sheet(query).then((response) => pdfFillCount(response.body, CLOSED_SHADE));
        shaded("&MeetingDay=Wednesday&NoSchool1=2026-09-16").should("be.greaterThan", 0);
        shaded("&MeetingDay=Wednesday&NoSchool1=2026-09-20").should("eq", 0);
    });

    it("the form offers the weekdays, starts on Sunday and sends the chosen one", () => {
        cy.visit("/groups/sundayschool/reports");
        cy.get("#MeetingDay option").should("have.length", 7);
        cy.get("#MeetingDay").should("have.value", "Sunday");
        cy.contains("label", "First Class Date");
        cy.contains("label", "Last Class Date");
        cy.contains("label", "No class");
        cy.request({
            method: "POST",
            url: "/groups/sundayschool/reports",
            form: true,
            followRedirect: false,
            body: { "GroupID[]": ANGELS_CLASS_GROUP_ID, FirstSunday: "2026-09-01", LastSunday: "2026-09-30", MeetingDay: "Wednesday" },
        }).its("headers.location").should("include", "MeetingDay=Wednesday");
    });
});

describe("Attendance month headings follow the church's language", () => {
    const CLOSED_SHADE = "0.784 0.784 0.784";
    const range = "FirstSunday=2027-01-03&LastSunday=2027-05-30";
    // The setters use the admin API key, whose response carries a session cookie
    // of its own; run them in their own cookie jar so they cannot replace the
    // admin session setupAdminSession() put in the browser, which the sheet
    // request below relies on for the staff (personal) locale (cookie-jar.js).
    const post = (url, value) =>
        inOwnCookieJar(() => cy.makePrivateAPICall(Cypress.testEnv("admin.api.key"), "POST", url, { value }, 200));
    const setChurchLocale = (value) => post("/admin/api/system/config/sLanguage", value);
    const setUserLocale = (value) => post("/api/user/1/setting/ui.locale", value);
    const sheet = (noSchool) => cy.downloadExport({
        url: attendance(`GroupID=${ANGELS_CLASS_GROUP_ID}&${range}${noSchool}`), encoding: "binary",
    });

    before(() => cy.rememberTestEnv(["admin.api.key"]));
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        setChurchLocale("en_US");
        setUserLocale("en_US");
    });

    [
        { church: "fr_FR", staff: "es_ES", months: ["Jan", "Fév", "Mar", "Avr", "Mai"] },
        { church: "en_US", staff: "fr_FR", months: ["Jan", "Feb", "Mar", "Apr", "May"] },
    ].forEach(({ church, staff, months }) => {
        it(`${church} church, ${staff} staff: ${church} months and shaded no-school Sundays`, () => {
            setChurchLocale(church);
            setUserLocale(staff);
            sheet("").then((response) => pdfFillCount(response.body, CLOSED_SHADE)).should("eq", 0);
            sheet("&NoSchool1=2027-02-07&NoSchool2=2027-04-04").then((response) =>
                Promise.all([pdfText(response.body), pdfFillCount(response.body, CLOSED_SHADE)]).then(([lines, shaded]) => {
                    expect(lines.join("|")).to.include(months.join("|"));
                    // Each closed Sunday shades its heading, every row and the totals cell.
                    expect(shaded).to.be.greaterThan(3);
                    expect(shaded % 2).to.eq(0);
                }),
            );
        });
    });

    it("fr_FR church: Juin and Juillet each head their own Sundays", () => {
        setChurchLocale("fr_FR");
        setUserLocale("en_US");
        cy.downloadExport({
            url: attendance(`GroupID=${ANGELS_CLASS_GROUP_ID}&FirstSunday=2027-06-06&LastSunday=2027-07-25&NoSchool1=2027-07-04`),
            encoding: "binary",
        })
            .then((response) => Promise.all([pdfDrawing(response.body), pdfFillCount(response.body, CLOSED_SHADE)]))
            .then(([drawing, shaded]) => {
                const juin = drawing.findIndex((item) => item.text === "Juin");
                expect(juin, "Juin heading").to.be.at.least(0);
                const header = drawing.slice(juin);
                const juil = header.find((item) => item.text === "Juil");
                const days = header.filter((item) => /^\d\d$/.test(item.text)).slice(0, 8);
                expect(juil, "Juil heading").to.exist;
                expect(days.map((day) => day.text)).to.deep.eq(["06", "13", "20", "27", "04", "11", "18", "25"]);
                expect(header[0].x).to.be.within(days[0].x, days[3].x);
                expect(juil.x).to.be.within(days[4].x, days[7].x);
                expect(juil.x - days[4].x, "both headings centred over four Sundays").to.be.closeTo(header[0].x - days[0].x, 3);
                expect(shaded).to.be.greaterThan(3);
            });
    });
});

describe("Attendance portraits and configured initials", () => {
    const people = [];
    const marker = `Attendance${Date.now()}`;
    let originalStyle;
    let originalNameStyle;
    const sheet = (pictures) => cy.downloadExport({
        url: attendance(`GroupID=1&pictures=${pictures}&${dates}`), encoding: "binary",
    });

    before(() => {
        cy.getSystemConfig("iPersonInitialStyle").then((value) => { originalStyle = value; });
        cy.getSystemConfig("iPersonNameStyle").then((value) => { originalNameStyle = value; });
        cy.setupAdminSession();
        cy.request("POST", "/admin/api/system/config/iPersonNameStyle", { value: "0" });
        ["Xenia", "Perry"].forEach((firstName) => {
            cy.visit("/people/person/new");
            cy.get("#FirstName").type(firstName);
            cy.get("#LastName").type(`Yarrow${marker}`);
            cy.get("#Gender").select("1");
            cy.get("#Classification").select("1");
            cy.get('button[name="PersonSubmit"]').click();
            cy.location("pathname").should("match", /\/people\/view\/\d+$/).then((path) => {
                const id = Number(path.split("/").pop());
                people.push(id);
                cy.request("POST", `/api/groups/1/addperson/${id}`, { RoleID: 2 });
            });
        });
        cy.then(() => cy.wrap(buildBlankPng(200, 300)).then((imgBase64) => {
            cy.request("POST", `/api/person/${people[1]}/photo`, { imgBase64 });
        }));
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.setupAdminSession();
        cy.restoreSystemConfig("iPersonInitialStyle", originalStyle);
        cy.restoreSystemConfig("iPersonNameStyle", originalNameStyle);
        cy.then(() => cy.request("DELETE", `/api/person/${people[1]}/photo`));
        cy.then(() => people.forEach((id) => cy.request("DELETE", `/api/groups/1/removeperson/${id}`)));
        cy.cleanupPeople(people);
    });

    [["0", "XY"], ["1", "XE"]].forEach(([style, initials]) => {
        it(`prints configured ${initials} initials and bounded photos`, () => {
            cy.request("POST", "/admin/api/system/config/iPersonInitialStyle", { value: style });
            sheet(1).then((response) => {
                expect(response.headers["content-type"]).to.include("application/pdf");
                return Promise.all([pdfText(response.body), pdfDrawing(response.body)]).then(([lines, drawing]) => {
                    expect(lines).to.include(initials);
                    expect(lines.join(" ")).to.include(`Xenia Yarrow${marker}`);
                    const portraits = drawing.filter((item) => item.image && Math.abs(item.width - 8 * 72 / 25.4) < 0.2);
                    expect(portraits, "8mm portraits").not.to.be.empty;
                    portraits.forEach((photo) => expect(photo.height).to.be.closeTo(8 * 72 / 25.4, 0.2));
                });
            });
        });
    });

    it("keeps the compact sheet free of portrait placeholders", () => {
        sheet(0).then((response) => pdfText(response.body)).then((lines) => {
            expect(lines).not.to.include("XY").and.not.to.include("XE");
            expect(lines.join(" ")).to.include(`Xenia Yarrow${marker}`);
        });
    });
});

describe("Attendance sheet dates are remembered per user", () => {
    const SETTING = "/api/user/1/setting/sundayschool.attendance";
    const saved = (name) => cy.request(`${SETTING}.${name}`).its("body.value");
    const submit = (fields) => cy.request({
        method: "POST",
        url: "/groups/sundayschool/reports",
        form: true,
        followRedirect: false,
        body: { "GroupID[]": ANGELS_CLASS_GROUP_ID, ExtraStudents: 0, ExtraTeachers: 0, ...fields },
    });
    const names = ["firstSunday", "lastSunday", ...[1, 2, 3, 4, 5, 6, 7, 8].map((i) => `noSchool${i}`)];

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.setupAdminSession();
        names.forEach((name) => cy.request("POST", `${SETTING}.${name}`, { value: "" }));
    });

    it("saves the dates and fills the form with them next time", () => {
        submit({ FirstSunday: "2026-09-06", LastSunday: "2026-12-27", NoSchool1: "2026-11-29" })
            .its("headers.location").should("include", "FirstSunday=2026-09-06");
        saved("firstSunday").should("eq", "2026-09-06");
        saved("lastSunday").should("eq", "2026-12-27");
        saved("noSchool1").should("eq", "2026-11-29");
        saved("noSchool2").should("eq", "");

        cy.visit("/groups/sundayschool/reports");
        cy.get("#FirstSunday").invoke("val").should("not.be.empty");
        cy.get("#LastSunday").invoke("val").should("not.be.empty");
        cy.get('input[name="NoSchool1"]').invoke("val").should("not.be.empty");
        cy.get('input[name="NoSchool2"]').should("have.value", "");
    });

    it("keeps a saved date when the typed one does not parse and clears it when blank", () => {
        submit({ FirstSunday: "2026-09-06", LastSunday: "2026-12-27", NoSchool1: "2026-11-29" });
        submit({ FirstSunday: "not a date", LastSunday: "2026-12-27", NoSchool1: "" });
        saved("firstSunday").should("eq", "2026-09-06");
        saved("noSchool1").should("eq", "");
    });

    it("the settings API accepts only ISO dates for these keys", () => {
        cy.request({ method: "POST", url: `${SETTING}.noSchool3`, body: { value: "11/29/2026" }, failOnStatusCode: false })
            .its("status").should("eq", 400);
        cy.request("POST", `${SETTING}.noSchool3`, { value: "2026-11-29" }).its("body.value").should("eq", "2026-11-29");
        cy.request({ method: "POST", url: `${SETTING}.noSchool3`, body: { value: "2026-02-30" }, failOnStatusCode: false })
            .its("status").should("eq", 400);
        saved("noSchool3").should("eq", "2026-11-29");
    });
});
