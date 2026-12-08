-- The reverse of 0152_member_scope.sql: run by hand (psql -f) before migrations/down/0151 of the agent.
BEGIN;
UPDATE memory_proposals SET scope = 'principal:' || substr(scope, length('member:') + 1) WHERE scope LIKE 'member:%';
UPDATE facts SET scope = 'principal:' || substr(scope, length('member:') + 1) WHERE scope LIKE 'member:%';
ALTER TABLE memory_proposals RENAME COLUMN member_id TO principal_id;
DELETE FROM schema_migrations WHERE version = 152;
COMMIT;
