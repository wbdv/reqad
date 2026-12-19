-- 1061: an install's dashboard folder as it is named now (app/functions/installer.php).
--
-- app_installs.admin_path: 'admin123abc/' when the app's dashboard folder has
-- a name of its own (PrestaShop renames admin/ at install, OpenCart's
-- dashboard can move it), read from the files at install, refresh, scan and
-- import (the driver's admin_dir); '' = the app's usual folder.

ALTER TABLE app_installs ADD COLUMN admin_path TEXT NOT NULL DEFAULT '';

INSERT OR REPLACE INTO settings (name, value) VALUES ('db-version', '1061');
