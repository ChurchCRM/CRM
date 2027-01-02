import { createPersonInEditor } from "../../../../support/person-editor";

describe("Admin API group membership imports", () => {
    const surname = `ImportPlan${Date.now()}`;
    const repeatSurname = `RepeatPlan${Date.now()}`;
    const sameSurname = `SamePerson${Date.now()}`;
    const study = `${surname} Study`;
    const kitchen = `${surname} Kitchen`;
    const sunday = `${surname} Class`;
    const ministries = "/api/ministries/ministries";
    let classId;
    let ministryId;
    const refusedGroup = `${surname} Ambiguous`;
    const secondRefusedGroup = `${surname} Also Ambiguous`;
    const taylorId = `${surname}-003`;
    const rosterFirst = `${surname} Names A`;
    const rosterSecond = `${surname} Names B`;
    const duplicateGroup = `${surname} Duplicate`;
    const duplicateGroupCase = `${surname} DUPLICATE`;
    const validRosterGroup = `${surname} Valid Roster`;
    const unmatchedRosterGroup = `${surname} Skipped Roster`;

    function upload(mode, token, csv) {
        const boundary = "ChurchCRMGroupImportBoundary";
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
            expect(body.token).to.match(/^[a-f0-9]{32}$/);
            expect(body.headers).to.include("Group");
            expect(body.mappings.Group).to.eq("Group");
            expect(body.groupTypes).to.have.property("4", "Sunday School Class");
            return body.token;
        });
    }

    function post(path, csrf, body, expectedStatus = 200) {
        return cy.request({
            method: "POST",
            url: `/admin/api/import/${path}`,
            headers: { "X-CSRF-Token": csrf },
            body,
            failOnStatusCode: false,
        }).then((response) => {
            expect(response.status).to.eq(expectedStatus);
            return response.body;
        });
    }

    after(() => {
        cy.then(() => {
            if (ministryId) {
                cy.makePrivateAdminAPICall("POST", `${ministries}/${ministryId}`, { active: false }, 200);
                cy.makePrivateAdminAPICall("DELETE", `${ministries}/${ministryId}`, null, 200);
            }
            if (classId) {
                cy.makePrivateAdminAPICall("DELETE", `/api/groups/${classId}`, null, 200);
            }
        });
        cy.makePrivateAdminAPICall("GET", "/api/groups/", null, 200).then(({ body }) => {
            body.filter(({ Name }) => [study, kitchen, sunday, refusedGroup, secondRefusedGroup, rosterFirst, rosterSecond, duplicateGroup, duplicateGroupCase, validRosterGroup, unmatchedRosterGroup].includes(Name)).forEach(({ Id }) => {
                cy.makePrivateAdminAPICall("DELETE", `/api/groups/${Id}`, null, 200);
            });
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${surname}`, null, 200).then(({ body }) => {
            cy.cleanupImportedPeople(body.map(({ objid }) => objid));
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${repeatSurname}`, null, 200).then(({ body }) => {
            cy.cleanupImportedPeople(body.map(({ objid }) => objid));
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${sameSurname}`, null, 200).then(({ body }) => {
            cy.cleanupImportedPeople(body.map(({ objid }) => objid));
        });
    });

    it("skips Teacher rows of a volunteer-linked class and imports the Student rows", () => {
        const names = { ministryName: `${surname} Children`, teamName: "Faith City" };
        const linked = `${surname} Linked`;
        const header = "FirstName,LastName,ExternalPersonID,Group,GroupRole";
        const csvRows = [
            `Sam,${surname},${surname}-S,${linked},Student`,
            `Tess,${surname},${surname}-T,${linked},Teacher`,
        ];
        const blocked = { line: 3, name: `Tess ${surname}`, group: linked, ...names };
        const rosterMapping = { Group: "Group", Person: "Person", GroupRole: "GroupRole" };

        createPersonInEditor({ FirstName: "Uma", LastName: surname, Gender: 2, Classification: 1, Family: 0 });

        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: linked, isSundaySchool: true }, 200).then(({ body }) => {
            classId = body.Id;
        });
        cy.makePrivateAdminAPICall("POST", ministries, { name: names.ministryName, sundaySchool: true }, 201).then(({ body }) => {
            ministryId = body.ministry.id;
            cy.makePrivateAdminAPICall("POST", `${ministries}/${ministryId}/teams`, { name: names.teamName }, 201).then((team) => {
                cy.makePrivateAdminAPICall("POST", `/api/ministries/teams/${team.body.team.id}`, { classGroupId: classId }, 200);
            });
        });

        cy.freshAdminApiLogin();
        cy.sessionCsrfToken().then((csrf) => {
            const mapping = { FirstName: "FirstName", LastName: "LastName", ExternalPersonID: "ExternalPersonID", Group: "Group", GroupRole: "GroupRole" };
            upload("csv", csrf, [header, ...csvRows].join("\n")).then((token) => {
                const request = { token, mapping };
                post("csv/preview-groups", csrf, request).its("blockedTeachers").should("deep.eq", [blocked]);
                post("csv/execute", csrf, request).should("deep.include", {
                    imported: 2, membershipsAdded: 1, membershipsSkipped: 0, blockedTeachers: [blocked],
                });
            });

            const roster = `Group,Person,GroupRole\n${linked},${surname}-S,Pupil\n${linked},${surname}-T,Teacher`;
            upload("roster", csrf, roster).then((token) => {
                const request = { token, mapping: rosterMapping };
                post("roster/preview", csrf, request).should((body) => {
                    expect(body.blockedTeachers).to.deep.eq([blocked]);
                    expect(body.unknownRoles).to.have.length(1);
                    expect(body.unknownRoles[0]).to.include({ line: 2, group: linked, role: "Pupil" });
                    expect(body.groups[0]).to.include({ membershipsAdded: 0, membershipsSkipped: 1 });
                });
                post("roster/execute", csrf, request).should("deep.include", {
                    membershipsAdded: 0, membershipsSkipped: 1, blockedTeachers: [blocked],
                });
            });

            const mixed = `Group,Person,GroupRole\n${linked},Uma ${surname},Student\n${linked},${surname}-T,Teacher`;
            upload("roster", csrf, mixed).then((token) => {
                const request = { token, mapping: rosterMapping };
                post("roster/preview", csrf, request).should((body) => {
                    expect(body.blockedTeachers).to.deep.eq([blocked]);
                    expect(body.groups[0]).to.include({ membershipsAdded: 1, membershipsSkipped: 0 });
                });
                post("roster/execute", csrf, request).should("deep.include", {
                    membershipsAdded: 1, membershipsSkipped: 0, blockedTeachers: [blocked],
                });
            });

            cy.then(() => {
                cy.request(`/api/groups/${classId}/members`).its("body.Person2group2roleP2g2rs").should((members) => {
                    expect(members.map(({ Person }) => Person.FirstName)).to.have.members(["Sam", "Uma"]);
                    const roleOf = (name) => members.find(({ Person }) => Person.FirstName === name).RoleId;
                    expect(roleOf("Sam"), "Sam's Student role").to.be.a("number");
                    expect(roleOf("Uma"), "Uma joins with Sam's Student role").to.eq(roleOf("Sam"));
                });
            });
        });
    });

    it("previews the same matches it commits and uses only explicitly mapped columns", () => {
        cy.freshAdminApiLogin();
        cy.sessionCsrfToken().then((csrf) => {
            const peopleMapping = { FirstName: "FirstName", LastName: "LastName", Group: "Group" };
            const peopleCsv = [
                "FirstName,LastName,ExternalPersonID,Group",
                `Jordan,${surname},${surname}-001,`,
                `Jordan,${surname},${surname}-002,`,
                `Jordan,${surname},,${refusedGroup}`,
                `Taylor,${surname},${taylorId},`,
                `Casey,${surname},,${study}`,
                `Jordan,${surname},${surname}-001,${study}`,
            ].join("\n");
            upload("csv", csrf, peopleCsv).then((token) => {
                const request = { token, mapping: { ...peopleMapping, ExternalPersonID: "ExternalPersonID" }, groupType: 3 };
                post("csv/execute", csrf, request, 400).its("success").should("eq", false);
                post("csv/preview-groups", csrf, request).should("deep.eq", {
                    newGroups: [study],
                    unresolved: [4],
                    reusedPeople: [{
                        line: 7, name: `Jordan ${surname}`, matchedName: `Jordan ${surname}`, personId: null, matchedLine: 2,
                    }],
                    ambiguousPeople: [{
                        line: 4, name: `Jordan ${surname}`, repeatedName: true, existingName: false, sharedExternalId: false, inChurchCRM: false,
                    }],
                    repeatedNames: [],
                    newNamesakes: [],
                    blockedTeachers: [],
                    unknownRoles: [],
                });
                post("csv/execute", csrf, request).should("deep.include", {
                    imported: 4, updated: 0, skipped: 2, groupsCreated: 1, membershipsAdded: 2, unresolvedGroupRows: 1,
                });
            });

            upload("csv", csrf, peopleCsv.replace("Taylor,", "TaylorUpdated,")).then((token) => {
                const request = { token, mapping: { ...peopleMapping, ExternalPersonID: "ExternalPersonID" }, groupType: 3 };
                post("csv/preview-groups", csrf, request).then((preview) => {
                    expect(preview).to.deep.include({ newGroups: [], unresolved: [4] });
                    expect(preview.duplicates.map(({ line }) => line)).to.deep.eq([2, 3, 5, 7]);
                    const duplicateDecisions = Object.fromEntries(
                        preview.duplicates.map(({ line, candidates }) => [line, candidates[0].id]),
                    );
                    post("csv/execute", csrf, { ...request, duplicateDecisions }).should("deep.include", {
                        imported: 0, updated: 3, families: 0, groupsCreated: 0, membershipsAdded: 0, membershipsSkipped: 2, unresolvedGroupRows: 1,
                    });
                });
            });

            upload("csv", csrf, `FirstName,LastName,Group,\nRobin,${surname},${kitchen},${taylorId}`).then((token) => {
                const request = { token, mapping: peopleMapping, groupType: 3 };
                post("csv/preview-groups", csrf, request).should("deep.eq", {
                    newGroups: [kitchen], unresolved: [], reusedPeople: [], ambiguousPeople: [], repeatedNames: [], newNamesakes: [], blockedTeachers: [], unknownRoles: [],
                });
                post("csv/execute", csrf, request).should("deep.include", { imported: 1, membershipsAdded: 1 });
            });

            const rosterCsv = `Group,Person,\n${sunday},${taylorId},Teacher\n${sunday},No matching person,Teacher`;
            upload("roster", csrf, rosterCsv).then((token) => {
                const request = { token, mapping: { Group: "Group", Person: "Person" }, groupType: 4 };
                post("roster/preview", csrf, request).then((body) => {
                    expect(body).to.deep.include({
                        groups: [{ name: sunday, id: null, membershipsAdded: 1, membershipsSkipped: 0 }],
                        newGroups: [sunday],
                        unresolved: [],
                        unresolvedDetails: [],
                        unmatched: [{ line: 3, person: "No matching person", group: sunday }],
                        blockedTeachers: [],
                        unknownRoles: [],
                    });
                    expect(body.rowPreview).to.have.length(1);
                    expect(body.rowPreview[0]).to.deep.include({
                        line: 2,
                        personName: `TaylorUpdated ${surname}`,
                        group: sunday,
                        status: "add",
                    });
                    expect(body.rowPreview[0].role).to.be.a("string").and.not.be.empty;
                });
                post("roster/execute", csrf, request, 400).its("success").should("eq", false);
                post("roster/preview", csrf, { ...request, reviewUnmatched: true }).its("newGroups").should("deep.eq", [sunday]);
                post("roster/execute", csrf, request).should("deep.include", {
                    groupsCreated: 1, membershipsAdded: 1, membershipsSkipped: 0, unresolvedGroupRows: 0,
                    unmatchedPeopleRows: [3], blockedTeachers: [],
                });
            });

            // Unresolved group rows report distinct problem reasons and fixes (#13407).
            const badRosterCsv = [
                "Group,Person",
                `,${taylorId}`,
                `${"x".repeat(51)},${taylorId}`,
            ].join("\n");
            upload("roster", csrf, badRosterCsv).then((token) => {
                const request = { token, mapping: { Group: "Group", Person: "Person" }, groupType: 3 };
                post("roster/preview", csrf, request).then((body) => {
                    expect(body.unresolved).to.deep.eq([2, 3]);
                    expect(body.unresolvedDetails.map(({ line, reason }) => [line, reason])).to.deep.eq([
                        [2, "blank"],
                        [3, "too_long"],
                    ]);
                    expect(body.unresolvedDetails[0].message).to.include("blank");
                    expect(body.unresolvedDetails[1].message).to.include("50 characters");
                });
            });

            // Coordinator can override an automatic match via resolutions (#13407).
            cy.request(`/api/persons/search/${surname}`).its("body").then((people) => {
                const casey = people.find(({ text }) => text.includes("Casey"));
                const caseyId = Number(casey.objid);
                const overrideCsv = `Group,Person\n${kitchen},${taylorId}`;
                upload("roster", csrf, overrideCsv).then((token) => {
                    const request = {
                        token,
                        mapping: { Group: "Group", Person: "Person" },
                        groupType: 3,
                        resolutions: { 2: String(caseyId) },
                    };
                    post("roster/preview", csrf, request).its("rowPreview.0").should("deep.include", {
                        line: 2,
                        personId: caseyId,
                        personName: `Casey ${surname}`,
                        group: kitchen,
                        status: "add",
                    });
                });
            });

            upload("roster", csrf, rosterCsv).then((token) => {
                const request = { token, mapping: { Group: "Group", Person: "Person" }, groupType: 4, reviewUnmatched: true };
                post("roster/preview", csrf, request).its("groups.0.membershipsSkipped").should("eq", 1);
                cy.request("/api/groups/").its("body").then((groups) => {
                    const { Id } = groups.find(({ Name }) => Name === sunday);
                    cy.request(`/api/groups/${Id}/members`).its("body.Person2group2roleP2g2rs.0.PersonId").then((personId) => {
                        cy.request({
                            method: "DELETE",
                            url: `/api/groups/${Id}/removeperson/${personId}`,
                            headers: { "X-CSRF-Token": csrf },
                        }).its("status").should("eq", 200);
                    });
                });
                post("roster/execute", csrf, request, 400).its("success").should("eq", false);
                post("roster/preview", csrf, request).its("groups.0.membershipsAdded").should("eq", 1);
                post("roster/execute", csrf, request).its("membershipsAdded").should("eq", 1);
            });

            cy.request("/api/groups/").its("body").then((groups) => {
                expect(groups.some(({ Name }) => Name === refusedGroup)).to.eq(false);
                for (const [name, expected] of [[study, [["Casey", 1], ["Jordan", 1]]], [kitchen, [["Robin", 1]]], [sunday, [["TaylorUpdated", 2]]]]) {
                    const { Id } = groups.find(({ Name }) => Name === name);
                    cy.request(`/api/groups/${Id}/members`).its("body.Person2group2roleP2g2rs").should((members) => {
                        expect(members.map(({ Person, RoleId }) => [Person.FirstName, RoleId])).to.have.deep.members(expected);
                    });
                }
            });
        });
    });

    it("reports person and group issues independently and imports only valid roster rows", () => {
        const rosterPerson = `Roster ${surname}`;
        createPersonInEditor({ FirstName: "Roster", LastName: surname, Gender: 1, Classification: 1, Family: 0 });
        for (const groupName of [duplicateGroup, duplicateGroupCase]) {
            cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName, groupType: 3 }, 200);
        }
        cy.freshAdminApiLogin();
        cy.sessionCsrfToken().then((csrf) => {
            const longGroupName = "x".repeat(51);
            const roster = [
                "Group,Person",
                ",No matching A",
                `${longGroupName},No matching B`,
                ` ${duplicateGroup.toLowerCase()} ,No matching C`,
                `${unmatchedRosterGroup},No matching D`,
                `,${rosterPerson}`,
                `${validRosterGroup},${rosterPerson}`,
                `${duplicateGroup},${rosterPerson}`,
            ].join("\n");
            upload("roster", csrf, roster).then((token) => {
                const request = { token, mapping: { Group: "Group", Person: "Person" }, groupType: 3 };
                const checkPreview = (body) => {
                    expect(body.unmatched.map(({ line }) => line)).to.deep.eq([2, 3, 4, 5]);
                    expect(body.unresolved).to.deep.eq([2, 3, 4, 6, 8]);
                    expect(body.unresolvedDetails.map(({ line, reason }) => [line, reason])).to.deep.eq([
                        [2, "blank"], [3, "too_long"], [4, "ambiguous"], [6, "blank"], [8, "ambiguous"],
                    ]);
                    expect(body.groups).to.deep.eq([
                        { name: validRosterGroup, id: null, membershipsAdded: 1, membershipsSkipped: 0 },
                    ]);
                    expect(body.newGroups).to.deep.eq([validRosterGroup]);
                    expect(body.rowPreview.map(({ line }) => line)).to.deep.eq([7]);
                };
                post("roster/preview", csrf, request).should(checkPreview);
                post("roster/execute", csrf, request, 400).its("success").should("eq", false);
                post("roster/preview", csrf, { ...request, reviewUnmatched: true }).should(checkPreview);
                post("roster/execute", csrf, request).should("deep.include", {
                    groupsCreated: 1, membershipsAdded: 1, membershipsSkipped: 0,
                    unresolvedGroupRows: 5, unmatchedPeopleRows: [2, 3, 4, 5],
                });
            });
            cy.request("/api/groups/").its("body").then((groups) => {
                expect(groups.some(({ Name }) => Name === unmatchedRosterGroup)).to.eq(false);
                const validGroup = groups.find(({ Name }) => Name === validRosterGroup);
                cy.request(`/api/groups/${validGroup.Id}/members`).its("body.Person2group2roleP2g2rs").should("have.length", 1);
                for (const name of [duplicateGroup, duplicateGroupCase]) {
                    const { Id } = groups.find(({ Name }) => Name === name);
                    cy.request(`/api/groups/${Id}/members`).its("body.Person2group2roleP2g2rs").should("have.length", 0);
                }
            });
        });
    });

    it("matches roster names written Last, First with a trailing middle name, and leaves the rest to manual resolving", () => {
        cy.freshAdminApiLogin();
        cy.sessionCsrfToken().then((csrf) => {
            const people = [
                "FirstName,MiddleName,LastName,ExternalPersonID,Group",
                `Riley,,${surname},${surname}-R,`,
                `Morgan,Quinn,${surname},${surname}-M,`,
                `Sky,,${surname},${surname}-S1,`,
                `Sky,,${surname},${surname}-S2,`,
            ].join("\n");
            upload("csv", csrf, people).then((token) => {
                const mapping = { FirstName: "FirstName", MiddleName: "MiddleName", LastName: "LastName", ExternalPersonID: "ExternalPersonID", Group: "Group" };
                post("csv/preview-groups", csrf, { token, mapping }).its("reusedPeople").should("deep.eq", []);
                post("csv/execute", csrf, { token, mapping }).its("imported").should("eq", 4);
            });

            const roster = [
                "Group,Person",
                `${rosterFirst},"${surname}, Riley"`,
                `${rosterSecond},"${surname}, Riley J."`,
                `${rosterFirst},"${surname}, Morgan Q"`,
                `${rosterSecond},"${surname}, Morgan Lee"`,
                `${rosterFirst},"${surname}, Sky"`,
                `${rosterSecond},Morgan ${surname}`,
            ].join("\n");
            upload("roster", csrf, roster).then((token) => {
                post("roster/preview", csrf, { token, mapping: { Group: "Group", Person: "Person" }, groupType: 3 }).should((body) => {
                    expect(body.unmatched).to.deep.eq([
                        { line: 5, person: `${surname}, Morgan Lee`, group: rosterSecond },
                        { line: 6, person: `${surname}, Sky`, group: rosterFirst },
                    ]);
                    expect(body.groups.map(({ name, membershipsAdded }) => [name, membershipsAdded])).to.have.deep.members([
                        [rosterFirst, 2],
                        [rosterSecond, 2],
                    ]);
                });
            });
        });
    });

    it("treats repeated same-name group rows without IDs as separate people by default, supports same-person choice, and skips existing names", () => {
        cy.freshAdminApiLogin();
        cy.sessionCsrfToken().then((csrf) => {
            const mapping = { FirstName: "FirstName", LastName: "LastName", Group: "Group" };
            const header = "FirstName,LastName,Group";
            upload("csv", csrf, `${header}\nAna,${repeatSurname},`).then((token) => {
                const request = { token, mapping };
                post("csv/preview-groups", csrf, request).its("reusedPeople").should("deep.eq", []);
                post("csv/execute", csrf, request).its("imported").should("eq", 1);
            });

            const csv = [
                header,
                `John,${repeatSurname},${refusedGroup}`,
                `JOHN,${repeatSurname},${secondRefusedGroup}`,
                `Ana,${repeatSurname},`,
                `Ana,${repeatSurname},${refusedGroup}`,
            ].join("\n");
            upload("csv", csrf, csv).then((token) => {
                const request = { token, mapping, groupType: 3 };
                post("csv/preview-groups", csrf, request).should("deep.eq", {
                    newGroups: [refusedGroup, secondRefusedGroup],
                    unresolved: [5],
                    blockedTeachers: [],
                    unknownRoles: [],
                    reusedPeople: [],
                    repeatedNames: [
                        { line: 3, name: `JOHN ${repeatSurname}`, firstLine: 2 },
                    ],
                    ambiguousPeople: [
                        {
                            // Ana is repeated in the file and already saved: both conditions apply.
                            line: 5, name: `Ana ${repeatSurname}`,
                            repeatedName: true, existingName: true, sharedExternalId: false, inChurchCRM: true,
                        },
                    ],
                    newNamesakes: [{ line: 4, name: `Ana ${repeatSurname}` }],
                });
                post("csv/execute", csrf, request).should("deep.include", {
                    imported: 3, skipped: 1, groupsCreated: 2, membershipsAdded: 2, unresolvedGroupRows: 1,
                });
                cy.request(`/api/persons/search/${repeatSurname}`).its("body").should((people) => {
                    expect(people.filter(({ text }) => text.includes("Ana"))).to.have.length(2);
                    expect(people.filter(({ text }) => /john/i.test(text))).to.have.length(2);
                });
                cy.request("/api/groups/").its("body").should((groups) => {
                    expect(groups.some(({ Name }) => Name === refusedGroup)).to.eq(true);
                    expect(groups.some(({ Name }) => Name === secondRefusedGroup)).to.eq(true);
                });
            });

            // Flipping the repeated name to "same" creates one person and adds them to both groups.
            const sameCsv = [
                header,
                `Jordan,${sameSurname},${study}`,
                `JORDAN,${sameSurname},${kitchen}`,
            ].join("\n");
            upload("csv", csrf, sameCsv).then((token) => {
                const request = { token, mapping };
                post("csv/preview-groups", csrf, request)
                    .its("repeatedNames").should("deep.eq", [{ line: 3, name: `JORDAN ${sameSurname}`, firstLine: 2 }]);
                post("csv/execute", csrf, { ...request, repeatedNameDecisions: { 3: "same" } }).should("deep.include", {
                    imported: 1, skipped: 1, groupsCreated: 0, membershipsAdded: 2, unresolvedGroupRows: 0,
                });
                cy.request(`/api/persons/search/${sameSurname}`).its("body").should((people) => {
                    expect(people.filter(({ text }) => /jordan/i.test(text))).to.have.length(1);
                });
            });

            // Uploading the same file again flags the blank Group row and still imports it as a new person.
            upload("csv", csrf, csv).then((token) => {
                const request = { token, mapping };
                post("csv/preview-groups", csrf, request)
                    .its("newNamesakes").should("deep.eq", [{ line: 4, name: `Ana ${repeatSurname}` }]);
                post("csv/execute", csrf, request).its("imported").should("eq", 1);
            });
            upload("csv", csrf, `${header}\nana,${repeatSurname},`).then((token) => {
                post("csv/preview-groups", csrf, { token, mapping })
                    .its("newNamesakes").should("deep.eq", [{ line: 2, name: `ana ${repeatSurname}` }]);
            });
        });
    });

    it("refuses a people import until First Name and Last Name are both mapped", () => {
        cy.freshAdminApiLogin();
        cy.sessionCsrfToken().then((csrf) => {
            upload("csv", csrf, `FirstName,LastName,Group\nNoName,${surname},`).then((token) => {
                const message = "Map a column to First Name and a column to Last Name. Rows without both names cannot be imported.";
                post("csv/preview-groups", csrf, { token, mapping: { FirstName: "FirstName" } }, 400)
                    .its("message").should("eq", message);
                post("csv/execute", csrf, { token, mapping: { LastName: "LastName", Group: "Group" } }, 400)
                    .its("message").should("eq", message);
            });
        });
    });
});
