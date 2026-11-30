# ASTAT SCRUM

## Deployment

The app uses SQLite and creates its database and tables automatically on first start. No MySQL service or database variables are needed. The root Dockerfile installs PDO SQLite and starts the PHP app on Railway's assigned port.

By default the SQLite file is stored outside the web root at `/var/www/html/data/scrum.sqlite` inside the running container. Railway's filesystem is temporary, so add a volume mounted at `/var/www/html/data` if database contents must survive redeploys. The app hides internal errors from visitors and writes details to the server log.

On startup, the app ensures these demo accounts and a sample project exist:

| Role | Email | Password |
| --- | --- | --- |
| Product owner | `owner@example.com` | `DemoOwner2026!` |
| Scrum master | `master@example.com` | `DemoMaster2026!` |
| Team member | `member@example.com` | `DemoMember2026!` |

These are shared demo logins. Do not use them for private or production data.

## Local development

Run PHP with the PDO SQLite extension enabled and serve the `scrum-main/scrum/` directory. The app creates the SQLite database automatically.
