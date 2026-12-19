-- 1058: each panel admin has its own confirmed email address.
--
-- auth_principals.email_verified  the address a code sent to it was entered
--                                 for (Settings > Security > New devices, or
--                                 a login with the emailed code). The admin's
--                                 email is confirmed while the two are equal,
--                                 so a changed address is unconfirmed again.
--
-- Before, one setting (auth-email-verified) held a single confirmed address
-- for every admin; it moves to the admin whose address it is.

ALTER TABLE auth_principals ADD COLUMN email_verified TEXT NOT NULL DEFAULT '';

UPDATE auth_principals SET email_verified = email
 WHERE type = 'admin' AND email != ''
   AND email = (SELECT value FROM settings WHERE name = 'auth-email-verified');

DELETE FROM settings WHERE name = 'auth-email-verified';

INSERT OR REPLACE INTO settings (name, value) VALUES ('db-version', '1058');
