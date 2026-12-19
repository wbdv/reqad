-- 1059: the app installer's installs (app/functions/installer.php).
--
-- One row per app installed into a site (Joomla, Drupal, Nextcloud...):
--   account, app (installer_apps() id), domain + path ('' = the site itself)
--   version      installed version (read again from the files on refresh)
--   db_name, db_user  the database and user made for it
--   admin_user   the administrator made at install time
--   title        the site title given at install time
--   created, updated  datetime('now') strings
--   checked, latest, auto_update  for update checks and auto-updates
--                (epoch of the last check, newest version found, off|minor|all)

CREATE TABLE IF NOT EXISTS app_installs (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    account     TEXT NOT NULL,
    app         TEXT NOT NULL,
    domain      TEXT NOT NULL,
    path        TEXT NOT NULL DEFAULT '',
    version     TEXT NOT NULL DEFAULT '',
    db_name     TEXT NOT NULL DEFAULT '',
    db_user     TEXT NOT NULL DEFAULT '',
    admin_user  TEXT NOT NULL DEFAULT '',
    title       TEXT NOT NULL DEFAULT '',
    created     TEXT NOT NULL DEFAULT '',
    updated     TEXT NOT NULL DEFAULT '',
    checked     INTEGER NOT NULL DEFAULT 0,
    latest      TEXT NOT NULL DEFAULT '',
    auto_update TEXT NOT NULL DEFAULT 'off'
);
CREATE UNIQUE INDEX IF NOT EXISTS app_installs_site ON app_installs (domain, path);
CREATE INDEX IF NOT EXISTS app_installs_account ON app_installs (account);

INSERT OR REPLACE INTO settings (name, value) VALUES ('db-version', '1059');
