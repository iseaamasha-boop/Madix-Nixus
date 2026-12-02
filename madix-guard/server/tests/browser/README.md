# Browser check of the panel

Runs the panel in Chromium (Playwright): login, settings, adding a device, a simulated phone pairing over HTTP
(`tests/sim/phone.php`), the map, command buttons, a refused owner PIN, dark mode at phone width, logout.

```
mysql -uroot -e "CREATE DATABASE guard_dev CHARACTER SET utf8mb4"
export GUARD_CONFIG=/path/to/dev-config.php        # base_url http://127.0.0.1:8090, storage outside the repo
php cli/guard.php migrate
php cli/guard.php user:create owner 'Test-Pass-2026!'
(cd public && php -S 127.0.0.1:8090 -t . ../tests/sim/router.php &)
node tests/browser/panel-check.js /tmp/guard-shots
```

Map tiles are replaced by `tile.png` because tile servers may be unreachable where the check runs.
