#!/bin/bash
# Runs once, on the first start of an empty data volume (official mysql image init hook).
# MYSQL_DATABASE and MYSQL_USER (the service) are created by the image itself; this adds
# the service test database and a separate database + user for the platform mock.

mysql --protocol=socket -uroot -p"$MYSQL_ROOT_PASSWORD" <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_TEST_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON \`$DB_TEST_NAME\`.* TO '$MYSQL_USER'@'%';

CREATE DATABASE IF NOT EXISTS \`$MOCK_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$MOCK_DB_USER'@'%' IDENTIFIED BY '$MOCK_DB_PASSWORD';
GRANT ALL PRIVILEGES ON \`$MOCK_DB_NAME\`.* TO '$MOCK_DB_USER'@'%';
SQL
