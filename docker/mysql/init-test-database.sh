#!/usr/bin/env sh
# MySQL sources files in this directory into its own entrypoint shell. Do not
# enable nounset here: the upstream entrypoint legitimately references optional
# positional parameters while it is processing initialization scripts.
set -e

mysql --protocol=socket -uroot -p"${MYSQL_ROOT_PASSWORD}" <<-SQL
    CREATE DATABASE IF NOT EXISTS \`${MYSQL_TEST_DATABASE}\`;
    GRANT ALL PRIVILEGES ON \`${MYSQL_TEST_DATABASE}\`.* TO '${MYSQL_USER}'@'%';
SQL
