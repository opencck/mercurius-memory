-- The reverse of 0163_core_sections_and_word_aliases.sql: run by hand (psql -f) after migrations/down/0164 of the
-- agent, together with the code before it, after bin/backup.sh. Not applied by the migrator.
BEGIN;
ALTER SEQUENCE word_aliases_id_seq RENAME TO memory_aliases_id_seq;
ALTER TABLE word_aliases RENAME CONSTRAINT word_aliases_pkey TO memory_aliases_pkey;
ALTER TABLE word_aliases RENAME TO memory_aliases;

UPDATE memory_proposals SET kind = CASE kind WHEN 'member_profile' THEN 'profile' WHEN 'core_summary' THEN 'summary' ELSE kind END
WHERE kind IN ('member_profile', 'core_summary');
ALTER TABLE memory_core DROP CONSTRAINT memory_core_section_check;
UPDATE memory_core SET section = CASE section WHEN 'member_profile' THEN 'profile' WHEN 'core_summary' THEN 'summary' ELSE section END
WHERE section IN ('member_profile', 'core_summary');
ALTER TABLE memory_core ADD CONSTRAINT memory_core_section_check CHECK (section IN ('profile', 'summary'));
DELETE FROM schema_migrations WHERE version = 163;
COMMIT;
