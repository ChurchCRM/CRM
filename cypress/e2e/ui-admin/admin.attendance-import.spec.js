/// <reference types="cypress" />

describe("An administrator checks a scanner's weekly log in to an event", () => {
    const run = Date.now();
    const lastName = `AttendImport${run}`;
    const externalId = `000${run}`;
    const unknownId = `NOBODY-${run}`;
    let eventId;
    let preserveEventId;
    let scannedId; // matched by External Person ID
    let numberedId; // matched by person ID

    const login = () => cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });

    const uploadPeople = () => {
        cy.visit("admin/import/people");
        // A submit before the page binds its handler posts the form natively.
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        const csv = `FirstName,LastName,ExternalPersonID\nScanned,${lastName},${externalId}\nNumbered,${lastName},\n`;
        cy.get("#csvFile").selectFile(
            { contents: Cypress.Buffer.from(csv), fileName: "people.csv", mimeType: "text/csv" },
            { force: true },
        );
        cy.get("#csv-import-form").submit();
        cy.get("#execute-import").click();
        cy.get("#summary-imported").should("have.text", "2");
    };

    const importAttendance = (csv, targetEventId = eventId) => {
        cy.intercept("POST", "**/admin/api/import/csv/attendance").as("importAttendance");
        cy.visit("admin/import/attendance");
        // A submit before the page binds its handler posts the form natively.
        cy.get("#attendance-import-form[data-ready]");
        cy.get("#eventId").select(String(targetEventId));
        cy.get("#csvFile").selectFile(
            { contents: Cypress.Buffer.from(csv), fileName: "scanner.csv", mimeType: "text/csv" },
            { force: true },
        );
        cy.get("#attendance-import-submit").click();
        cy.wait("@importAttendance");
    };

    const expectSummary = (checkedIn, already, notFound) => {
        cy.get("#attendance-import-summary").should("be.visible");
        cy.get("#summary-checked-in").should("have.text", String(checkedIn));
        cy.get("#summary-already").should("have.text", String(already));
        cy.get("#summary-not-found").should("have.text", String(notFound));
    };

    const checkInsFor = (personId) =>
        cy
            .request(`/api/attendance/person/${personId}`)
            .then(({ body }) => body.records.filter((record) => record.eventId === eventId));

    before(() => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/events",
            {
                Title: `Attendance import ${run}`,
                Type: 1,
                Start: "2026-01-04T09:00:00",
                End: "2026-01-04T10:00:00",
                PinnedCalendars: [],
            },
            200,
        ).then(({ body }) => {
            eventId = body.eventId;
        });
        login();
        uploadPeople();
        cy.request(`/api/persons/search/${lastName}`).then(({ body }) => {
            body.forEach(({ objid }) => {
                cy.request(`/api/person/${objid}`).then(({ body: person }) => {
                    if (person.FirstName === "Scanned") {
                        scannedId = person.Id;
                    } else {
                        numberedId = person.Id;
                    }
                });
            });
        });
    });

    after(() => {
        cy.cleanupEvents([eventId, preserveEventId]);
        cy.then(() => cy.cleanupImportedPeople([scannedId, numberedId]));
    });

    it("checks matched people in once and lists the IDs it does not know", () => {
        login();
        const log = () =>
            [
                "member_id, date, time",
                `${externalId}, 2026-01-04, 09:32:14`,
                `${numberedId}, 2026-01-04, 09:44:51`,
                `${externalId}, 2026-01-04, 09:45:00`,
                `${scannedId}, 2026-01-04, 09:46:00`,
                `${unknownId}, 2026-01-04, 09:50:00`,
                "",
            ].join("\n");

        cy.then(() => importAttendance(log()));
        expectSummary(2, 0, 1);
        cy.get("#unmatched-ids code").should("have.length", 1).and("have.text", unknownId);

        cy.then(() => checkInsFor(scannedId)).then((first) => {
            expect(first).to.have.length(1);

            cy.then(() => importAttendance(log()));
            expectSummary(0, 2, 1);

            checkInsFor(scannedId).then((second) => {
                expect(second).to.have.length(1);
                expect(second[0].checkinDate).to.eq(first[0].checkinDate);
            });
            checkInsFor(numberedId).should("have.length", 1);
        });

        cy.get("#summary-view-event").click();
        cy.get("#checkedinTable tbody tr[data-person-id]").should("have.length", 2);
    });

    it("keeps a stored check-in unchanged and checks in a person who has none", () => {
        // Cells: name, checked-in time, checked in by, checkout time, checked out by, actions.
        const rowCells = (personId) =>
            cy
                .visit(`/event/checkin/${preserveEventId}`)
                .then(() => cy.get(`tr[data-person-id="${personId}"] td`).then(($tds) => [...$tds].map((td) => td.innerText.trim())));

        cy.makePrivateAdminAPICall(
            "POST",
            "/api/events",
            { Title: `Attendance import preserve ${run}`, Type: 1, Start: "2026-01-11T09:00:00", End: "2026-01-11T10:00:00", PinnedCalendars: [] },
            200,
        ).then(({ body }) => {
            preserveEventId = body.eventId;
        });
        cy.then(() => {
            cy.makePrivateAdminAPICall("POST", `/api/events/${preserveEventId}/checkin`, { personId: scannedId, checkedInById: 1 }, 200);
            cy.makePrivateAdminAPICall("POST", `/api/events/${preserveEventId}/checkout`, { personId: scannedId, checkedOutById: 1 }, 200);
        });
        login();
        cy.then(() => rowCells(scannedId)).then((before) => {
            expect(before[1], "check-in time").to.not.eq("");
            expect(before[2], "checked in by").to.not.eq("");
            expect(before[3], "checkout time").to.not.eq("");
            expect(before[4], "checked out by").to.not.eq("");

            importAttendance(`member_id\n${scannedId}\n${numberedId}\n`, preserveEventId);
            expectSummary(1, 1, 0);

            cy.then(() => rowCells(scannedId)).should("deep.eq", before);
            cy.then(() => rowCells(numberedId)).then((added) => {
                expect(added[1], "check-in time").to.not.eq("");
                expect(added[3], "no checkout").to.eq("");
            });
        });
    });

    it("refuses a file without an ID column", () => {
        login();
        importAttendance("date,time\n2026-01-04,09:32:14\n");
        cy.waitForNotification("The CSV file needs an ID column");
        cy.get("#attendance-import-summary").should("not.be.visible");
    });

    it("refuses an inactive event", () => {
        cy.makePrivateAdminAPICall("POST", `/api/events/${eventId}/status`, { active: false }, 200);
        cy.makePrivateAdminAPICall("POST", "/admin/api/import/csv/attendance", { eventId }, 409);
    });
});
