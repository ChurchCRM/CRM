describe("Download skipped group rows without offering a second person", () => {
    const surname = `SkipGroup${Date.now()}`;
    const linked = `${surname} Linked`;
    const externalId = `${surname}-1`;
    const teacherExternalId = `${surname}-2`;
    const ministries = "/api/ministries/ministries";
    let classId;
    let ministryId;

    function upload(mode, token, csv) {
        const boundary = "ChurchCRMSkippedGroupBoundary";
        return cy.request({
            method: "POST",
            url: `/admin/api/import/${mode}/upload`,
            headers: {
                "X-CSRF-Token": token,
                "Content-Type": `multipart/form-data; boundary=${boundary}`,
            },
            body: [
                `--${boundary}`,
                'Content-Disposition: form-data; name="csvFile"; filename="group-import.csv"',
                "Content-Type: text/csv",
                "",
                csv,
                `--${boundary}--`,
                "",
            ].join("\r\n"),
        }).then(({ status, body }) => {
            expect(status).to.eq(200);
            return body.token;
        });
    }

    function post(path, csrf, body) {
        return cy.request({
            method: "POST",
            url: `/admin/api/import/${path}`,
            headers: { "X-CSRF-Token": csrf },
            body,
            failOnStatusCode: false,
        }).then((response) => {
            expect(response.status).to.eq(200);
            return response.body;
        });
    }

    afterEach(() => {
        cy.then(() => {
            if (ministryId) {
                const id = ministryId;
                ministryId = null;
                cy.makePrivateAdminAPICall("POST", `${ministries}/${id}`, { active: false }, 200);
                cy.makePrivateAdminAPICall("DELETE", `${ministries}/${id}`, null, 200);
            }
            if (classId) {
                const id = classId;
                classId = null;
                cy.makePrivateAdminAPICall("DELETE", `/api/groups/${id}`, null, 200);
            }
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${surname}`, null, 200).then(({ body }) => {
            if (body.length > 0) {
                cy.cleanupImportedPeople(body.map(({ objid }) => objid));
            }
        });
    });

    it("downloads roster rows that were not added, and withholds a people row that already saved its person", () => {
        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: linked, isSundaySchool: true }, 200).then(({ body }) => {
            classId = body.Id;
        });
        cy.makePrivateAdminAPICall("POST", ministries, { name: `${surname} Children`, sundaySchool: true }, 201).then(({ body }) => {
            ministryId = body.ministry.id;
            cy.makePrivateAdminAPICall("POST", `${ministries}/${ministryId}/teams`, { name: "Faith City" }, 201).then((team) => {
                cy.makePrivateAdminAPICall("POST", `/api/ministries/teams/${team.body.team.id}`, { classGroupId: classId }, 200);
            });
        });

        cy.freshAdminFormLogin({ timeout: 10000 });
        cy.sessionCsrfToken().then((csrf) => {
            const roster = [
                "Group,Person,GroupRole",
                `${linked},${externalId},Student`,
                `,${externalId},`,
                `${linked},${teacherExternalId},Teacher`,
                `${linked},nobody-${surname},Student`,
            ].join("\n");
            const people = [
                "FirstName,LastName,Email,Group,GroupRole",
                `Sam,${surname},sam-${surname}@example.com,${linked},Student`,
                `Tess,${surname},tess-${surname}@example.com,${linked},Teacher`,
                `,${surname},missing-${surname}@example.com,${linked},Student`,
            ].join("\n");

            upload(
                "csv",
                csrf,
                [
                    "FirstName,LastName,ExternalPersonID",
                    `Riley,${surname},${externalId}`,
                    `Casey,${surname},${teacherExternalId}`,
                ].join("\n"),
            ).then((token) => {
                post("csv/execute", csrf, {
                    token,
                    mapping: { FirstName: "FirstName", LastName: "LastName", ExternalPersonID: "ExternalPersonID" },
                }).its("imported").should("eq", 2);

                upload("roster", csrf, roster).then((rosterToken) => {
                    const request = { token: rosterToken, mapping: { Group: "Group", Person: "Person", GroupRole: "GroupRole" }, groupType: 4 };
                    post("roster/preview", csrf, { ...request, reviewUnmatched: true });
                    post("roster/execute", csrf, request).then((body) => {
                        expect(body.skippedReasons.map(({ reason, rows }) => [reason, rows])).to.deep.eq([
                            ["unmatchedPerson", [5]],
                            ["unresolvedGroup", [3]],
                            ["teacher", [4]],
                        ]);
                        cy.request(`/admin/import/batches/${body.batchId}/skipped.csv`).its("body").should((csv) => {
                            expect(csv.replace(/\r\n/g, "\n")).to.eq([
                                "Group,Person,GroupRole",
                                `,${externalId},`,
                                `"${linked}",${teacherExternalId},Teacher`,
                                `"${linked}",nobody-${surname},Student`,
                                "",
                            ].join("\n"));
                        });
                        cy.request(`/admin/import/batches/${body.batchId}`).its("body").then((html) => {
                            const page = Cypress.$(html);
                            expect(page.find('[data-rows="unresolvedGroup"]').text()).to.include("3");
                            expect(page.find('[data-rows="teacher"]').text()).to.include("4");
                            expect(page.find('[data-rows="unmatchedPerson"]').text()).to.include("5");
                        });

                        upload("csv", csrf, people).then((peopleToken) => {
                            const peopleRequest = {
                                token: peopleToken,
                                mapping: { FirstName: "FirstName", LastName: "LastName", Email: "Email", Group: "Group", GroupRole: "GroupRole" },
                                groupType: 4,
                            };
                            post("csv/preview-groups", csrf, peopleRequest);
                            post("csv/execute", csrf, peopleRequest).then((imported) => {
                                expect(imported).to.include({ imported: 2, skipped: 1, membershipsAdded: 1 });
                                expect(imported.blockedTeachers.map(({ line }) => line)).to.deep.eq([3]);
                                cy.request(`/admin/import/batches/${imported.batchId}/skipped.csv`).its("body").should((csv) => {
                                    expect(csv.replace(/\r\n/g, "\n")).to.eq(
                                        `FirstName,LastName,Email,Group,GroupRole\n,${surname},missing-${surname}@example.com,"${linked}",Student\n`,
                                    );
                                    expect(csv).to.not.include("tess-");
                                    expect(csv).to.not.include("sam-");
                                });
                                cy.request(`/admin/import/batches/${imported.batchId}`).its("body").then((html) => {
                                    const page = Cypress.$(html);
                                    expect(page.find('[data-reason="teacher"]').text()).to.eq("1");
                                    expect(page.find('[data-rows="teacher"]')).to.have.length(0);
                                    expect(page.find('[data-rows="noName"]').text()).to.include("4");
                                    expect(page.find('[data-rows="unresolvedGroup"]').text()).to.include("4");
                                });
                            });
                        });
                    });
                });
            });
        });
    });
});
