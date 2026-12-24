#!/bin/bash
# Runs once, when the data volume is empty. Creates the three roles and both databases.
set -euo pipefail

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres \
  -v migrator="$DB_MIGRATOR_PASSWORD" -v app="$DB_PASSWORD" -v platform="$DB_PLATFORM_PASSWORD" <<'SQL'
create role pms_migrator login nosuperuser nocreaterole nobypassrls password :'migrator';
create role pms_app      login nosuperuser nocreaterole nobypassrls password :'app';
create role pms_platform login nosuperuser nocreaterole bypassrls   password :'platform';
alter role pms_migrator set timezone = 'UTC';
alter role pms_app      set timezone = 'UTC';
alter role pms_platform set timezone = 'UTC';
create database pms      owner pms_migrator;
create database pms_test owner pms_migrator;
SQL

for database in pms pms_test; do
  psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$database" <<'SQL'
create extension btree_gist;
revoke create on schema public from public;
grant usage on schema public to pms_app, pms_platform;
alter default privileges for role pms_migrator in schema public
  grant select, insert, update, delete on tables to pms_app, pms_platform;
alter default privileges for role pms_migrator in schema public
  grant usage, select on sequences to pms_app, pms_platform;
SQL
done
