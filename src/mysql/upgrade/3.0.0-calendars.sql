-- Replaces 3.0.0.php: assigns existing events to the Public/Private calendars with plain SQL (no ORM model dependency).

-- Seed the two migration calendars.
INSERT IGNORE INTO calendars (name, foregroundColor, backgroundColor)
VALUES ('Public Calendar',  'FFFFFF', '00AA00');

INSERT IGNORE INTO calendars (name, foregroundColor, backgroundColor)
VALUES ('Private Calendar', 'FFFFFF', '0000AA');

-- Assign every event to the Public or Private calendar based on event_publicly_visible.
-- calendar_events has a composite PK (calendar_id, event_id) so INSERT IGNORE dedupes.
INSERT IGNORE INTO calendar_events (calendar_id, event_id)
SELECT (SELECT calendar_id FROM calendars WHERE name = 'Public Calendar'  LIMIT 1), event_id
FROM events_event WHERE COALESCE(event_publicly_visible, 0) = 1;

INSERT IGNORE INTO calendar_events (calendar_id, event_id)
SELECT (SELECT calendar_id FROM calendars WHERE name = 'Private Calendar' LIMIT 1), event_id
FROM events_event WHERE COALESCE(event_publicly_visible, 0) = 0;

-- Drop the transient column; it was only used for this one-time migration.
-- MySQL-compatible conditional column drops (DROP COLUMN IF EXISTS is MariaDB-only).
SET @_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='events_event' AND COLUMN_NAME='event_publicly_visible')>0,'ALTER TABLE `events_event` DROP COLUMN `event_publicly_visible`','DO 0');
PREPARE _s FROM @_sql; EXECUTE _s; DEALLOCATE PREPARE _s;

-- Normaliser: installs that historically ran 2.8.0 may still have event_grpid.
SET @_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='events_event' AND COLUMN_NAME='event_grpid')>0,'ALTER TABLE `events_event` DROP COLUMN `event_grpid`','DO 0');
PREPARE _s FROM @_sql; EXECUTE _s; DEALLOCATE PREPARE _s;
