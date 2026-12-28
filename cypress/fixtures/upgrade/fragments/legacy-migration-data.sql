-- Insert before the churchcrm-2.10.4.sql footer. The snapshot supplies the
-- schema, the Diaz family (9), people 2, 6 and 7, and Church Board (group 9).

-- Two pledge lines and one deposited payment share a GroupKey before 7.8.1.
INSERT INTO donationfund_fun (fun_ID, fun_Name) VALUES (2, 'Building Fund');
INSERT INTO deposit_dep (dep_ID, dep_Date, dep_EnteredBy) VALUES (5, '2019-09-19', 1);
INSERT INTO pledge_plg (
    plg_plgID, plg_FamID, plg_FYID, plg_date, plg_amount, plg_schedule, plg_method,
    plg_PledgeOrPayment, plg_fundID, plg_depID, plg_NonDeductible, plg_GroupKey
) VALUES
    (20, 9, 23, '2019-09-19', 11.00, 'Quarterly', 'CASH', 'Pledge', 1, NULL, 0.00, 'cash|0|9|1|2019-09-19'),
    (21, 9, 23, '2019-09-19', 333.00, 'Quarterly', 'CASH', 'Pledge', 2, NULL, 0.00, 'cash|0|9|1|2019-09-19'),
    (35, 9, 23, '2019-09-19', 25.00, 'Once', 'CASH', 'Payment', 1, 5, 0.00, 'cash|0|9|1|2019-09-19');

-- Include a duplicate Greeter link and an orphan for deleted person 999999.
INSERT INTO volunteeropportunity_vol (vol_ID, vol_Order, vol_Active, vol_Name, vol_Description) VALUES
    (1, 1, 'true', 'Greeter', 'Welcome people at the door'),
    (2, 2, 'false', 'Nursery', 'Care for children'),
    (3, 3, 'true', NULL, NULL);
INSERT INTO person2volunteeropp_p2vo (p2vo_per_ID, p2vo_vol_ID) VALUES
    (2, 1), (2, 1), (6, 1), (999999, 1), (7, 2);

-- Give a seeded Church Board member a text property in the legacy charset.
UPDATE group_grp SET grp_hasSpecialProps = 1 WHERE grp_ID = 9;
INSERT INTO groupprop_master (grp_ID, prop_ID, prop_Field, prop_Name, type_ID)
VALUES (9, 1, 'c1', 'Meeting location', 4);
DROP TABLE IF EXISTS groupprop_9;
CREATE TABLE groupprop_9 (
    per_ID MEDIUMINT UNSIGNED NOT NULL,
    c1 VARCHAR(100) DEFAULT NULL,
    PRIMARY KEY (per_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;
INSERT INTO groupprop_9 (per_ID, c1) VALUES (2, 'Café');
COMMIT;
