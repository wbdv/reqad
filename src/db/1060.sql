-- 1060: updates of the app installer's installs (app/functions/installer_update.php).
--
-- One row per update job (run by `reqad installer __run <id>` in the unit
-- reqad-inst-<install_id>, one at a time per install):
--   kind          update
--   from_version, to_version
--   by_user       the account, admin:<name>, api:<token>, or auto
--   status        queued | running | ok | rolled_back (updated, broke, put back) | failed
--   message, output (the steps), backup (~/... folder of the saved files, relative to the home)
--   queued, started, finished  epochs
-- app_installs.auto_fails: auto-updates that failed in a row (3 = no more until
-- an update by hand or the setting is saved again).

CREATE TABLE IF NOT EXISTS app_install_jobs (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    install_id   INTEGER NOT NULL,
    account      TEXT NOT NULL,
    kind         TEXT NOT NULL DEFAULT 'update',
    from_version TEXT NOT NULL DEFAULT '',
    to_version   TEXT NOT NULL DEFAULT '',
    by_user      TEXT NOT NULL DEFAULT '',
    status       TEXT NOT NULL DEFAULT 'queued',
    message      TEXT NOT NULL DEFAULT '',
    output       TEXT NOT NULL DEFAULT '',
    backup       TEXT NOT NULL DEFAULT '',
    queued       INTEGER NOT NULL DEFAULT 0,
    started      INTEGER NOT NULL DEFAULT 0,
    finished     INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS app_install_jobs_install ON app_install_jobs (install_id, id);

ALTER TABLE app_installs ADD COLUMN auto_fails INTEGER NOT NULL DEFAULT 0;

INSERT OR REPLACE INTO settings (name, value) VALUES ('db-version', '1060');
