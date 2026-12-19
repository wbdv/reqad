-- 1063: health items the account panel shows in the account's language
-- (app/functions/health.php, health_item_text()).
--
-- health_items.text  JSON {title, detail, args}: the English ICU texts of
--                    health_texts() and their values, so the panel can look
--                    them up in its catalogue; '' = shown as title / detail.

ALTER TABLE health_items ADD COLUMN text TEXT NOT NULL DEFAULT '';

INSERT OR REPLACE INTO settings (name, value) VALUES ('db-version', '1063');
