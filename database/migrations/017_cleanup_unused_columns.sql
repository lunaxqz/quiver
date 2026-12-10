-- Cleanup unused legacy columns (`users.email` and `classes.subject`) that are never written or read by the application.
ALTER TABLE users
  DROP INDEX uq_email,
  DROP COLUMN email;

ALTER TABLE classes
  DROP COLUMN subject;
