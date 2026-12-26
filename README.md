# Travel Guide Server

City guides written by Claude, with pictures from Wikipedia: `GET /?city=...&flavor=...`

## How it runs

Plain PHP inside Apache. There is no Node server, port or pm2 process, and no packages to update.

- Apache settings: `apache.conf`. After changing it, copy it to `/etc/apache2/php-apps/travel-guide-server.conf` on the server and reload Apache.
- Settings in `.env` (not in git): `ANTHROPIC_API_KEY`
- Deploy: push to `main`.
- Errors: `/var/log/apache2/` on the server.
- Try it locally: `php -S localhost:8000 public/index.php`.

Each guide is written once and saved in `guides/`, which is not in git.

The Claude model is set in `lib/claude.php`.

Created: Wed 11 Dec 2024 12:23:19 AM EST
