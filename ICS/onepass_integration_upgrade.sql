-- OnePass native integration: link local members to OnePass identities.
-- Additive migration for existing installations. Run once in phpMyAdmin on
-- the application database. If MySQL reports a duplicate column, that part
-- of the upgrade is already applied -- continue with the remaining lines.
-- Fresh installs already include these columns via database.sql (in that
-- case do not run this file).
--
-- members.onepass_sub             OnePass immutable subject (sub) from userinfo
-- members.onepass_member_number   OnePass serial, e.g. OP-26-M-000001
--                                 (this is what the signed OnePass QR encodes)
-- members.onepass_email           Verified OnePass email claim
--
-- The application works without these columns (manual ID entry and plain
-- local QR codes keep working); they enable OnePass QR resolution at the
-- gate and the officer-triggered directory sync.

ALTER TABLE members
    ADD COLUMN onepass_sub VARCHAR(191) NULL,
    ADD COLUMN onepass_member_number VARCHAR(50) NULL,
    ADD COLUMN onepass_email VARCHAR(191) NULL;

CREATE UNIQUE INDEX uq_members_onepass_sub ON members (onepass_sub);
CREATE UNIQUE INDEX uq_members_onepass_number ON members (onepass_member_number);
CREATE INDEX idx_members_onepass_email ON members (onepass_email);
