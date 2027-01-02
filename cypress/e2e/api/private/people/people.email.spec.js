/// <reference types="cypress" />
import { createPersonInEditor, savePersonEditor } from "../../../../support/person-editor";
import { absoluteUrl } from "../../../../support/urls";
import { expireEmailClaims } from "../../../../support/email-queue-fixtures";

// people.email-log.spec.js
{
describe("people.email-log", () => {
/**
 * The email log table (#10601): GET /api/email/log without personId or familyId pages the
 * whole log for an administrator and only the caller's own mail for a sender without admin
 * rights, filtered by status, type, sender and text, with a link to each recipient's record.
 */

const ADMIN_ID = 1;
const SENDER_ID = 3;
const TURNER_FAMILY_ID = 23;
const tag = `crm-10601-${Date.now()}`;

const CHAOS_OFF = {
    Sender: { ErrorCode: 451, Probability: 0 },
    Recipient: { ErrorCode: 451, Probability: 0 },
    Authentication: { ErrorCode: 535, Probability: 0 },
};

const setChaos = (triggers = {}) =>
    cy
        .request({ method: "PUT", url: `${Cypress.mailpitUrl()}/api/v1/chaos`, body: { ...CHAOS_OFF, ...triggers } })
        .its("status")
        .should("eq", 200);

const callers = {
    admin: (method, url, body, status) => cy.makePrivateAdminAPICall(method, url, body, status),
    sender: (method, url, body, status) => cy.makePrivateUserAPICall(method, url, body, status),
};

const queue = (as, recipients, subject) =>
    callers[as]("POST", "/api/email/send", { ...recipients, subject, body: "Email log table" }, 200).its("body.batch");

const queueAndSend = (as, recipients, subject) =>
    queue(as, recipients, subject).then((batch) => callers[as]("POST", `/api/email/batches/${batch}/send`, null, 200));

const log = (params, { as = "admin", status = 200 } = {}) =>
    callers[as]("GET", `/api/email/log?${new URLSearchParams(params)}`, null, status);

const subjects = (resp) => resp.body.rows.map((r) => r.subject).sort();

before(() => {
    setChaos();
    queue("admin", { personIds: [2] }, `${tag} admin queued`);
    queueAndSend("admin", { familyIds: [TURNER_FAMILY_ID] }, `${tag} admin family`);
    queue("sender", { personIds: [2] }, `${tag} sender queued`);
    setChaos({ Recipient: { ErrorCode: 550, Probability: 100 } });
    queueAndSend("admin", { personIds: [2] }, `${tag} admin failed`);
    queueAndSend("sender", { personIds: [2] }, `${tag} sender failed`);
    setChaos();
});

after(() => {
    setChaos();
    cy.makePrivateAdminAPICall("DELETE", "/admin/api/email/queue", null, 200);
});

describe("GET /api/email/log for the email log table", () => {
    it("pages the whole log newest first for an administrator", () => {
        log({ limit: 2 }).then((first) => {
            expect(first.body).to.include({ page: 1, limit: 2 });
            expect(first.body.rows).to.have.length(2);
            expect(first.body.pages).to.eq(Math.ceil(first.body.total / 2));
            log({ limit: 2, page: 2 }).then((second) => {
                expect(second.body).to.include({ page: 2, total: first.body.total });
                const firstIds = first.body.rows.map((r) => r.id);
                for (const r of second.body.rows) expect(firstIds).to.not.include(r.id);
                const dates = [...first.body.rows, ...second.body.rows].map((r) => r.dateSent);
                expect([...dates].sort().reverse()).to.deep.equal(dates);
            });
        });
    });

    it("filters by each status", () => {
        const ours = {
            queued: [`${tag} admin queued`, `${tag} sender queued`],
            sending: [],
            sent: [`${tag} admin family`],
            failed: [`${tag} admin failed`, `${tag} sender failed`],
            skipped: [],
        };
        cy.wrap(Object.keys(ours)).each((status) => {
            log({ status, limit: 100 }).then((resp) => {
                for (const r of resp.body.rows) expect(r.status).to.eq(status);
            });
            log({ status, q: tag, limit: 100 }).then((resp) => expect(subjects(resp)).to.deep.equal(ours[status]));
        });
        log({ status: "bogus" }, { status: 400 });
    });

    it("filters by type", () => {
        log({ kind: "composer", q: tag, limit: 100 }).its("body.total").should("eq", 5);
        log({ kind: "birthday", q: tag }).its("body.total").should("eq", 0);
        log({ kind: "birthday", limit: 100 }).then((resp) => {
            expect(resp.body.total).to.be.at.least(1);
            for (const r of resp.body.rows) expect(r.kind).to.eq("birthday");
        });
        log({ kind: "x".repeat(51) }, { status: 400 });
    });

    it("filters by who sent it, or by mail ChurchCRM sent on its own", () => {
        log({ sentBy: SENDER_ID, q: tag, limit: 100 }).then((resp) => {
            expect(subjects(resp)).to.deep.equal([`${tag} sender failed`, `${tag} sender queued`]);
        });
        log({ sentBy: ADMIN_ID, q: tag, limit: 100 }).then((resp) => {
            expect(subjects(resp)).to.deep.equal([`${tag} admin failed`, `${tag} admin family`, `${tag} admin queued`]);
        });
        log({ sentBy: "automatic", limit: 100 }).then((resp) => {
            expect(resp.body.total).to.be.at.least(1);
            for (const r of resp.body.rows) expect(r.sentByUserId).to.be.null;
        });
        log({ sentBy: "someone" }, { status: 400 });
    });

    it("finds every word in the subject, the address or the recipient's name", () => {
        log({ q: `${tag} Turner` }).then((resp) => expect(subjects(resp)).to.deep.equal([`${tag} admin family`]));
        log({ q: `michael.turner@example.com ${tag}` }).then((resp) => expect(subjects(resp)).to.deep.equal([`${tag} admin family`]));
        log({ q: `Mathew ${tag} failed` }).then((resp) => {
            expect(subjects(resp)).to.deep.equal([`${tag} admin failed`, `${tag} sender failed`]);
        });
        log({ q: `${tag} %` }).its("body.total").should("eq", 0);
        log({ q: "x".repeat(101) }, { status: 400 });
    });

    it("links each row to the person or family it went to and keeps the server error", () => {
        log({ q: tag, limit: 100 }).then((resp) => {
            const family = resp.body.rows.find((r) => r.subject === `${tag} admin family`);
            expect(family).to.include({ familyId: TURNER_FAMILY_ID, personId: null, recipientName: "Turner" });
            expect(family.recipientUrl).to.match(new RegExp(`/people/family/${TURNER_FAMILY_ID}$`));

            const failed = resp.body.rows.find((r) => r.subject === `${tag} admin failed`);
            expect(failed).to.include({ personId: 2, recipientName: "Mathew Campbell", status: "failed" });
            expect(failed.recipientUrl).to.match(/\/people\/view\/2$/);
            expect(failed.error).to.be.a("string").and.not.be.empty;
        });
    });
});

describe("GET /api/email/log for a sender without admin rights", () => {
    it("lists only the mail they queued, under every filter and search", () => {
        log({ limit: 100 }, { as: "sender" }).then((resp) => {
            expect(resp.body.total).to.be.at.least(2);
            for (const r of resp.body.rows) expect(r.sentByUserId).to.eq(SENDER_ID);
        });
        log({ q: tag, limit: 100 }, { as: "sender" }).then((resp) => {
            expect(subjects(resp)).to.deep.equal([`${tag} sender failed`, `${tag} sender queued`]);
        });
        log({ q: `${tag} admin` }, { as: "sender" }).its("body.total").should("eq", 0);
        log({ status: "failed", q: tag }, { as: "sender" }).then((resp) => {
            expect(subjects(resp)).to.deep.equal([`${tag} sender failed`]);
        });
        log({ sentBy: SENDER_ID, q: tag }, { as: "sender" }).its("body.total").should("eq", 2);
    });

    it("sees a failed message's status but not the mail server's error", () => {
        log({ status: "failed", q: tag }, { as: "sender" }).then((resp) => {
            const failed = resp.body.rows.find((r) => r.subject === `${tag} sender failed`);
            expect(failed).to.include({ status: "failed", error: null });

            callers.sender("GET", `/api/email/log/${failed.id}`, null, 200).its("body.error").should("eq", null);
            callers.admin("GET", `/api/email/log/${failed.id}`, null, 200).its("body.error").should("be.a", "string").and("not.be.empty");
        });
    });

    it("is refused another sender's mail and mail ChurchCRM sent on its own", () => {
        log({ sentBy: ADMIN_ID }, { as: "sender", status: 403 });
        log({ sentBy: "automatic" }, { as: "sender", status: 403 });
    });

    it("needs the Email permission", () => {
        cy.makePrivateNoPermAPICall("GET", "/api/email/log", null, 403);
    });
});

describe("GET /api/email/log/{id} for one email", () => {
    const idOf = (subject) => log({ q: tag, limit: 100 }).then((resp) => resp.body.rows.find((r) => r.subject === subject).id);
    const automaticId = () => log({ sentBy: "automatic", limit: 1 }).then((resp) => resp.body.rows[0].id);

    it("lets an administrator open any email", () => {
        idOf(`${tag} sender queued`).then((id) => callers.admin("GET", `/api/email/log/${id}`, null, 200));
        idOf(`${tag} admin queued`).then((id) => callers.admin("GET", `/api/email/log/${id}`, null, 200));
        automaticId().then((id) => callers.admin("GET", `/api/email/log/${id}`, null, 200));
    });

    it("lets a user with the Email permission open the mail they queued", () => {
        idOf(`${tag} sender queued`).then((id) => {
            callers.sender("GET", `/api/email/log/${id}`, null, 200).its("body.sentByUserId").should("eq", SENDER_ID);
        });
    });

    it("refuses a user with the Email permission mail an administrator queued or ChurchCRM sent on its own", () => {
        idOf(`${tag} admin queued`).then((id) => callers.sender("GET", `/api/email/log/${id}`, null, 403));
        automaticId().then((id) => callers.sender("GET", `/api/email/log/${id}`, null, 403));
    });

    it("refuses a user without the Email permission, even for mail about a person they may view", () => {
        idOf(`${tag} sender queued`).then((id) => {
            cy.makePrivateFinanceOnlyAPICall("GET", `/api/email/log/${id}`, null, 403);
            cy.makePrivateNoPermAPICall("GET", `/api/email/log/${id}`, null, 403);
        });
    });
});
});
}

// people.email-queue.spec.js
{
describe("people.email-queue", () => {
/**
 * Queued composer email (#10356): POST /api/email/send only queues; the batch is sent by
 * POST /api/email/batches/{batch}/send (the composer) and by the timer jobs, and an
 * administrator can delete what is still queued (DELETE /admin/api/email/queue).
 *
 * Failures come from Mailpit's chaos triggers (docker-compose sets MP_ENABLE_CHAOS), so the
 * stack's mail server must be recreated after that change.
 */

const CHAOS_OFF = {
    Sender: { ErrorCode: 451, Probability: 0 },
    Recipient: { ErrorCode: 451, Probability: 0 },
    Authentication: { ErrorCode: 535, Probability: 0 },
};

const setChaos = (triggers = {}) =>
    cy
        .then(() => cy.request({ method: "PUT", url: `${Cypress.mailpitUrl()}/api/v1/chaos`, body: { ...CHAOS_OFF, ...triggers } }))
        .its("status")
        .should("eq", 200);

const mailpitMessages = (tag) =>
    cy
        .request(`${Cypress.mailpitUrl()}/api/v1/search?query=${encodeURIComponent(`subject:${tag}`)}&limit=500`)
        .then((resp) => resp.body.messages);

const queue = (personIds, subject, keyName = "admin.api.key") =>
    cy
        .readEnv(keyName)
        .then((key) => cy.makePrivateAPICall(key, "POST", "/api/email/send", { personIds, subject, body: "Queued message" }))
        .then((resp) => {
            expect(resp.body.batch).to.match(/^[0-9a-f]{32}$/);
            return resp.body;
        });

const batchUrl = (batch) => `/api/email/batches/${batch}`;

const historyRows = (subject) =>
    cy
        .makePrivateAdminAPICall("GET", "/api/email/log?limit=100")
        .then((resp) => resp.body.rows.filter((r) => r.subject === subject));

/** Lifts the page-load rate limit, then runs the timer jobs the way the page footer does. */
const runTimerJobs = () => {
    cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/sLastTimerJobsRunDateTime", { value: "" });
    return cy.makePrivateAdminAPICall("POST", "/api/background/timerjobs", {}).its("body.ran").should("eq", true);
};

/** Several requests at once, outside Cypress's one-at-a-time command queue. */
const concurrently = (requests) =>
    cy.then({ timeout: 60000 }, () =>
        Promise.all(
            requests.map(({ method, path, body }) =>
                fetch(absoluteUrl(path), {
                    method,
                    credentials: "omit",
                    headers: { "x-api-key": Cypress.testEnv("admin.api.key"), "content-type": "application/json" },
                    body: body === undefined ? undefined : JSON.stringify(body),
                }).then((r) => r.status),
            ),
        ),
    );

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
    setChaos();
});

after(() => {
    setChaos();
});

describe("Composer email is queued, then sent outside the request", () => {
    it("recovers expired claims according to their remaining attempts", () => {
        const subject = `crm-15013-recovery-${Date.now()}`;
        queue([2], `${subject}-retry`).then((retry) => {
            expireEmailClaims(retry.batch, 1);
            queue([3], `${subject}-failed`).then((failed) => {
                expireEmailClaims(failed.batch, 3);
                queue([4], `${subject}-trigger`).then((trigger) => {
                    cy.makePrivateAdminAPICall("POST", `${batchUrl(trigger.batch)}/send`);
                    cy.makePrivateAdminAPICall("GET", batchUrl(retry.batch)).its("body").should("include", { queued: 1, sending: 0 });
                    cy.makePrivateAdminAPICall("GET", batchUrl(failed.batch)).its("body").should("include", { failed: 1, sending: 0 });
                    cy.makePrivateAdminAPICall("POST", `${batchUrl(retry.batch)}/send`);
                });
            });
        });
    });

    it("queues one row per recipient and sends nothing inside the request", () => {
        const subject = `crm-10356-queued-${Date.now()}`;
        queue([2, 3], subject).then((sent) => {
            expect(sent.counts).to.deep.equal({ queued: 2, sent: 0, skipped: 0, failed: 0 });
            cy.makePrivateAdminAPICall("GET", batchUrl(sent.batch)).then((resp) => {
                expect(resp.body).to.include({ total: 2, queued: 2, due: 2, sent: 0, done: false });
            });
            historyRows(subject).then((rows) => {
                expect(rows).to.have.length(2);
                for (const row of rows) {
                    expect(row).to.include({ status: "queued", statusLabel: "Queued", attempts: 0, kind: "composer" });
                }
            });
            mailpitMessages(subject).should("have.length", 0);
            cy.makePrivateAdminAPICall("POST", `${batchUrl(sent.batch)}/send`);
        });
    });

    it("the timer job sends what is queued and the history moves to sent", () => {
        const subject = `crm-10356-timer-${Date.now()}`;
        queue([2, 3], subject).then((sent) => {
            runTimerJobs();
            cy.makePrivateAdminAPICall("GET", batchUrl(sent.batch)).then((resp) => {
                expect(resp.body).to.include({ total: 2, sent: 2, queued: 0, done: true });
            });
        });
        historyRows(subject).then((rows) => {
            expect(rows.map((r) => [r.status, r.attempts])).to.deep.equal([
                ["sent", 1],
                ["sent", 1],
            ]);
        });
        mailpitMessages(subject).then((messages) => {
            expect(messages.map((m) => m.To[0].Address).sort()).to.deep.equal([
                "mathew.campbell@example.com",
                "tony.wade@example.com",
            ]);
        });
    });

    it("sends each message once when the composer and the timer job drain at the same time", () => {
        const subject = `crm-10356-race-${Date.now()}`;
        const personIds = Array.from({ length: 42 }, (_, i) => i + 2).filter((id) => id !== 19 && id !== 35);
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/sLastTimerJobsRunDateTime", { value: "" });
        queue(personIds, subject).then((sent) => {
            const total = sent.counts.queued;
            expect(total).to.be.greaterThan(20);
            concurrently([
                { method: "POST", path: `${batchUrl(sent.batch)}/send` },
                { method: "POST", path: `${batchUrl(sent.batch)}/send` },
                { method: "POST", path: "/api/background/timerjobs", body: {} },
            ]).should("deep.equal", [200, 200, 200]);

            cy.makePrivateAdminAPICall("GET", batchUrl(sent.batch)).then((resp) => {
                expect(resp.body).to.include({ total, sent: total, failed: 0, done: true });
            });
            historyRows(subject).then((rows) => {
                expect(rows).to.have.length(total);
                expect(rows.every((r) => r.status === "sent" && r.attempts === 1)).to.eq(true);
            });
            mailpitMessages(subject).then((messages) => {
                const addresses = messages.map((m) => m.To[0].Address);
                expect(addresses).to.have.length(total);
                expect(new Set(addresses).size).to.eq(total);
            });
        });
    });
});

describe("Failed sends", () => {
    afterEach(() => {
        setChaos();
    });

    it("puts a message back in the queue when the server answers 4xx, and does not retry it at once", () => {
        const subject = `crm-10356-retry-${Date.now()}`;
        setChaos({ Sender: { ErrorCode: 451, Probability: 100 } });
        queue([2], subject).then((sent) => {
            cy.makePrivateAdminAPICall("POST", `${batchUrl(sent.batch)}/send`).then((resp) => {
                expect(resp.body).to.include({ queued: 1, due: 0, sent: 0, failed: 0, done: false });
                expect(resp.body.nextAttempt).to.be.a("string");
            });
            cy.makePrivateAdminAPICall("POST", `${batchUrl(sent.batch)}/send`);
        });
        historyRows(subject).then(([row]) => {
            expect(row).to.include({ status: "queued", attempts: 1 });
            expect(row.error).to.include("451");
        });
    });

    it("fails a message at once when the server refuses the recipient", () => {
        const subject = `crm-10356-refused-${Date.now()}`;
        setChaos({ Recipient: { ErrorCode: 550, Probability: 100 } });
        queue([3], subject).then((sent) => {
            cy.makePrivateAdminAPICall("POST", `${batchUrl(sent.batch)}/send`).then((resp) => {
                expect(resp.body).to.include({ failed: 1, queued: 0, sent: 0, done: true });
                expect(resp.body.failures[0].address).to.eq("tony.wade@example.com");
                expect(resp.body.failures[0].error).to.include("recipients failed");
            });
        });
        historyRows(subject).then(([row]) => {
            expect(row).to.include({ status: "failed", statusLabel: "Failed", attempts: 1 });
        });
        mailpitMessages(subject).should("have.length", 0);
    });
});

describe("Delete Queue", () => {
    afterEach(() => {
        setChaos();
    });

    it("lets an administrator delete queued messages and nothing else", () => {
        const subject = `crm-10356-delete-${Date.now()}`;
        queue([2], `${subject}-sent`).then((sent) =>
            cy.makePrivateAdminAPICall("POST", `${batchUrl(sent.batch)}/send`).its("body.sent").should("eq", 1),
        );
        setChaos({ Recipient: { ErrorCode: 550, Probability: 100 } });
        queue([3], `${subject}-failed`).then((sent) =>
            cy.makePrivateAdminAPICall("POST", `${batchUrl(sent.batch)}/send`).its("body.failed").should("eq", 1),
        );
        setChaos();

        queue([2, 3], `${subject}-queued`).then((queued) => {
            cy.makePrivateUserAPICall("DELETE", "/admin/api/email/queue", null, 403);
            historyRows(`${subject}-queued`).should("have.length", 2);

            cy.makePrivateAdminAPICall("GET", "/api/email/log?status=queued&limit=1").then((before) => {
                cy.makePrivateAdminAPICall("DELETE", "/admin/api/email/queue")
                    .its("body.deleted")
                    .should("eq", before.body.total);
            });
            cy.makePrivateAdminAPICall("GET", "/api/email/log?status=queued&limit=1").its("body.total").should("eq", 0);

            // The composer's next step learns the batch is gone.
            cy.makePrivateAdminAPICall("GET", batchUrl(queued.batch), null, 404);
            cy.makePrivateAdminAPICall("POST", `${batchUrl(queued.batch)}/send`, null, 404)
                .its("body.message")
                .should("include", "deleted the queue");
        });

        historyRows(`${subject}-queued`).should("have.length", 0);
        historyRows(`${subject}-sent`).then(([row]) => expect(row.status).to.eq("sent"));
        historyRows(`${subject}-failed`).then(([row]) => expect(row.status).to.eq("failed"));
        mailpitMessages(`${subject}-queued`).should("have.length", 0);
    });

    it("answers 401 without credentials", () => {
        cy.request({ method: "DELETE", url: "/admin/api/email/queue", failOnStatusCode: false })
            .its("status")
            .should("eq", 401);
    });
});

describe("Batch access", () => {
    it("lets the sender and administrators follow a batch, and nobody else", () => {
        queue([2], `crm-10356-owner-${Date.now()}`, "user.api.key").then((sent) => {
            cy.makePrivateEditRecordsAPICall("GET", batchUrl(sent.batch), null, 403);
            cy.makePrivateEditRecordsAPICall("POST", `${batchUrl(sent.batch)}/send`, null, 403);
            cy.makePrivateAdminAPICall("GET", batchUrl(sent.batch)).its("body.total").should("eq", 1);
            cy.makePrivateUserAPICall("POST", `${batchUrl(sent.batch)}/send`).its("body.sent").should("eq", 1);
        });
    });

    it("answers 404 for an unknown batch, 403 without the Email permission and 401 without credentials", () => {
        const unknown = "0".repeat(32);
        cy.makePrivateAdminAPICall("GET", batchUrl(unknown), null, 404);
        cy.makePrivateAdminAPICall("POST", `${batchUrl(unknown)}/send`, null, 404);
        cy.makePrivateFinanceOnlyAPICall("GET", batchUrl(unknown), null, 403);
        cy.request({ url: batchUrl(unknown), failOnStatusCode: false }).its("status").should("eq", 401);
    });
});

describe("A queued message is checked again when it is sent (#12774)", () => {
    const tag = `crm-12774-${Date.now()}`;
    const people = [];
    const families = [];
    let savedSelfReg;

    /** A person of our own with an address, so a change to them touches no other spec. */
    const person = (name) =>
        createPersonInEditor({ FirstName: name, LastName: tag, Gender: 1, Classification: 1, Email: `${name.toLowerCase()}.${tag}@example.org` }).then(
            (id) => {
                people.push(id);
                return id;
            },
        );

    /** Queues a message to a new person, makes `change` to them, then sends the batch. */
    const queueChangeSend = (name, change) => {
        const subject = `${tag}-${name}`;
        return person(name)
            .then((id) =>
                queue([id], subject).then((sent) => {
                    change(id);
                    return cy.makePrivateAdminAPICall("POST", `${batchUrl(sent.batch)}/send`);
                }),
            )
            .then((resp) => ({ subject, progress: resp.body }));
    };

    const expectSkipped = (name, change, reason) =>
        queueChangeSend(name, change).then(({ subject, progress }) => {
            expect(progress).to.include({ total: 1, skipped: 1, sent: 0, queued: 0, done: true });
            historyRows(subject).then((rows) => {
                expect(rows.map((r) => [r.status, r.error])).to.deep.equal([["skipped", reason]]);
            });
            mailpitMessages(subject).should("have.length", 0);
        });

    after(() => {
        cy.cleanupPeople(people);
        cy.cleanupFamilies(families);
        cy.restoreSystemConfig("bEnableSelfRegistration", savedSelfReg);
    });

    it("skips a person marked Do Not Email after the message was queued", () => {
        cy.getSystemConfig("iDoNotEmailPropertyId").then((propertyId) => {
            expectSkipped("Dne", (id) => cy.makePrivateAdminAPICall("POST", `/api/people/properties/person/${id}/${propertyId}`, {}), "do-not-email");
        });
    });

    it("skips a person recorded deceased after the message was queued", () => {
        expectSkipped("Gone", (id) => savePersonEditor(id, { IsDeceased: true }).its("status").should("eq", 302), "deceased");
    });

    it("skips a person deactivated after the message was queued", () => {
        expectSkipped("Away", (id) => cy.makePrivateAdminAPICall("POST", `/api/person/${id}/activate/false`, null, 200), "inactive");
    });

    it("sends to the address the person has now, not the one it was queued with", () => {
        const newAddress = `corrected.${tag}@example.org`;
        queueChangeSend("Moved", (id) => savePersonEditor(id, { Email: newAddress }).its("status").should("eq", 302)).then(({ subject, progress }) => {
            expect(progress).to.include({ total: 1, sent: 1, skipped: 0, done: true });
            historyRows(subject).then((rows) => {
                expect(rows.map((r) => [r.status, r.address])).to.deep.equal([["sent", newAddress]]);
            });
            mailpitMessages(subject).then((messages) => {
                expect(messages.map((m) => m.To[0].Address)).to.deep.equal([newAddress]);
            });
        });
    });

    it("skips a family deactivated after the message was queued", () => {
        const subject = `${tag}-Family`;
        cy.getSystemConfig("bEnableSelfRegistration").then((value) => {
            savedSelfReg = value;
        });
        cy.makePrivateAdminAPICall("POST", "admin/api/system/config/bEnableSelfRegistration", { value: "1" });
        cy.request({
            method: "POST",
            url: "/api/public/register/family",
            body: {
                Name: `Queue${tag}`,
                Address1: "1 Test St",
                City: "Testville",
                State: "TS",
                Country: "US",
                Zip: "00000",
                people: [{ firstName: "Head", lastName: `Queue${tag}`, gender: 1, role: 1, email: `head.${tag}@example.org` }],
            },
        })
            .its("body.Id")
            .then((familyId) => {
                families.push(familyId);
                cy.readEnv("admin.api.key")
                    .then((key) => cy.makePrivateAPICall(key, "POST", "/api/email/send", { familyIds: [familyId], subject, body: "Queued message" }))
                    .then((resp) => {
                        expect(resp.body.counts).to.include({ queued: 1 });
                        cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/activate/false`, null, 200);
                        return cy.makePrivateAdminAPICall("POST", `${batchUrl(resp.body.batch)}/send`);
                    })
                    .then((resp) => {
                        expect(resp.body).to.include({ total: 1, skipped: 1, sent: 0, queued: 0, done: true });
                    });
            });
        historyRows(subject).then((rows) => {
            expect(rows.map((r) => [r.status, r.error])).to.deep.equal([["skipped", "inactive"]]);
        });
        mailpitMessages(subject).should("have.length", 0);
    });
});
});
}

// people.email-send.spec.js
{
/**
 * POST /api/email/send — server-side composer send (#9876).
 *
 * Contract: recipients are person / family ids, never addresses. The server
 * resolves each id, skips the deceased, do-not-email, address-less and
 * duplicate addresses (reporting each by name and reason), and queues one
 * message per remaining recipient (#10356); the queue is covered by
 * people.email-queue.spec.js.
 *
 * Delivery is verified against the Mailpit sink the test stack ships with.
 *
 * Seed fixtures used (cypress/data/seed.sql):
 *   person 2   Mathew Campbell  mathew.campbell@example.com
 *   person 3   Tony Campbell    tony.wade@example.com
 *   person 35  Shane Stewart    tony.wade@example.com   (same address as 3)
 *   person 19  Laurie Ray       deceased 2019-04-12
 *   person 105 Mary Smith       no email of her own
 *   family 1   Campbell         head of household is person 2
 *   family 2   Hart             head Constance and spouse Marion both have an email
 */
const clearMailpit = () =>
    cy.request({ method: "DELETE", url: `${Cypress.mailpitUrl()}/api/v1/messages`, failOnStatusCode: false });

/** Returns the Mailpit messages whose subject contains `tag`. */
const mailpitMessages = (tag) =>
    cy
        .request({ method: "GET", url: `${Cypress.mailpitUrl()}/api/v1/messages?limit=100` })
        .then((resp) => resp.body.messages.filter((m) => m.Subject.includes(tag)));

const send = (body, expectedStatus = 200) => cy.makePrivateAdminAPICall("POST", "/api/email/send", body, expectedStatus);

describe("API POST /api/email/send", () => {
    describe("resolution and delivery", () => {
        const tag = `crm-9876-${Date.now()}`;

        before(() => {
            clearMailpit();
        });

        it("queues one message per resolvable recipient and reports every skipped one by name", () => {
            cy.sendComposerEmailNow({
                personIds: [2, 105, 19, 3, 35, 2],
                familyIds: [1],
                subject: `Hello <b>there</b> ${tag}`,
                body: "Line one\nLine two <script>alert(1)</script>",
            }).then((result) => {
                expect(result.counts).to.deep.equal({ queued: 2, sent: 0, skipped: 4, failed: 0 });
                expect(result.batch).to.match(/^[0-9a-f]{32}$/);
                expect(result.sent).to.deep.equal([]);
                expect(result.failed).to.deep.equal([]);
                expect(result.progress).to.include({ total: 2, sent: 2, failed: 0, done: true });

                expect(result.queued.map((r) => r.personId)).to.deep.equal([2, 3]);
                expect(result.queued[0]).to.include({ name: "Mathew Campbell", email: "mathew.campbell@example.com" });

                const skipped = Object.fromEntries(
                    result.skipped.map((r) => [r.personId ?? `family-${r.familyId}`, r]),
                );
                expect(skipped[105]).to.include({ name: "Mary Smith", reason: "no-email" });
                expect(skipped[19]).to.include({ name: "Laurie Ray", reason: "deceased" });
                expect(skipped[35]).to.include({ name: "Shane Stewart", reason: "duplicate-address" });
                expect(skipped["family-1"]).to.include({ name: "Campbell Family", reason: "duplicate-address" });
            });
        });

        it("delivers a separate, personalised copy to each recipient with tags stripped", () => {
            mailpitMessages(tag).then((messages) => {
                expect(messages).to.have.length(2);
                for (const m of messages) {
                    expect(m.To).to.have.length(1);
                    expect(m.Subject).to.equal(`Hello there ${tag}`);
                }
                const to = messages.map((m) => m.To[0].Address).sort();
                expect(to).to.deep.equal(["mathew.campbell@example.com", "tony.wade@example.com"]);

                const mathew = messages.find((m) => m.To[0].Address === "mathew.campbell@example.com");
                expect(mathew.To[0].Name).to.equal("Mathew Campbell");
                cy.request(`${Cypress.mailpitUrl()}/api/v1/message/${mathew.ID}`).then((full) => {
                    // The author writes greeting and closing: nothing is generated around the body
                    // except the church header, and there is no marketing footer.
                    expect(full.body.HTML).to.not.include("Dear ");
                    expect(full.body.HTML).to.not.include("Sincerely");
                    expect(full.body.HTML).to.not.include("You received this email");
                    expect(full.body.HTML).to.include("Line one<br");
                    expect(full.body.HTML).to.not.include("<script");
                    // Footer = the Church Information display preview: name, address, phone, email.
                    // Read the live values: other specs in the same run change the church name.
                    cy.makePrivateAdminAPICall("GET", "/admin/api/system/config/sChurchName").then((name) => {
                        expect(full.body.HTML).to.include(`<strong>${name.body.value}</strong>`);
                    });
                    cy.makePrivateAdminAPICall("GET", "/admin/api/system/config/sChurchEmail").then((email) => {
                        expect(full.body.HTML).to.include(`mailto:${email.body.value}`);
                    });
                });
            });
        });
    });

    describe("family recipients", () => {
        const tag = `crm-msi11-${Date.now()}`;
        const registered = [];
        let savedSelfReg;
        let spouseFamilyId;
        let noAdultFamilyId;

        const register = (name, people) =>
            cy
                .request({
                    method: "POST",
                    url: "/api/public/register/family",
                    body: { Name: name, Address1: "1 Test St", City: "Testville", State: "TS", Country: "US", Zip: "00000", people },
                })
                .then((resp) => {
                    registered.push(resp.body.Id);
                    return resp.body.Id;
                });

        before(() => {
            clearMailpit();
            cy.getSystemConfig("bEnableSelfRegistration").then((value) => {
                savedSelfReg = value;
            });
            cy.makePrivateAdminAPICall("POST", "admin/api/system/config/bEnableSelfRegistration", { value: "1" });
            register("SpouseMail", [
                { firstName: "Hank", lastName: "SpouseMail", gender: 1, role: 1, email: "" },
                { firstName: "Sara", lastName: "SpouseMail", gender: 2, role: 2, email: `sara.${tag}@example.com` },
            ]).then((id) => {
                spouseFamilyId = id;
            });
            register("NoAdultMail", [
                { firstName: "Nora", lastName: "NoAdultMail", gender: 2, role: 1, email: "" },
                { firstName: "Kid", lastName: "NoAdultMail", gender: 1, role: 3, email: `kid.${tag}@example.com` },
            ]).then((id) => {
                noAdultFamilyId = id;
            });
        });

        after(() => {
            cy.cleanupFamilies(registered);
            cy.restoreSystemConfig("bEnableSelfRegistration", savedSelfReg);
        });

        it("mails the head of household, else the spouse, and says why when neither has an email", () => {
            cy.sendComposerEmailNow({ familyIds: [2, spouseFamilyId, noAdultFamilyId], subject: `Family ${tag}`, body: "Hello" }).then((result) => {
                expect(result.counts).to.deep.equal({ queued: 2, sent: 0, skipped: 1, failed: 0 });
                expect(result.progress).to.include({ total: 2, sent: 2, failed: 0, done: true });
                expect(result.queued.map((r) => [r.familyId, r.email])).to.deep.equal([
                    [2, "constance.hart@example.com"],
                    [spouseFamilyId, `sara.${tag}@example.com`],
                ]);
                expect(result.skipped[0]).to.include({
                    familyId: noAdultFamilyId,
                    name: "NoAdultMail Family",
                    reason: "no-adult-email",
                });
            });
            mailpitMessages(tag).then((messages) => {
                expect(messages.map((m) => m.To[0].Address).sort()).to.deep.equal(
                    ["constance.hart@example.com", `sara.${tag}@example.com`].sort(),
                );
            });
        });
    });

    describe("exclusions", () => {
        const tag = `crm-12773-${Date.now()}`;
        const people = [];
        const families = [];

        /** Creates a person in a family of their own (or in `familyId`), with an address of their own. */
        const person = (name, familyId = -1) =>
            createPersonInEditor({
                FirstName: name,
                LastName: tag,
                Gender: 1,
                Family: familyId,
                FamilyRole: 1,
                Classification: 1,
                Email: `${name.toLowerCase()}.${tag}@example.org`,
            }).then((id) => {
                people.push(id);
                return id;
            });

        /** The family a created person belongs to, tracked for cleanup. */
        const familyOf = (personId) =>
            cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`).then((resp) => {
                families.push(resp.body.FamId);
                return resp.body.FamId;
            });

        after(() => {
            cy.cleanupFamilies(families);
            cy.cleanupPeople(people);
        });

        it("skips a deactivated person and an active person in a deactivated family", () => {
            person("Away")
                .then((id) => familyOf(id).then(() => id))
                .then((id) => cy.makePrivateAdminAPICall("POST", `/api/person/${id}/activate/false`, null, 200).then(() => id))
                .then((id) =>
                    send({ personIds: [id], subject: `inactive person ${tag}`, body: "Hello" }).then((resp) => {
                        expect(resp.body.skipped[0]).to.include({ personId: id, reason: "inactive" });
                    }),
                );

            person("Head")
                .then((id) => familyOf(id))
                .then((familyId) => {
                    cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/activate/false`, null, 200);
                    // A new person saved into the inactive family stays active.
                    return person("Latecomer", familyId);
                })
                .then((id) =>
                    send({ personIds: [id], subject: `inactive family ${tag}`, body: "Hello" }).then((resp) => {
                        expect(resp.body.skipped[0]).to.include({ personId: id, reason: "inactive" });
                    }),
                );

            send({ personIds: [2], subject: `active person ${tag}`, body: "Hello" }).then((resp) => {
                expect(resp.body.counts).to.include({ queued: 1 });
            });
        });

        it("skips a family whose head of household is marked Do Not Email", () => {
            let householdId;
            let familyId;
            person("OptOut")
                .then((id) => {
                    householdId = id;
                    return familyOf(id);
                })
                .then((id) => {
                    familyId = id;
                    return cy.getSystemConfig("iDoNotEmailPropertyId");
                })
                .then((propertyId) => {
                    cy.makePrivateAdminAPICall("POST", `/api/people/properties/person/${householdId}/${propertyId}`, {});
                    send({ familyIds: [familyId], subject: `do not email ${tag}`, body: "Hello" }).then((resp) => {
                        expect(resp.body.skipped[0]).to.include({ familyId, reason: "do-not-email" });
                    });
                    cy.makePrivateAdminAPICall("DELETE", `/api/people/properties/person/${householdId}/${propertyId}`, null, [200, 404]);
                });

            send({ familyIds: [2], subject: `active family ${tag}`, body: "Hello" }).then((resp) => {
                expect(resp.body.counts).to.include({ queued: 1 });
            });
        });
    });

    describe("preview", () => {
        it("renders the message for the first resolvable recipient without sending it", () => {
            cy.makePrivateAdminAPICall("POST", "/api/email/preview", {
                personIds: [105, 2, 3],
                subject: "Preview <b>only</b>",
                body: "Hello Mathew,\n\nSee you Sunday.\n\nSincerely,\nThe Office",
            }).then((resp) => {
                expect(resp.body.recipient).to.deep.equal({ name: "Mathew Campbell", email: "mathew.campbell@example.com" });
                expect(resp.body.recipientCount).to.eq(2);
                expect(resp.body.html).to.include("Hello Mathew,<br");
                expect(resp.body.html).to.include("The Office");
                expect(resp.body.html).to.not.include("Dear ");
                expect(resp.body.html).to.not.include("You received this email");
            });
            cy.makePrivateAdminAPICall("POST", "/api/email/preview", { personIds: [105], subject: "s", body: "b" }, 400);
            cy.makePrivateAdminAPICall("POST", "/api/email/preview", { personIds: [2], subject: "", body: "b" }, 400);
        });
    });

    describe("validation", () => {
        it("refuses raw email addresses", () => {
            send({ recipients: ["someone@example.com"], subject: "s", body: "b" }, 400).then((resp) => {
                expect(resp.body.message).to.include("personIds and familyIds");
            });
        });

        it("refuses non-integer ids", () => {
            send({ personIds: [2, "abc"], subject: "s", body: "b" }, 400);
            send({ personIds: [0], subject: "s", body: "b" }, 400);
            send({ familyIds: "1", subject: "s", body: "b" }, 400);
        });

        it("requires at least one id, a subject and a body", () => {
            send({ personIds: [], familyIds: [], subject: "s", body: "b" }, 400);
            send({ personIds: [2], subject: "   ", body: "b" }, 400);
            send({ personIds: [2], subject: "s", body: "<b></b>" }, 400);
        });

        it("caps a request at 500 recipients", () => {
            const personIds = Array.from({ length: 501 }, (_, i) => i + 1);
            send({ personIds, subject: "s", body: "b" }, 400);
        });

        it("reports unknown ids as skipped rather than failing the request", () => {
            send({ personIds: [999999], subject: "s", body: "b" }).then((resp) => {
                expect(resp.body.counts).to.deep.equal({ queued: 0, sent: 0, skipped: 1, failed: 0 });
                expect(resp.body.batch).to.be.null;
                expect(resp.body.skipped[0]).to.include({ personId: 999999, reason: "not-found" });
            });
        });
    });

    describe("permissions", () => {
        it("returns 403 for a user without the Email permission", () => {
            cy.makePrivateFinanceOnlyAPICall("POST", "/api/email/send", { personIds: [2], subject: "s", body: "b" }, 403);
        });

        it("returns 401 without credentials", () => {
            cy.request({
                method: "POST",
                url: "/api/email/send",
                body: { personIds: [2], subject: "s", body: "b" },
                failOnStatusCode: false,
            })
                .its("status")
                .should("eq", 401);
        });
    });
});

describe("API recipient lists carry person ids for the composer", () => {
    const expectRecipients = (body) => {
        expect(body.recipients).to.be.an("array").with.length(body.emails.length);
        expect(body.recipients.map((r) => r.email)).to.deep.equal(body.emails);
        for (const r of body.recipients) {
            expect(r.personId).to.be.a("number").greaterThan(0);
            expect(r.familyId).to.be.null;
            expect(r.name).to.be.a("string").and.not.be.empty;
        }
    };

    it("GET /api/people/emails", () => {
        cy.makePrivateAdminAPICall("GET", "/api/people/emails").then((resp) => expectRecipients(resp.body));
    });

    it("GET /api/groups/{id}/emails", () => {
        cy.makePrivateAdminAPICall("GET", "/api/groups/1/emails").then((resp) => {
            expect(resp.body.emails.length).to.be.greaterThan(0);
            expectRecipients(resp.body);
        });
    });

    it("GET /api/cart/emails", () => {
        cy.makePrivateAdminAPICall("DELETE", "/api/cart/", {});
        cy.makePrivateAdminAPICall("POST", "/api/cart/", { Persons: [2, 3, 35] });
        cy.makePrivateAdminAPICall("GET", "/api/cart/emails").then((resp) => {
            // 3 and 35 share an address, so two recipients
            expect(resp.body.emails).to.have.length(2);
            expectRecipients(resp.body);
            expect(resp.body.recipients[0]).to.include({ personId: 2, name: "Mathew Campbell" });
        });
        cy.makePrivateAdminAPICall("DELETE", "/api/cart/", {});
    });
});
}
