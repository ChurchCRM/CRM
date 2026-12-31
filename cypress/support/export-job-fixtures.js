const fixture = { fixture: "cypress/support/export-job-fixtures.js" };

function insert(sql, params) {
    return cy.dbQuery(sql, params, fixture).then(({ error, rows }) => {
        expect(error, "export job fixture").to.be.null;

        return rows.insertId;
    });
}

/** A running export whose worker is gone and whose one automatic retry is already used. */
export function insertStoppedExport(userId) {
    return insert(
        `INSERT INTO export_job_exj
            (exj_usr_ID, exj_Kind, exj_Title, exj_Status, exj_Payload, exj_Attempts, exj_Notified, exj_Created, exj_Started, exj_ClaimedUntil, exj_Pid)
         VALUES (?, 'people.report-csv', 'Birthdays', 'running', ?, 2, 0, DATE_SUB(NOW(), INTERVAL 2 HOUR), DATE_SUB(NOW(), INTERVAL 2 HOUR), DATE_SUB(NOW(), INTERVAL 1 HOUR), 2147483646)`,
        [userId, JSON.stringify({ slug: "birthdays", query: { month: "7" } })],
    );
}

/** A finished export older than the 24-hour retention window. */
export function insertExpiredExport(userId) {
    return insert(
        `INSERT INTO export_job_exj
            (exj_usr_ID, exj_Kind, exj_Title, exj_Status, exj_Payload, exj_StorageName, exj_Attempts, exj_Notified, exj_Created, exj_Finished)
         VALUES (?, 'people.report-csv', 'Birthdays', 'ready', ?, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 1, 1, DATE_SUB(NOW(), INTERVAL 25 HOUR), DATE_SUB(NOW(), INTERVAL 25 HOUR))`,
        [userId, JSON.stringify({ slug: "birthdays", query: { month: "7" } })],
    );
}
