const fixture = { fixture: "cypress/support/export-job-fixtures.js" };

function insert(sql, params) {
    return cy.dbQuery(sql, params, fixture).then(({ error, rows }) => {
        expect(error, "export job fixture").to.be.null;

        return rows.insertId;
    });
}

/** A running export whose worker is gone: no connection holds its lock. Two attempts use up the automatic retry. */
export function insertStoppedExport(userId, attempts = 2) {
    return insert(
        `INSERT INTO export_job_exj
            (exj_usr_ID, exj_Kind, exj_Title, exj_Status, exj_Payload, exj_Attempts, exj_Notified, exj_Created, exj_Started)
         VALUES (?, 'people.report-csv', 'Birthdays', 'running', ?, ?, 0, DATE_SUB(NOW(), INTERVAL 2 HOUR), DATE_SUB(NOW(), INTERVAL 2 HOUR))`,
        [userId, JSON.stringify({ slug: "birthdays", query: { month: "7" } }), attempts],
    );
}

/** A finished export older than the 24-hour retention window in every church time zone. */
export function insertExpiredExport(userId) {
    return insert(
        `INSERT INTO export_job_exj
            (exj_usr_ID, exj_Kind, exj_Title, exj_Status, exj_Payload, exj_StorageName, exj_Attempts, exj_Notified, exj_Created, exj_Finished)
         VALUES (?, 'people.report-csv', 'Birthdays', 'ready', ?, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 1, 1, DATE_SUB(NOW(), INTERVAL 48 HOUR), DATE_SUB(NOW(), INTERVAL 48 HOUR))`,
        [userId, JSON.stringify({ slug: "birthdays", query: { month: "7" } })],
    );
}
