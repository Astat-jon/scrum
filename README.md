# ASTAT SCRUM

## Deploy on Railway

The repository keeps the PHP application in `scrum-main/scrum/`. The root `Dockerfile` builds that application, installs the PHP MySQL driver, and binds the web server to Railway's `PORT`.

Add a Railway MySQL service and make its connection variables available to the web service. The app reads `MYSQLHOST`, `MYSQLPORT`, `MYSQLDATABASE`, `MYSQLUSER`, and `MYSQLPASSWORD`; it also accepts the equivalent `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` variables.

Create the database tables by importing [`scrum-main/schema.sql`](scrum-main/schema.sql) into the configured database. The app expects the database name `scrum` if no database variable is set.

## Local development

Serve the `scrum-main/scrum/` directory with PHP and configure a MySQL database using the variables above. Import `scrum-main/schema.sql` before opening the app.
