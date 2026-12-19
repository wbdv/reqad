-- 1057: an autoresponder's formatted message (account panels' editor: bold,
--       italic, underline, colors, fonts, sizes, links, lists).
--
-- autoresponders.html  '' = plain text (message). Otherwise the cleaned HTML
--                      (autoresponder_html_clean() in modules/functions.php);
--                      message then holds its plain text, made from it, and
--                      both go out as multipart/alternative (Sieve :mime).

ALTER TABLE autoresponders ADD COLUMN html TEXT NOT NULL DEFAULT '';

INSERT OR REPLACE INTO settings (name, value) VALUES ('db-version', '1057');
