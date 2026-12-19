#!/bin/sh
# Runs only on the first start of an empty data volume (development only).
set -eu

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<SQL
CREATE DATABASE serviceflow_test OWNER "$POSTGRES_USER";
SQL
