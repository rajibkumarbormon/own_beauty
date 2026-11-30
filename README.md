# Own Beauty

Shop website for Own Beauty (Bangladesh). Runs on cPanel hosting with PHP and MySQL.

- `index.html`: the whole shop and admin (front end)
- `ob-runtime.js`: connects the page to `api.php`
- `api.php`, `lib.php`: store database API
- `login.php`: admin login. `install.php`: one-time setup (deleted on the server after setup)
- `config.sample.php`: copy to `config.php` on the server with the database details (never committed)

To update the live site: Admin → "Update website" (or a cPanel cron running `php update.php`) downloads the newest `main` from GitHub. The repository must be public for that. It never touches `config.php`, `uploads/`, `install.php` or `seed/`.
The workflow never uploads `config.php`, `uploads/`, `install.php` or `seed/`, so live settings and pictures are safe.

See `INSTALL-BANGLA.txt` for first-time setup.
