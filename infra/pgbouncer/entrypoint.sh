#!/bin/sh
# Only the restricted application role may connect through the pool.
set -eu
: "${DB_PASSWORD:?DB_PASSWORD is required}"
umask 077

printf '"pms_app" "%s"\n' "$DB_PASSWORD" > /tmp/userlist.txt
cat > /tmp/pgbouncer.ini <<INI
[databases]
* = host=postgres port=5432

[pgbouncer]
listen_addr = 0.0.0.0
listen_port = 6432
unix_socket_dir =
auth_type = scram-sha-256
auth_file = /tmp/userlist.txt
pool_mode = transaction
max_client_conn = 200
default_pool_size = 20
max_prepared_statements = 200
ignore_startup_parameters = extra_float_digits
INI
exec pgbouncer /tmp/pgbouncer.ini
