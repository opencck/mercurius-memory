-- The memory of a member: its scope is "member:<id>" and a proposal points to the member, as the glossary of the agent
-- names them. The reverse one lies in migrations/down/ and is not run by itself.
-- spec: brief/memory.md#как-сделано-области-и-факты
ALTER TABLE memory_proposals RENAME COLUMN principal_id TO member_id;
UPDATE facts SET scope = 'member:' || substr(scope, length('principal:') + 1) WHERE scope LIKE 'principal:%';
UPDATE memory_proposals SET scope = 'member:' || substr(scope, length('principal:') + 1) WHERE scope LIKE 'principal:%';
