/// <reference types="cypress" />

import { leaveDemoDatePending } from "../../support/demo-important-date-fixtures.js";
import { pdfText } from "../../support/pdf-text.js";

/**
 * Demo Data Import Tests (Steps 4-5)
 * 
 * Tests run after setup wizard completes:
 * 4. Go to admin page and import demo data via UI workflow
 * 5. Ensure system has users and navigates correctly
 * 
 * Prerequisites: Setup wizard must have completed (01-setup-wizard.spec.js)
 */

describe('02 - Demo Data Import', () => {
    const signInAsDemoMember = (emailKey) => {
        cy.env([emailKey]).then((credentials) => {
            cy.visit('/portal/login');
            cy.get(`#portalDemoSignInForm button[value="${credentials[emailKey]}"]`).click();
            cy.location('pathname').should('match', /\/portal\/$/);
        });
    };

    let importedPeople;

    const isoDay = (offsetDays) => {
        const day = new Date();
        day.setDate(day.getDate() + offsetDays);
        return day.toISOString().slice(0, 10);
    };

    // The Owner created by the wizard in spec 01
    const ownerCredentials = {
        username: 'owner@testchurch.org',
        password: 'OwnerP@ss1234!'
    };

    // Helper function to login. The Owner's password is the one the wizard
    // set in spec 01; it never changes during this suite.
    const loginAsAdmin = () => {
        cy.visit('/login');
        cy.get('input[name=User]').type(ownerCredentials.username);
        cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');
        cy.expectStaffSignedIn({ timeout: 15000 });
    };

    // The import shortens the administrator's tables to five rows; search so the account is on the page.
    const accountRow = (userName) => {
        cy.get('#user-listing-table_wrapper .dt-search input').clear().type(userName);
        return cy.get('#user-listing-table tbody tr').should('have.length', 1).and('contain.text', userName);
    };

    const assertLoadedPortrait = (selector, endpoint) => {
        cy.get(selector).first().scrollIntoView();
        cy.get(selector).first().should(($portrait) => {
            expect($portrait.attr('src')).to.match(endpoint);
            expect($portrait[0].naturalWidth).to.be.greaterThan(0);
        });
    };

    describe('Import Demo Data via Admin UI', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        it('should navigate to admin dashboard', () => {
            cy.visit('/admin/');

            // Should see admin dashboard
            cy.contains('Admin Dashboard').should('be.visible');

            // Should see the maintenance tasks
            cy.contains('Troubleshooting').should('be.visible');

            // Only the Owner exists yet, so the data setup bar is offered.
            cy.get('#setupDataBanner a[href$="/admin/setup"]').should('be.visible');
        });

        it('discloses the public Member Portal sign-ins before importing demo data', () => {
            cy.visit('/admin/setup');

            // Wait for page to fully load
            cy.get('#importDemoDataSetup', { timeout: 10000 }).should('be.visible');

            // Click Load demo data
            cy.get('#importDemoDataSetup').click();
            
            // Should see confirmation overlay
            cy.get('#demoImportModal', { timeout: 5000 }).should('be.visible');
            
            // Should see the confirmation content
            cy.contains('Import Demo Data').should('be.visible');
            cy.get('#demoImportMemberSignIn').should('be.visible')
                .and('contain.text', 'anyone who can open this site sign in to the Member Portal as two demo members')
                .and('contain.text', 'Start Fresh removes both sign-ins and the sample data')
                .and('contain.text', 'To keep the sample data and turn off all member sign-ins')
                .and('contain.text', 'Admin → Member Portal → Sign-in and turn off Let members sign in with their email');
            
            // Should have confirm and cancel buttons
            cy.get('#demoImportCancelBtn').should('be.focused');
            cy.get('#demoImportConfirmBtn').should('be.visible');
            cy.get('#demoImportCancelBtn').should('be.visible');
        });

        it('lands on the Setup Dashboard and explores the demo data from it', () => {
            cy.location('pathname').should('match', /\/admin\/setup$/);
            cy.get('[data-notification-id="demo-mode"]').should('not.exist');

            cy.intercept('POST', '**/admin/api/demo/load', (req) => {
                req.continue((res) => res.setDelay(3000));
            }).as('loadDemo');
            cy.get('#importDemoDataSetup').click();
            cy.get('#demoImportModal', { timeout: 5000 }).should('be.visible');
            cy.get('#demoImportConfirmBtn').click();
            cy.get('#demoImportProgress').should('be.visible').and('contain.text', 'This can take up to a minute.');
            cy.get('#demoImportElapsed').should(($elapsed) => expect($elapsed.text()).to.match(/^0:0[1-9]$/)).then(($elapsed) => {
                const first = Number($elapsed.text().split(':')[1]);
                cy.get('#demoImportElapsed').should(($later) => {
                    const [minutes, seconds] = $later.text().split(':').map(Number);
                    expect(minutes * 60 + seconds).to.be.greaterThan(first);
                });
            });
            cy.wait('@loadDemo', { responseTimeout: 300000 }).then(({ response }) => {
                expect(response.statusCode).to.eq(200);
                expect(response.body.success).to.eq(true);
                expect(response.body.imported.families).to.be.at.least(300);
                expect(response.body.imported.people).to.be.at.least(700);
                importedPeople = response.body.imported.people;
            });
            cy.location('pathname', { timeout: 300000 }).should('match', /\/people\/dashboard$/);
            cy.visit('/admin/setup');
            cy.get('#keepExploring').should('be.visible');
            cy.get('#tryMemberPortal').should('be.visible').click();
            cy.location('pathname').should('match', /\/portal\/login$/);
            cy.get('#portalDemoSignInForm button').should('have.length', 2);
            cy.contains('#portalDemoSignInForm button', 'Sign in as Nancy Hernandez').should('be.visible');
            cy.contains('#portalDemoSignInForm button', 'Sign in as Richard Scott').should('be.visible');
            cy.visit('/admin/setup');
            cy.get('#retryDemoGiving').should('not.exist');
            cy.visit('/people/dashboard');
            cy.get('#notificationCenterMenu').click();
            cy.get('[data-notification-id="demo-mode"]').should('be.visible').find('.js-start-fresh').should('be.visible');
        });
    });

    describe('Verify Demo Data Import', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        it('shows the full congregation on the People dashboard and in the family list', () => {
            cy.visit('/people/dashboard');
            cy.get('#peopleStatsDashboard').should(($count) => expect(Number($count.text())).to.be.at.least(700));
            cy.get('#familyCountDashboard').should(($count) => expect(Number($count.text())).to.be.at.least(300));
            cy.get('#classification-stats').should('contain.text', 'Regular Attender');
            cy.get('#family-role-stats').should('contain.text', 'Other Relative');

            cy.request('/people/family').its('body').then((html) => {
                expect(Cypress.$(html).find('#families tbody tr').length).to.be.at.least(300);
            });
        });

        it("records important dates under the installed common types", () => {
            cy.request("/admin/api/important-date-types").its("body.types").then((types) => {
                const byKey = Object.fromEntries(types.map((t) => [t.key, t]));
                expect(Object.keys(byKey)).to.include.members(["baptism", "dedication", "confirmation", "first-communion", "spiritual-birthday", "ordination", "house-blessing"]);
                expect(byKey.baptism.usage).to.be.greaterThan(0);
                expect(byKey.dedication.usage).to.be.greaterThan(0);
                expect(byKey["house-blessing"].usage).to.be.greaterThan(0);
            });
        });

        it('assigns the starter properties to demo people and families', () => {
            const listsSomeone = (kind, name, url) => {
                cy.request(`/api/people/properties/${kind}`).then(({ body }) => {
                    const { ProId } = body.find((property) => property.ProName === name);
                    cy.request(`${url}?Property=${ProId}`).its('body').then((html) => {
                        expect(Cypress.$(html).find('tbody tr').length).to.be.greaterThan(0);
                    });
                });
            };
            listsSomeone('person', 'Allergies', '/people/list');
            listsSomeone('family', 'Single Parent', '/people/family');
        });

        it('gives a named demo record each starter property and its prompt answer', () => {
            const starters = [
                ['person', 'Safeguarding Training Completed', 'Nancy Hernandez', 'March 2025'],
                ['person', 'Allergies', 'Donna Williams', 'Peanuts'],
                ['person', 'Disabled', 'Dorothy Johnson', 'Uses a wheelchair'],
                ['family', 'Single Parent', 'Williams', ''],
                ['family', 'Hosts a Home Group', 'Adams', 'Tuesday evenings'],
                ['family', 'Foster Family', 'Thompson', ''],
                ['family', 'Needs Transportation', 'Johnson', 'Ride to the 10:30 service'],
                ['family', 'Blended Family', 'Nelson', ''],
            ];
            expect(starters.map(([, property]) => property)).to.have.length(8);
            const linkPattern = { person: /\/people\/view\/(\d+)/, family: /\/people\/family\/(\d+)/ };
            const listUrl = { person: '/people/list', family: '/people/family' };

            starters.forEach(([kind, property, name, answer]) => {
                cy.request(`/api/people/properties/${kind}`).then(({ body }) => {
                    const { ProId } = body.find((definition) => definition.ProName === property);
                    cy.request(`${listUrl[kind]}?Property=${ProId}&familyActiveStatus=all`).its('body').then((html) => {
                        const link = Cypress.$(html).find('tbody a').filter((_, a) =>
                            linkPattern[kind].test(a.getAttribute('href')) && a.textContent.replace(/\s+/g, ' ').includes(name)
                        ).first();
                        expect(link.length, `${name} listed under ${property}`).to.eq(1);
                        const id = link.attr('href').match(linkPattern[kind])[1];
                        cy.visit(`/people/${kind === 'person' ? 'view' : 'family'}/${id}`);
                        cy.contains('.list-group-item strong', property)
                            .closest('.list-group-item')
                            .should('contain.text', answer);
                    });
                });
            });
        });

        it('prints a directory with addresses from the expanded congregation', () => {
            cy.downloadExport({
                method: 'POST',
                url: '/people/reports/directory',
                encoding: 'binary',
                form: true,
                body: {
                    sDirClassifications: [1, 2, 3, 5],
                    sDirRoleHead: [1],
                    sDirRoleSpouse: [2],
                    sDirRoleChild: [3],
                    bDirAddress: '1',
                    NumCols: '2',
                    PageSize: 'letter',
                    FSize: '10',
                },
            }).then(({ body, headers }) => {
                expect(headers['content-type']).to.include('application/pdf');
                return pdfText(body);
            }).then((lines) => {
                expect(lines.join(' ')).to.include('2620 Woodland Ave').and.to.include('6139 Harrison St');
            });
        });

        it('renders the geocoded congregation around Kansas City', () => {
            cy.intercept('GET', '**/api/map/families').as('demoMap');
            cy.visit('/people/map');
            cy.wait('@demoMap').its('response.body').then((families) => {
                expect(families.length).to.be.at.least(300);
                expect(new Set(families.map(({ latitude, longitude }) => `${latitude},${longitude}`)).size).to.be.at.least(250);
                for (const family of families) {
                    expect(family.latitude).to.be.within(38.85, 39.25);
                    expect(family.longitude).to.be.within(-94.85, -94.35);
                }
            });
            cy.get('#map').should('be.visible');
            cy.get('.leaflet-overlay-pane path').should('have.length.at.least', 250);
        });

        it('should import inactive families as deactivated', () => {
            cy.request('/people/family?familyActiveStatus=inactive').its('body').then((html) => {
                expect(Cypress.$(html).find('tbody tr').text()).to.contain('Torres');
            });
            cy.request('/people/family').its('body').then((html) => {
                expect(Cypress.$(html).find('tbody tr').text()).not.to.contain('Torres');
            });
        });

        it('should import inactive people as deactivated', () => {
            cy.request('/people/list?personActiveStatus=inactive').its('body').should('contain', 'Mark King');
            cy.request('/people/list').its('body').should('not.contain', 'Mark King');
        });

        it('should import dateDeceased as deceased', () => {
            cy.request('/people/list').its('body').then((html) => {
                ['Emily Clark', 'Daniel Johnson'].forEach((name) => {
                    expect(html).to.match(new RegExp(`>${name}</a>\\s*<span[^>]*title="Deceased"`));
                });
                expect(html).not.to.match(/>Charles Green<\/a>\s*<span[^>]*title="Deceased"/);
            });
        });

        it('should navigate to home page correctly (not setup)', () => {
            cy.visit('/');
            
            // Should NOT redirect to setup (system is configured)
            cy.url().should('not.include', '/setup');
            
            // Should be on dashboard or some valid page
            cy.url().should('satisfy', (url) => {
                return url.includes('/people/dashboard') || 
                       url.includes('/admin') || 
                       url.includes('/Menu.php') ||
                       !url.includes('/setup');
            });
        });

        it('should show people listing with demo data', () => {
            cy.visit('/people/list');

            // Should see the people listing
            cy.contains('People').should('be.visible');

            // Should have table with people data + rows populated via DataTables
            // AJAX. The .should('have.length.at.least') auto-retries so no
            // explicit wait is needed.
            cy.get('table', { timeout: 10000 }).should('exist');
            cy.get('table tbody tr', { timeout: 10000 }).should('have.length.at.least', 1);
        });

        it('fills the photo directory and opens a person profile with a portrait', () => {
            const portraitSelector = "#photo-grid .avatar[style*='/photo']";
            cy.request('/people/photos?photosOnly=0&perPage=0').its('body').then((html) => {
                const directory = Cypress.$(html);
                const portraits = directory.find(portraitSelector);
                expect(portraits.length, 'directory entries with a portrait')
                    .to.be.greaterThan(directory.find('#photo-grid .card').length * 0.8);
            });

            cy.visit('/people/photos');
            cy.get(portraitSelector).first().parent('a').click();
            assertLoadedPortrait('#uploadImageButton img', /\/api\/person\/\d+\/photo/);
        });

        it('shows family portraits across the demo households', () => {
            cy.request('/api/families/latest').its('body.families').then((families) => {
                expect(families).to.have.length.at.least(5);
                families.forEach(({ FamilyId }) => {
                    cy.request(`/api/family/${FamilyId}/photo`).its('headers.content-type').should('eq', 'image/jpeg');
                });
                cy.visit(`/people/family/${families[0].FamilyId}`);
                assertLoadedPortrait('#uploadImageTrigger img', /\/api\/family\/\d+\/photo/);
            });
        });

        it('shows a portrait next to a demo attendee in staff check-in', () => {
            cy.request('/event/checkin').its('body').then((html) => {
                const eventId = Cypress.$(html).find('#EventSelector option').filter((_, option) =>
                    option.textContent.includes('Sunday Worship Service'),
                ).last().val();
                expect(eventId, 'past demo worship service').to.be.ok;
                cy.visit(`/event/checkin/${eventId}`);
                assertLoadedPortrait('#checkedinTable tbody img', /\/api\/person\/\d+\/photo/);
            });
        });
    });

    describe('Verify demo kiosk portraits', () => {
        let kioskId;
        let visibility;
        const visibilityUrl = '/admin/api/system/config/sKioskVisibilityTimestamp';

        after(() => {
            if (kioskId) {
                cy.request('DELETE', `/kiosk/api/devices/${kioskId}`);
            }
            if (visibility !== undefined) {
                cy.request('POST', visibilityUrl, { value: visibility });
            }
        });

        it('serves portraits for a class roster and a child on the kiosk', () => {
            loginAsAdmin();

            cy.request(visibilityUrl).its('body.value').then((value) => {
                visibility = value;
            });
            cy.request('/kiosk/api/devices').its('body.KioskDevices').then((before) => {
                cy.request('POST', '/kiosk/api/allowRegistration');
                cy.request('/kiosk/device/');
                cy.request('/kiosk/api/devices').its('body.KioskDevices').then((after) => {
                    const added = after.filter(({ Id }) => !before.some((device) => device.Id === Id));
                    expect(added).to.have.length(1);
                    kioskId = added[0].Id;
                    cy.request('POST', `/kiosk/api/devices/${kioskId}/accept`);
                });
            });

            cy.request('/event/checkin').its('body').then((html) => {
                const eventId = Cypress.$(html).find('#EventSelector option').filter((_, option) =>
                    option.textContent.includes('Sunday School - Angels Class'),
                ).first().val();
                expect(eventId, 'demo Sunday School class event').to.be.ok;
                cy.request('POST', `/kiosk/api/devices/${kioskId}/assignment`, { assignmentType: 1, eventId });
            });
            cy.request('/kiosk/device/activeClassMembers').its('body.People').then((people) => {
                expect(people).to.have.length.at.least(3);
                expect(people.every(({ hasPhoto }) => hasPhoto)).to.eq(true);
                const student = people.find(({ RoleName }) => RoleName === 'Student');
                expect(student, 'a demo student on the roster').to.exist;
                cy.request(`/kiosk/device/activeClassMember/${student.Id}/photo`)
                    .its('headers.content-type').should('eq', 'image/jpeg');
            });
        });
    });

    describe('Verify Demo Group Rosters', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        it('assigns the preferred Welcome Team leader by external ID without an email', () => {
            cy.request('/api/groups/').then(({ body: groups }) => {
                const welcomeTeam = groups.find((group) => group.Name === 'Welcome Team');
                expect(welcomeTeam, 'Welcome Team').to.exist;
                cy.request(`/api/groups/${welcomeTeam.Id}/events`).then(({ body: members }) => {
                    const leaders = members.filter((member) => welcomeTeam.roles[member.RoleId - 1] === 'Leader');
                    expect(leaders).to.have.length(1);
                    const { PersonId, Person } = leaders[0];
                    expect(Person).to.include({ FirstName: 'Thomas', LastName: 'Hernandez', Email: null });

                    cy.visit(`/people/view/${PersonId}`);
                    cy.get('#personExternalId').should('contain.text', 'P-00004');
                    cy.visit(`/people/family/${Person.FamId}`);
                    cy.get('#familyExternalId').should('contain.text', 'F-00002');
                });
            });
        });

        it('gives every imported person a roster and keeps home groups small', () => {
            expect(importedPeople).to.be.greaterThan(0);
            const memberIds = new Set();
            cy.request('/api/groups/').then(({ body }) => {
                const groups = body.filter((group) => group.ministryId === null);
                const homeGroups = groups.filter((group) => group.Name.startsWith('Home Group '));
                expect(homeGroups).to.have.length.at.least(4);
                expect(groups.map((group) => group.Name)).to.include.members([
                    'Worship Service', 'Welcome Team', 'Community Care Team', 'Senior Fellowship', 'Youth Meeting',
                ]);
                expect(groups.find((group) => group.Name === 'Youth Meeting').Type).not.to.eq(4);
                groups.forEach((group) => {
                    expect(group.memberCount, group.Name).to.be.greaterThan(0);
                    cy.request(`/api/groups/${group.Id}/events`).then(({ body: members }) => {
                        members.forEach((member) => memberIds.add(member.PersonId));
                        if (homeGroups.includes(group)) {
                            expect(members.length, group.Name).to.be.within(8, 12);
                            const hosts = members.filter((member) => group.roles[member.RoleId - 1] === 'Leader');
                            expect(hosts, `${group.Name} host`).to.have.length(1);
                            expect(hosts[0].Person.FamId, `${group.Name} host household`).to.be.greaterThan(0);
                        }
                    });
                });
            }).then(() => {
                expect(memberIds.size, 'unique people on demo rosters').to.eq(importedPeople);
            });
        });

        it('shows teachers and students in the matching Sunday School grades', () => {
            const classLevels = {
                'Angels class': [4, 5],
                'Class 1-3': [6, 8],
                'Class 4-5': [9, 10],
                'Class 6-8': [11, 13],
                'High School Class': [14, 17],
            };
            const students = new Set();
            cy.request('/api/groups/').then(({ body }) => {
                const classes = body.filter((group) => group.Type === 4);
                expect(classes.map((group) => group.Name)).to.have.members(Object.keys(classLevels));
                classes.forEach((group) => {
                    cy.request(`/api/groups/${group.Id}/events`).then(({ body: members }) => {
                        const teachers = members.filter((member) => group.roles[member.RoleId - 1] === 'Teacher');
                        const roster = members.filter((member) => group.roles[member.RoleId - 1] === 'Student');
                        expect(teachers, `${group.Name} teachers`).to.have.length.at.least(2);
                        expect(roster, `${group.Name} students`).not.to.be.empty;
                        expect(roster.some((member) => member.Person.GradeId !== null), `${group.Name} grades`).to.eq(true);
                        roster.forEach(({ PersonId, Person: { GradeId } }) => {
                            expect(students.has(PersonId), `student ${PersonId} belongs to one class`).to.eq(false);
                            students.add(PersonId);
                            if (group.Name !== 'Angels class' || GradeId !== null) {
                                expect(GradeId, `${group.Name} student grade`).to.be.within(...classLevels[group.Name]);
                            }
                        });
                    });
                });

                const elementary = classes.find((group) => group.Name === 'Class 1-3');
                cy.visit(`/groups/sundayschool/class/${elementary.Id}`);
                cy.get('.ss-member[data-role="Teacher"]').should('have.length.at.least', 2);
                cy.get('#sundayschool tr[data-role="Student"] td:nth-child(2)').first()
                    .invoke('text').should('match', /^[123](st|nd|rd)$/);
            });
        });
    });

    describe('Verify Events and Attendance Demo Data', () => {
        const eventDay = (event) => event.Start.slice(0, 10);
        const checkSeason = (events, title, today, weekday) => {
            const days = events.filter((event) => event.Title === title).map(eventDay).sort();
            const past = days.filter((day) => day < today);
            const future = days.filter((day) => day > today);
            expect(days, title).to.have.length(24);
            for (const season of [past, future]) {
                expect(season, title).to.have.length(12);
                const dates = season.map((day) => new Date(day));
                expect(dates.every((date) => date.getUTCDay() === weekday), title).to.equal(true);
                dates.slice(1).forEach((date, index) => {
                    expect((date - dates[index]) / 86400000, title).to.equal(7);
                });
            }
        };
        const attendanceReport = (type, from, to, group) => cy.request({
            url: '/people/reports/attendance',
            qs: { eventType: type, from, to, ...(group ? { group } : {}) },
        }).then(({ body }) => {
            const report = Cypress.$(body);
            expect(report.find('#attendanceEvents').text()).to.equal('12');
            const weeks = JSON.parse(report.find('#attendanceChart').attr('data-weeks'));
            const counts = weeks.map(({ attendees }) => attendees);
            expect(counts.filter((count) => count > 0)).to.have.length(12);
            expect(new Set(counts).size, 'weekly headcounts vary').to.be.greaterThan(1);
            const percentages = report.find('#reportResults tr[data-person-id] td:nth-child(4)')
                .map((_, cell) => parseInt(cell.textContent.trim(), 10)).get();
            expect(percentages.some((value) => value > 0 && value < 100)).to.equal(true);
            return counts;
        });
        const calendarEvents = (calendars, name) => {
            const calendar = calendars.find(({ Name }) => Name === name);
            expect(calendar, name).to.exist;
            return cy.request(`/api/calendars/${calendar.Id}/events`).its('body');
        };

        beforeEach(() => {
            loginAsAdmin();
        });

        it('shows a season behind and ahead on the church, class, and youth calendars', () => {
            cy.request('/api/calendars').its('body.Calendars').then((calendars) => {
                calendarEvents(calendars, 'Church Events').then((events) => {
                    const today = eventDay(events.find(({ Title }) => Title === 'Midday Prayer Meeting'));
                    checkSeason(events, 'Sunday Worship Service', today, 0);
                    checkSeason(events, 'Adult Bible Study', today, 3);
                    const supperDay = eventDay(events.find(({ Title }) => Title === 'Community Supper'));
                    expect(supperDay > today, 'Community Supper is upcoming').to.equal(true);

                    calendarEvents(calendars, 'Sunday School').then((classes) => {
                        checkSeason(classes, 'Sunday School - Angels Class', today, 0);
                        checkSeason(classes, 'Sunday School - Class 1-3', today, 0);
                    });
                    calendarEvents(calendars, 'Youth Ministry').then((meetings) => {
                        checkSeason(meetings, 'Youth Group Night', today, 5);
                        checkSeason(meetings, 'Boys Scouts Troop Meeting', today, 2);
                    });
                });
            });
        });

        it('reports varied attendance and removes the attendance batch while preserving its events', () => {
            cy.request('/api/calendars').its('body.Calendars').then((calendars) => {
                calendarEvents(calendars, 'Church Events').then((events) => {
                    const today = eventDay(events.find(({ Title }) => Title === 'Midday Prayer Meeting'));
                    const pastWorship = events.filter((event) => event.Title === 'Sunday Worship Service' && eventDay(event) < today);
                    const from = pastWorship.map(eventDay).sort()[0];
                    attendanceReport(pastWorship[0].Type, from, today).then((counts) => {
                        expect(Math.min(...counts.filter((count) => count > 0)), 'worship check-ins').to.be.greaterThan(50);
                    });
                    const pastStudy = events.filter((event) => event.Title === 'Adult Bible Study' && eventDay(event) < today);
                    attendanceReport(pastStudy[0].Type, pastStudy.map(eventDay).sort()[0], today).then((counts) => {
                        expect(Math.min(...counts.filter((count) => count > 0)), 'adult study check-ins').to.be.greaterThan(0);
                    });

                    calendarEvents(calendars, 'Sunday School').then((events) => {
                        const angels = events.filter((event) => event.Title === 'Sunday School - Angels Class');
                        const past = angels.find((event) => eventDay(event) < today);
                        const future = angels.find((event) => eventDay(event) > today);
                        cy.request(`/api/events/${past.Id}/roster`).its('body').then(({ groups, stats }) => {
                            expect(stats.checkedIn).to.be.within(1, stats.total - 1);
                            attendanceReport(past.Type, from, today, groups[0].id);
                        });
                        cy.request(`/api/events/${future.Id}/roster`).its('body.stats').then((stats) => {
                            expect(stats.total).to.be.greaterThan(0);
                            expect(stats.checkedIn).to.equal(0);
                        });

                        cy.visit('/admin/import/batches');
                        cy.contains('#importBatches tbody th', 'events.csv').closest('tr').contains('Check Import').click();
                        cy.get('#importBatchCounts tr[data-kind="attendance"] [data-count="landed"]').should(($count) => {
                            expect(Number($count.text())).to.be.greaterThan(0);
                        });
                        cy.contains('button', 'Remove Import Batch').click();
                        cy.get('.bootbox-confirm .bootbox-accept').click();
                        cy.contains('[role="alert"]', 'Import batch removed.', { timeout: 120000 }).should('be.visible');
                        cy.request(`/api/events/${past.Id}/roster`).its('body.stats.checkedIn').should('eq', 0);
                    });
                });
            });
        });
    });

    describe('Verify Finance Demo Data', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        const cents = (amount) => Math.round(Number(amount) * 100);

        it('reconciles two full years across deposits, the fund report and a giving statement', () => {
            cy.request('/api/fiscalyear').then(({ body: { fyId } }) => {
                const years = [fyId + 1996 - 2, fyId + 1996 - 1];
                cy.request('/api/deposits/dashboard?all=1').then(({ body: deposits }) => {
                    const latest = deposits.at(-1);
                    expect(latest.Closed, 'latest offering is open').to.eq(false);
                    expect(deposits.slice(0, -1).every(({ Closed }) => Closed), 'past offerings are closed').to.eq(true);

                    years.forEach((year) => {
                        const yearDeposits = deposits.filter(({ Date }) => Date.startsWith(String(year)));
                        expect(yearDeposits, `weekly offerings in ${year}`).to.have.length.within(52, 53);
                        expect(yearDeposits.every(({ Date: date }) => new Date(date).getUTCDay() === 0)).to.eq(true);

                        cy.request(`/api/deposits/dashboard-by-fund?from=${year}-01-01&to=${year}-12-31`).then(({ body: { dates, funds } }) => {
                            expect(dates).to.deep.eq(yearDeposits.map(({ Date }) => Date));
                            expect(funds.map(({ name }) => name)).to.include.members([
                                'General Fund', 'Missions & Outreach', 'Building Fund', 'Benevolence',
                            ]);

                            const deposit = yearDeposits[3];
                            const depositTotal = funds.reduce((sum, { data }) => sum + cents(data[3]), 0);
                            cy.request(`/api/deposits/${deposit.Id}/payments`).then(({ body: payments }) => {
                                expect(payments.length).to.be.greaterThan(10);
                                expect(payments.every(({ Date, DepId }) => Date === deposit.Date && DepId === deposit.Id)).to.eq(true);
                                expect(payments.reduce((sum, payment) => sum + cents(payment.sumAmount), 0)).to.eq(depositTotal);
                                cy.request(`/api/payments/pledges/${encodeURIComponent(payments[0].GroupKey)}/history`)
                                    .its('body.history')
                                    .should((history) => expect(history.map(({ action }) => action), 'recorded by the pledge writer').to.deep.eq(['payment.create']));
                            });

                            cy.request(`/finance/pledge/dashboard?fyid=${year - 1996}`).then(({ body: html }) => {
                                const page = Cypress.$(Cypress.$.parseHTML(html));
                                const fundRows = page.find('#pledgeFundSummary tbody tr').toArray();
                                funds.forEach(({ fundId, name, data }) => {
                                    const row = fundRows.find((element) => Cypress.$(element).find(`[data-fund-id="${fundId}"]`).length);
                                    const columns = Cypress.$(row).find('td');
                                    const pledged = cents(columns.eq(1).attr('data-order'));
                                    const paid = cents(columns.eq(2).attr('data-order'));
                                    expect(pledged, `${name} has pledges in ${year}`).to.be.greaterThan(0);
                                    expect(paid, `${name} reconciles in ${year}`).to.eq(data.reduce((sum, amount) => sum + cents(amount), 0));
                                    expect(paid / pledged, `${name} commitment fulfillment`).to.be.within(0.8, 1.2);
                                });

                                const familyRows = page.find('#familyPledges tbody tr');
                                const profile = familyRows.first().find('td').first().find('a');
                                const familyId = profile.attr('href').split('/').at(-1);
                                const family = familyRows.filter((_, row) => Cypress.$(row).find('td').first().find('a').attr('href') === profile.attr('href'));
                                const familyTotal = family.toArray().reduce((sum, row) => sum + cents(Cypress.$(row).find('td').eq(4).attr('data-order')), 0);
                                const envelope = Number(family.first().find('td').eq(1).text().trim());
                                expect(envelope).to.be.greaterThan(0);

                                cy.request({
                                    url: `/finance/reports/giving-statements/download?familyId=${familyId}&year=${year}`,
                                    encoding: 'binary',
                                }).then(({ body }) => pdfText(body)).then((lines) => {
                                    const statement = lines.join(' ');
                                    expect(statement).to.include(profile.text().trim());
                                    expect(statement).to.match(new RegExp(`Envelope:\\s*${envelope}\\b`));
                                    const total = statement.match(/Total contributions\s*\$\s*([\d,.]+)/);
                                    expect(total, 'printed statement total').to.exist;
                                    expect(cents(total[1].replaceAll(',', ''))).to.eq(familyTotal);
                                });
                            });
                        });
                    });
                });
            });
        });

        it('should show finance dashboard after demo import', () => {
            cy.visit('/finance/');

            // Should see the finance dashboard title
            cy.contains('Finance Dashboard').should('be.visible');
        });

        it('shows an active bazaar with donated lots, winners, and registered buyers', () => {
            cy.visit('/fundraiser/');
            cy.contains('#fundraisers tbody tr', 'Christmas Bazaar').within(() => {
                cy.contains('td', /^Active$/).should('be.visible');
                cy.contains('a', 'Christmas Bazaar').click();
            });

            cy.contains('.page-title', 'Christmas Bazaar').should('be.visible');
            cy.get('table tbody tr').should('have.length.at.least', 10);
            cy.contains('table tbody tr', 'Handcrafted entryway bench')
                .should('contain.text', 'Jason Johnson')
                .and('contain.text', 'Sold');
            cy.contains('table tbody tr', 'Lake cabin weekend').should('contain.text', 'Unsold');
            cy.contains('table tbody tr', 'Handmade ornaments')
                .should('contain.text', 'Sold')
                .and('not.contain.text', 'Unsold');

            cy.contains('a', 'View Buyers').click();
            cy.get('table tbody tr').should('have.length.at.least', 12);
            cy.contains('table tbody tr', 'Kevin Thomas').within(() => {
                cy.get('td').eq(1).find('a').should(($paddle) => {
                    expect($paddle.text().trim()).to.eq('15');
                });
            });
        });

        it('includes multibuy purchases in the bazaar buyer statements', () => {
            cy.request('/api/fundraisers').then(({ body }) => {
                const bazaar = body.fundraisers.find((fundraiser) => fundraiser.title === 'Christmas Bazaar');
                expect(bazaar, 'imported bazaar').to.exist;
                cy.request({
                    url: `/fundraiser/${bazaar.id}/reports/statement`,
                    encoding: 'binary',
                }).then(({ body: pdf, headers }) => {
                    expect(headers['content-type']).to.include('application/pdf');
                    return pdfText(pdf).then((lines) => {
                        expect(lines.join(' ')).to.include('C3 3 Holiday cookie boxes');
                    });
                });
            });
        });

    });

    describe('Verify Volunteer Demo Data', () => {
        const DEMO_MINISTRIES = ['Worship', 'Hospitality', "Children's Ministry", 'Production'];

        const demoStaffing = () => {
            const assignments = [];
            let gaps = 0;
            return cy
                .request(`/api/ministries/occurrences?from=${isoDay(-1)}&to=${isoDay(60)}`)
                .then(({ body }) => {
                    expect(body.occurrences, 'upcoming occurrences').to.have.length.greaterThan(0);
                    body.occurrences.forEach((occurrence) => {
                        cy.request(`/api/ministries/occurrences/${occurrence.id}/staffing`).then(({ body: staffing }) => {
                            staffing.requirements.forEach((requirement) => {
                                gaps += requirement.gapCount;
                                assignments.push(...requirement.assignments);
                            });
                        });
                    });
                })
                .then(() => ({ assignments, gaps }));
        };

        beforeEach(() => {
            loginAsAdmin();
        });

        it('should give each serving team a qualified roster and staffed shifts', () => {
            cy.request('/api/ministries/ministries').then(({ body }) => {
                const ministries = body.ministries.filter((m) => DEMO_MINISTRIES.includes(m.name));
                expect(ministries.map((m) => m.name)).to.have.members(DEMO_MINISTRIES);
                cy.request('/api/ministries/dashboard').then(({ body: dashboard }) => {
                    ministries.forEach((ministry) => {
                        cy.request(`/api/ministries/ministries/${ministry.id}`).then(({ body: detail }) => {
                            expect(detail.teams, `${ministry.name} teams`).to.have.length.at.least(1);
                            detail.teams.forEach((team) => {
                                const shifts = dashboard.upcoming.filter((shift) => shift.teamId === team.id);
                                expect(shifts, team.name).to.have.length.at.least(3);
                                expect(shifts.some((shift) => shift.requiredCount > 0 && shift.gapCount === 0), team.name)
                                    .to.eq(true);
                                cy.request(`/api/ministries/teams/${team.id}/members`).then(({ body: roster }) => {
                                    const qualified = roster.members.filter((member) => member.inPool && member.qualifications.length > 0);
                                    expect(qualified, team.name).to.have.length.at.least(4);
                                });
                            });
                        });
                    });
                });
            });
        });

        it('should show completed service on past rosters across all four ministries', () => {
            cy.request('/api/ministries/dashboard').then(({ body: dashboard }) => {
                cy.request(`/api/ministries/occurrences?from=${isoDay(-30)}&to=${dashboard.from}`).then(({ body }) => {
                    const past = body.occurrences.filter((shift) => shift.occurrenceDate < dashboard.from);
                    expect(past, 'historical team shifts').to.have.length(5);
                    expect(new Set(past.map((shift) => shift.ministryId)).size).to.eq(DEMO_MINISTRIES.length);
                    past.forEach((shift) => {
                        cy.request(`/api/ministries/occurrences/${shift.id}/staffing`).then(({ body: roster }) => {
                            const served = roster.requirements.flatMap((requirement) => requirement.assignments);
                            expect(served, shift.scheduleName).to.have.length(shift.requiredCount);
                            served.forEach((assignment) => expect(assignment.status).to.eq('completed'));
                        });
                    });
                });
            });
        });

        it('should staff the upcoming occurrences with accepted, pending and declined volunteers and leave gaps', () => {
            demoStaffing().then(({ assignments, gaps }) => {
                const statuses = assignments.map((a) => a.status);
                expect(statuses).to.include.members(['accepted', 'pending', 'declined']);
                expect(gaps, 'open positions').to.be.greaterThan(0);
            });
        });

        it('should queue no volunteer email for the demo assignments', () => {
            demoStaffing().then(({ assignments }) => {
                expect(assignments).to.have.length.greaterThan(0);
                assignments.forEach((assignment) => {
                    cy.request(`/api/ministries/assignments/${assignment.id}/notifications`).then(({ body }) => {
                        body.notifications.forEach((notification) => {
                            expect(notification.status, notification.dedupeKey).to.eq('skipped');
                            expect(notification.lastError, notification.dedupeKey).to.eq('demo data import');
                        });
                    });
                });
            });
        });
    });

    describe('Verify Member Portal Demo Data', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        it('should share the demo calendars in the Member Portal', () => {
            cy.request('/admin/api/member-portal/calendars').then(({ body }) => {
                const shared = body.calendars.filter((c) => c.visible).map((c) => c.name);
                expect(shared).to.have.members(['Church Events', 'Youth Ministry', 'Sunday School']);
            });
        });

        it('should show demo events on the portal calendar', () => {
            const from = new Date().toISOString().slice(0, 10);
            cy.request(`/api/portal/calendar/events?from=${from}`).then(({ body }) => {
                expect(body.events.map((e) => e.title)).to.include('Sunday Worship Service');
            });
        });

        it('should hold every Sunday service on a Sunday, whatever day the import ran', () => {
            cy.request(`/api/portal/calendar/events?from=${isoDay(-10)}&to=${isoDay(40)}`).then(({ body }) => {
                const sundayEvents = body.events.filter((e) => e.title.startsWith('Sunday'));
                expect(sundayEvents, 'Sunday services and classes').to.have.length.at.least(5);
                sundayEvents.forEach((event) => {
                    const day = new Date(`${event.start.slice(0, 10)}T12:00:00Z`).getUTCDay();
                    expect(day, `${event.title} on ${event.start}`).to.eq(0);
                });
            });
        });
    });

    describe('Explore the Member Portal with demo accounts', () => {
        it('shows the giving household, its statement and the opted-in directory', () => {
            signInAsDemoMember('demo.giving.email');
            cy.visit('/portal/family');
            cy.get('#portal-family-members').should('contain.text', 'Thomas Hernandez');

            cy.visit('/portal/giving');
            cy.get('#history-year option:selected').invoke('val').then((year) => {
                cy.request({ url: '/portal/giving/statement', qs: { year }, encoding: 'binary' }).then(({ body, headers }) => {
                    expect(headers['content-type']).to.contain('application/pdf');
                    return pdfText(body);
                }).then((lines) => {
                    // The recipient name prints in the #10 envelope window block, which sits
                    // above the title on the page, so its line no longer follows the title at
                    // a fixed offset in the extracted text. Assert it is present as its own line.
                    expect(lines).to.include('Hernandez');
                    expect(lines).to.include('Total contributions');
                    expect(lines).to.include('Building Fund');
                });
            });

            cy.visit('/portal/directory');
            cy.get('[data-directory-entry^="family-"]').should('have.length.within', 25, 35);
            cy.contains('[data-directory-entry^="family-"]', 'Nancy Hernandez')
                .find('img[src*="/api/portal/directory/family/"]')
                .scrollIntoView()
                .should(($photo) => expect($photo[0].naturalWidth).to.be.greaterThan(0));
            cy.get('.portal-directory').should('not.contain.text', 'Brian Robinson');
        });

        it('shows the volunteer household and its Welcome Desk assignment', () => {
            signInAsDemoMember('demo.volunteer.email');
            cy.visit('/portal/family');
            cy.get('#portal-family-members').should('contain.text', 'Joseph Scott');
            cy.visit('/portal/volunteer/schedule');
            cy.get('#assignments-content').should('be.visible').and('contain.text', 'Welcome Desk');

            cy.visit('/people/dashboard');
            cy.location('pathname').should('match', /\/session\/begin$/);
        });

        it('refuses any other imported person through demo sign-in', () => {
            cy.visit('/portal/login');
            cy.get('#portalDemoSignInForm button').first().invoke('val', 'edward.lee@demo.churchcrm.io').click();
            cy.get('#portalSignInFailed').should('be.visible');
        });
    });

    describe('Demo mode settings', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        it('turns on the Member Portal sign-in an evaluator can try with Login as Person', () => {
            ['bMemberSignIn', 'bAllowLoginAsPerson', 'bPortalShowDirectory', 'bEnabledFundraiser'].forEach((key) => {
                cy.request(`/admin/api/system/config/${key}`).its('body.value').should('eq', '1');
            });
        });

        it('turns on usage statistics, as the import dialog says — and leaves Google Analytics off', () => {
            cy.request('/admin/api/system/config/sTelemetryLevel').its('body.value').should('eq', 'full');
            cy.visit('/plugins/management');
            cy.get('.card[data-plugin-id="google-analytics"]', { timeout: 10000 })
                .find('.badge')
                .should('contain', 'Disabled');
        });
    });

    describe('Demo User Accounts', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        it('lists a demo account for each kind of access and account state', () => {
            cy.visit('/admin/system/users');
            [
                'stephanie.scott',
                'matthew.johnson',
                'cynthia.thompson',
                'kevin.thomas',
                'laura.lee',
                'steven.thompson',
                'margaret.rodriguez',
                'donna.jackson',
            ].forEach((userName) => accountRow(userName));

            accountRow('stephanie.scott').find('[data-cy="user-roles"]').should('contain.text', 'Administrator');
            cy.get('#user-listing-table').should('not.contain.text', 'Legacy');
            accountRow('stephanie.scott').find('[data-cy="two-factor-required-badge"]').should('exist');
            accountRow('donna.jackson').find('[data-cy="user-roles"]').should('contain.text', 'View only');
            accountRow('donna.jackson').find('td:nth-child(6)').should('contain.text', '—');
            accountRow('cynthia.thompson').find('td:nth-child(6)').should('contain.text', 'Must change password');
            accountRow('kevin.thomas').find('td:nth-child(4)').should('contain.text', 'Never');
            accountRow('laura.lee').find('td:nth-child(6)').should('contain.text', 'Locked');
            accountRow('matthew.johnson').find('td:nth-child(4)').invoke('text').should('not.contain', 'Never');
        });

        it('gives one demo account two roles', () => {
            cy.visit('/admin/system/users');
            accountRow('steven.thompson').find('[data-bs-toggle="dropdown"]').click();
            cy.get('#user-listing-table tbody tr a[href$="/edit"]').should('be.visible').click();
            cy.get('#role-pastor').should('be.checked');
            cy.get('#role-administrator').should('be.checked');
        });
    });

    describe('Re-run the Demo Import', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        it('preserves existing families, people, giving, ministries, calendars and dates when reloaded', () => {
            let baptism;
            let dedication;
            let houseBlessing;
            let familyDates;
            let datePath;
            let sample;
            let csrf;
            cy.sessionCsrfToken().then((token) => { csrf = token; });
            const changeType = (type, body) => cy.request({
                method: 'PATCH',
                url: `/admin/api/important-date-types/${type.id}`,
                headers: { 'X-CSRF-Token': csrf },
                body,
            });
            const editSample = (body) => cy.request({
                method: 'PUT',
                url: datePath,
                headers: { 'X-CSRF-Token': csrf },
                body,
            });
            cy.request('/admin/api/important-date-types').its('body.types').then((types) => {
                baptism = types.find((type) => type.key === 'baptism');
                dedication = types.find((type) => type.key === 'dedication');
                houseBlessing = types.find((type) => type.key === 'house-blessing');
                changeType(baptism, { active: false, showOnCalendar: false });
                changeType(dedication, { allowMultiple: true });
            });
            cy.request('/api/persons/search/rebecca.garcia@demo.churchcrm.io').its('body.0.objid').then((id) => {
                const path = `/api/person/${id}/important-dates`;
                cy.request(`/api/person/${id}`).its('body.FamId').then((familyId) => {
                    familyDates = `/api/family/${familyId}/important-dates`;
                    cy.request(familyDates).its('body.dates').then((dates) => {
                        const pending = dates.find((date) => date.typeId === houseBlessing.id);
                        expect(pending).to.include({ month: 1, day: 1, year: 2012 });
                        cy.request({
                            method: 'DELETE',
                            url: `${familyDates}/${pending.id}`,
                            headers: { 'X-CSRF-Token': csrf },
                        });
                        leaveDemoDatePending('F-00001:house-blessing');
                    });
                });
                cy.request(path).its('body.dates').then((dates) => {
                    sample = dates.find((date) => date.typeId === baptism.id);
                    expect(sample).to.include({ month: 2, day: 29, year: 2004 });
                    datePath = `${path}/${sample.id}`;
                    editSample({ month: 3, day: 1, year: 2004, note: 'Corrected from church register' });
                });
            });
            cy.request('/api/deposits/dashboard?all=1').then(({ body }) => {
                const deposit = body.at(-1);
                cy.request('POST', `/api/deposits/${deposit.Id}`, {
                    depositType: deposit.Type,
                    depositComment: 'Sunday offering (count verified)',
                    depositDate: deposit.Date,
                    depositClosed: deposit.Closed,
                }).its('body.Comment').should('eq', 'Sunday offering (count verified)');
            });
            cy.request('POST', '/admin/api/system/config/bMemberSignIn', { value: '0' });
            cy.request({
                method: 'POST',
                url: '/admin/api/demo/load',
                body: { force: true },
                timeout: 300000,
            }).its('body').should(({ success, givingFailed, imported }) => {
                expect(success).to.eq(true);
                expect(givingFailed).to.eq(false);
                expect(imported.occurrences, 'new volunteer shifts').to.eq(0);
                expect(imported.assignments, 'new volunteer assignments').to.eq(0);
                expect(imported.families).to.eq(0);
                expect(imported.people).to.eq(0);
                expect(imported.pledges).to.eq(0);
                expect(imported.deposits).to.eq(0);
                expect(imported.payments).to.eq(0);
                expect(imported.users, 'new demo user accounts').to.eq(0);
                expect(imported.important_dates, 'only the pending demo date').to.eq(1);
            });
            cy.request('/admin/api/system/config/bMemberSignIn').its('body.value').should('eq', '0');
            cy.request('/portal/login').its('body').should('not.contain', 'portalDemoSignInForm');
            cy.request('/admin/api/important-date-types').its('body.types').then((types) => {
                expect(types.find((type) => type.id === baptism.id)).to.include({
                    active: false, showOnCalendar: false, usage: baptism.usage,
                });
                expect(types.find((type) => type.id === dedication.id)).to.include({ allowMultiple: true, usage: dedication.usage });
                changeType(baptism, { active: baptism.active, showOnCalendar: baptism.showOnCalendar });
                changeType(dedication, { allowMultiple: dedication.allowMultiple });
            });
            cy.then(() => {
                cy.request(familyDates).its('body.dates').then((dates) => {
                    expect(dates.find((date) => date.typeId === houseBlessing.id)).to.include({ month: 1, day: 1, year: 2012 });
                });
                const ownerPath = datePath.slice(0, datePath.lastIndexOf('/'));
                cy.request(ownerPath).its('body.dates').then((dates) => {
                    expect(dates.find((date) => date.id === sample.id && date.typeId === baptism.id)).to.include({
                        month: 3, day: 1, year: 2004, note: 'Corrected from church register',
                    });
                });
                editSample({ month: sample.month, day: sample.day, year: sample.year, note: sample.note });
            });
            cy.visit('/admin/system/users');
            accountRow('laura.lee').find('td:nth-child(6)').should('contain.text', 'Locked');

            cy.request('/api/ministries/ministries').then(({ body }) => {
                const names = body.ministries.map((m) => m.name);
                expect(names.filter((n) => n === 'Worship')).to.have.length(1);
            });
            cy.request('/admin/api/member-portal/calendars').then(({ body }) => {
                const names = body.calendars.map((c) => c.name);
                expect(names.filter((n) => n === 'Church Events')).to.have.length(1);
            });
            cy.request('/api/fundraisers').then(({ body }) => {
                expect(body.fundraisers.filter((fundraiser) => fundraiser.title === 'Christmas Bazaar'))
                    .to.have.length(1);
            });

            // Member sign-in can only be turned on while email works.
            const setConfig = (name, value) => cy.request('POST', `/admin/api/system/config/${name}`, { value });
            setConfig('sSMTPHost', 'localhost');
            setConfig('bEnabledEmail', '1');
            setConfig('bMemberSignIn', '1');
            setConfig('bEnabledEmail', '0');
            setConfig('sSMTPHost', '');

            cy.clearCookies();
            signInAsDemoMember('demo.volunteer.email');
            cy.visit('/portal/volunteer/schedule');
            cy.get('#assignments-content').should('contain.text', 'Welcome Desk');
        });
    });

    describe('Disable Google Analytics Plugin', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        it('should disable the Google Analytics plugin from plugin management', () => {
            cy.request({
                method: 'POST',
                url: '/plugins/api/plugins/google-analytics/disable',
                timeout: 30000
            }).its('status').should('be.oneOf', [200, 204]);

            cy.visit('/plugins/management');
            cy.get('.card[data-plugin-id="google-analytics"]', { timeout: 10000 })
                .find('.badge')
                .should('contain', 'Disabled');
        });
    });
});
