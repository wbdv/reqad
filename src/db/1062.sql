-- 1062: a restore from a backup can be looked at first, and says how it goes
-- (app/functions/backups.php).
--
-- backup_restores.preview  1 = a dry run: what the restore WOULD change, nothing
--                          is changed; its unpacked copy is kept 2 hours for
--                          the restore that follows (from_job)
-- backup_restores.from_job the preview this restore was confirmed from (0 = none)
-- backup_restores.progress JSON while it runs: step (read | place | save |
--                          empty | load), done, total (bytes; total 0 = not known)
-- backup_restores.details  JSON when done: counts (added, replaced, deleted,
--                          folders, bytes), items [[add|change|delete, path,
--                          size]] + more, boxes [[folder, added, replaced,
--                          deleted]] (email), tables [[name, add|replace|delete|keep]]
--                          (database)

ALTER TABLE backup_restores ADD COLUMN preview INTEGER NOT NULL DEFAULT 0;
ALTER TABLE backup_restores ADD COLUMN from_job INTEGER NOT NULL DEFAULT 0;
ALTER TABLE backup_restores ADD COLUMN progress TEXT NOT NULL DEFAULT '';
ALTER TABLE backup_restores ADD COLUMN details TEXT NOT NULL DEFAULT '';

INSERT OR REPLACE INTO settings (name, value) VALUES ('db-version', '1062');
