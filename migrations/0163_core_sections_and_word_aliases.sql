-- The memory as the glossary of the agent names it: the core sections are member_profile and core_summary, the
-- correspondences of words lie in word_aliases. One migration in a transaction; the reverse one lies in
-- migrations/down/ and is not run by itself.
-- spec: brief/memory.md#профиль-участника-и-текущие-дела
ALTER TABLE memory_core DROP CONSTRAINT memory_core_section_check;
UPDATE memory_core SET section = CASE section WHEN 'profile' THEN 'member_profile' WHEN 'summary' THEN 'core_summary' ELSE section END
WHERE section IN ('profile', 'summary');
ALTER TABLE memory_core ADD CONSTRAINT memory_core_section_check CHECK (section IN ('member_profile', 'core_summary'));
UPDATE memory_proposals SET kind = CASE kind WHEN 'profile' THEN 'member_profile' WHEN 'summary' THEN 'core_summary' ELSE kind END
WHERE kind IN ('profile', 'summary');

ALTER TABLE memory_aliases RENAME TO word_aliases;
ALTER TABLE word_aliases RENAME CONSTRAINT memory_aliases_pkey TO word_aliases_pkey;
ALTER SEQUENCE memory_aliases_id_seq RENAME TO word_aliases_id_seq;
