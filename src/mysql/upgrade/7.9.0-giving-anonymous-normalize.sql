-- Giving RFC 0004 (GIV-02): an anonymous gift has no family.
--
-- Office entry already stores NULL for a gift with no family, but older rows
-- carry plg_FamID = 0. The summaries now LEFT JOIN family, so both forms would
-- show up as separate "Anonymous" lines; store one form.

UPDATE `pledge_plg` SET `plg_FamID` = NULL WHERE `plg_FamID` = 0;
