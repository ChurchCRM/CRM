const FIXTURE = "cypress/support/person-merge-fixtures.js";
const FIXTURE_MINISTRY = "Person merge fixture";

const query = (sql, params) => cy.dbQuery(sql, params, { fixture: FIXTURE }).then((result) => {
    expect(result.error, result.error?.message || sql).to.equal(null);
    return result.rows;
});

// The test stack seeds no volunteer schedule, so the fixture owns one ministry
// with a team, position and occurrence. Removing the ministry cascades to all of it.
const ensureVolunteerSlot = () =>
    query("SELECT vmin_ID FROM volunteer_ministry_vmin WHERE vmin_Name = ?", [FIXTURE_MINISTRY]).then((found) => {
        if (found.length > 0) {
            return null;
        }
        return query("INSERT INTO volunteer_ministry_vmin (vmin_Name, vmin_CreatedDate) VALUES (?, NOW())", [FIXTURE_MINISTRY])
            .then(() => query("SELECT vmin_ID FROM volunteer_ministry_vmin WHERE vmin_Name = ?", [FIXTURE_MINISTRY]))
            .then((rows) => Number(rows[0].vmin_ID))
            .then((ministryId) =>
                query("INSERT INTO volunteer_team_vtem (vtem_vmin_ID, vtem_Name) VALUES (?, ?)", [ministryId, FIXTURE_MINISTRY])
                    .then(() => query("SELECT vtem_ID FROM volunteer_team_vtem WHERE vtem_vmin_ID = ?", [ministryId]))
                    .then((teams) => Number(teams[0].vtem_ID))
                    .then((teamId) =>
                        query("INSERT INTO volunteer_position_vpos (vpos_vmin_ID, vpos_vtem_ID, vpos_Name) VALUES (?, ?, ?)", [ministryId, teamId, FIXTURE_MINISTRY])
                            .then(() => query("INSERT INTO volunteer_schedule_vsch (vsch_vmin_ID, vsch_vtem_ID, vsch_Name, vsch_LinkMode, vsch_WindowStart) VALUES (?, ?, ?, 'ministry', CURDATE())", [ministryId, teamId, FIXTURE_MINISTRY])),
                    )
                    .then(() => query("SELECT vsch_ID FROM volunteer_schedule_vsch WHERE vsch_vmin_ID = ?", [ministryId]))
                    .then((schedules) => query("INSERT INTO volunteer_occurrence_vocc (vocc_vsch_ID, vocc_OccurrenceDate, vocc_GeneratedDate) VALUES (?, CURDATE(), NOW())", [schedules[0].vsch_ID])),
            );
    }).then(() =>
        query("SELECT o.vocc_ID, p.vpos_ID FROM volunteer_ministry_vmin m JOIN volunteer_position_vpos p ON p.vpos_vmin_ID = m.vmin_ID JOIN volunteer_schedule_vsch s ON s.vsch_vmin_ID = m.vmin_ID JOIN volunteer_occurrence_vocc o ON o.vocc_vsch_ID = s.vsch_ID WHERE m.vmin_Name = ? LIMIT 1", [FIXTURE_MINISTRY]),
    ).then((rows) => {
        expect(rows, "volunteer fixture slot").to.have.length(1);
        return rows[0];
    });

/** An accepted assignment and a qualification for the fixture's one volunteer position. */
export const recordVolunteerRole = (personId) =>
    ensureVolunteerSlot().then(({ vocc_ID, vpos_ID }) =>
        query("INSERT INTO volunteer_assignment_vasg (vasg_vocc_ID, vasg_vpos_ID, vasg_per_ID, vasg_Status, vasg_AssignedDate) VALUES (?, ?, ?, 'accepted', NOW())", [vocc_ID, vpos_ID, personId])
            .then(() => query("INSERT INTO volunteer_qualification_vqal (vqal_per_ID, vqal_vpos_ID, vqal_GrantedDate) VALUES (?, ?, NOW())", [personId, vpos_ID])),
    );

export const recordPaddleNumber = (personId) =>
    query("INSERT INTO paddlenum_pn (pn_fr_ID, pn_Num, pn_per_ID) VALUES (1, ?, ?)", [personId, personId]);

// These stored relationships have no complete HTTP read surface.
export const readMergeReferences = (personId) =>
    query(
        "SELECT (SELECT COUNT(*) FROM volunteer_assignment_vasg WHERE vasg_per_ID = ?) AS assignments, (SELECT COUNT(*) FROM volunteer_qualification_vqal WHERE vqal_per_ID = ?) AS qualifications, (SELECT COUNT(*) FROM paddlenum_pn WHERE pn_per_ID = ?) AS paddles",
        [personId, personId, personId],
    ).then((rows) => ({
        assignments: Number(rows[0].assignments),
        qualifications: Number(rows[0].qualifications),
        paddles: Number(rows[0].paddles),
    }));

// The dates API does not expose creator and editor IDs.
export const setImportantDateActors = (personDateId, familyDateId, actorId) =>
    query("UPDATE person_important_date_pid SET pid_EnteredBy = ?, pid_EditedBy = ? WHERE pid_ID = ?", [actorId, actorId, personDateId])
        .then(() => query("UPDATE family_important_date_fid SET fid_EnteredBy = ?, fid_EditedBy = ? WHERE fid_ID = ?", [actorId, actorId, familyDateId]));

export const readImportantDateActors = (personDateId, familyDateId) =>
    query(
        "SELECT pid_EnteredBy AS creator, pid_EditedBy AS editor FROM person_important_date_pid WHERE pid_ID = ? UNION ALL SELECT fid_EnteredBy, fid_EditedBy FROM family_important_date_fid WHERE fid_ID = ?",
        [personDateId, familyDateId],
    ).then((rows) => rows.map(({ creator, editor }) => [Number(creator), Number(editor)]));

export const cleanupMergeFixture = (personIds) => {
    const ids = personIds.map(Number).filter(Number.isFinite);
    const marks = ids.map(() => "?").join(",") || "NULL";
    return query(`DELETE FROM volunteer_assignment_vasg WHERE vasg_per_ID IN (${marks})`, ids)
        .then(() => query(`DELETE FROM paddlenum_pn WHERE pn_per_ID IN (${marks})`, ids))
        .then(() => query("DELETE FROM volunteer_ministry_vmin WHERE vmin_Name = ?", [FIXTURE_MINISTRY]));
};
