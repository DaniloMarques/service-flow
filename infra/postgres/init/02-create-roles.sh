#!/bin/sh
# Creates the three database roles (idempotent, development only).
#   sf_owner        owns the schema objects and runs migrations (no BYPASSRLS)
#   sf_app          runtime role of the web and queue processes (no BYPASSRLS, not the owner)
#   sf_maintenance  explicit maintenance jobs across tenants (BYPASSRLS)
# Runs as the container superuser on the first start, and can be re-run by hand:
#   docker compose exec postgres sh /docker-entrypoint-initdb.d/02-create-roles.sh
set -eu

: "${SF_OWNER_PASSWORD:?}" "${SF_APP_PASSWORD:?}" "${SF_MAINTENANCE_PASSWORD:?}"
TEST_DB="${POSTGRES_DB}_test"

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
  -v owner_pw="$SF_OWNER_PASSWORD" -v app_pw="$SF_APP_PASSWORD" -v maint_pw="$SF_MAINTENANCE_PASSWORD" <<'SQL'
SELECT format('CREATE ROLE sf_owner LOGIN PASSWORD %L', :'owner_pw')
  WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'sf_owner') \gexec
SELECT format('CREATE ROLE sf_app LOGIN PASSWORD %L', :'app_pw')
  WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'sf_app') \gexec
SELECT format('CREATE ROLE sf_maintenance LOGIN PASSWORD %L', :'maint_pw')
  WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'sf_maintenance') \gexec

-- Re-assert every attribute so that a re-run repairs drift. BYPASSRLS can only be granted by a superuser.
SELECT format('ALTER ROLE sf_owner WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD %L', :'owner_pw') \gexec
SELECT format('ALTER ROLE sf_app WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD %L', :'app_pw') \gexec
SELECT format('ALTER ROLE sf_maintenance WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION BYPASSRLS PASSWORD %L', :'maint_pw') \gexec

-- Lets migrations create SECURITY DEFINER functions owned by sf_maintenance.
-- sf_owner can already disable RLS on its own tables, so this adds no new power.
GRANT sf_maintenance TO sf_owner WITH INHERIT FALSE, SET TRUE;
SQL

for db in "$POSTGRES_DB" "$TEST_DB"; do
  psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$db" -v db="$db" <<'SQL'
SELECT format('ALTER DATABASE %I OWNER TO sf_owner', :'db') \gexec
SELECT format('REVOKE ALL ON DATABASE %I FROM PUBLIC', :'db') \gexec
SELECT format('GRANT CONNECT ON DATABASE %I TO sf_owner, sf_app, sf_maintenance', :'db') \gexec
ALTER SCHEMA public OWNER TO sf_owner;
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO sf_app, sf_maintenance;
SQL
done
