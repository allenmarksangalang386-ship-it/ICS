-- Run this once on an existing installation before deploying the updated app.
ALTER TABLE members
    ADD COLUMN year_level TINYINT UNSIGNED NULL AFTER department,
    ADD COLUMN section CHAR(1) NULL AFTER year_level;
