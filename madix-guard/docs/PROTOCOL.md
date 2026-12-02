# MADIX Guard — device protocol v1

Contract between the Android app (`org.madix.guard`) and the server (`https://so.madix.org`).
Both sides have tests built from the vectors at the end of this file.

## Conventions

- JSON, UTF-8. Device timestamps `t` are Unix **milliseconds**; `server_time`, `created`, `expires` are Unix **seconds**.
- Base64 is standard alphabet with padding.
- Errors: `{"ok": false, "error": "<code>", "message": "<text>"}` with a matching HTTP status.

## 1. Pairing

The panel creates a device and a one-time pairing code (8 chars from `23456789ABCDEFGHJKMNPQRSTUVWXYZ`, valid 30 minutes).
The QR in the panel encodes `madixguard://pair?u=<urlencoded server url>&c=<code>`.

`POST /api/v1/pair`

```json
{"code": "ABCD2345", "device": {"manufacturer": "samsung", "model": "SM-A525F", "android": "14", "sdk": 34, "app_version": "1.0.0", "app_build": 1}}
```

`200`:

```json
{"ok": true, "device_id": 3, "secret": "<base64 32 bytes>", "name": "Second phone", "server_time": 1733100000, "config": {}}
```

Errors: `invalid_request` 400, `invalid_code` 404, `expired_code` 410, `rate_limited` 429.
Pairing again with a new code for the same device replaces the secret (the old app install stops working).

## 2. Signed requests

Every request after pairing carries:

| Header | Value |
|---|---|
| `X-Guard-Device` | device id |
| `X-Guard-Time` | Unix seconds |
| `X-Guard-Nonce` | 16–64 chars of `[A-Za-z0-9_-]`, never reused |
| `X-Guard-Signature` | `base64(HMAC-SHA256(secret, canonical))` |

`canonical` is these lines joined by `\n`:

```
GUARD1
<HTTP method, uppercase>
<endpoint: "sync" or "photo">
<raw query string, "" when none>
<X-Guard-Time>
<X-Guard-Nonce>
<lowercase hex SHA-256 of the raw body>
```

The server rejects: unknown or revoked device (`unknown_device` 401, `revoked` 403), time more than 300 s away
(`clock_skew` 401 with `server_time`, the app stores the offset and retries once), a nonce seen in the last 15 minutes
(`replay` 401), a wrong signature (`bad_signature` 401).

Every response to an authenticated request carries
`X-Guard-Response-Signature: base64(HMAC-SHA256(secret, "GUARD1-RESP\n" + nonce + "\n" + hex SHA-256 of the response body))`.
The app drops any response whose signature does not verify, so commands and settings cannot be injected on the way.

## 3. Sync

`POST /api/v1/sync[?wait=N]` — `N` (0–25) asks the server to hold the request up to N seconds until a command is queued.

```json
{
  "stream": 4815162342,
  "status": {"battery": 54, "charging": false, "network": "mobile", "mode": "normal", "device_owner": true},
  "locations": [{"seq": 101, "t": 1733100000123, "lat": 31.50123, "lng": 34.46711, "acc": 12.5, "alt": 40.0, "spd": 0.0, "brg": 0.0, "prov": "gps", "src": "periodic", "bat": 54}],
  "events": [{"seq": 55, "t": 1733100000456, "type": "sim_changed", "data": {"old": [], "new": []}}],
  "acks": [{"id": 77, "status": "done", "result": {}, "t": 1733100000789}]
}
```

- `stream`: random positive integer below 2^53 chosen once per pairing. `(device, stream, seq)` is unique, so a resent batch is stored once.
- Limits per request: 500 locations, 200 events, 50 acks, 1 MB body.

`200`:

```json
{
  "ok": true,
  "server_time": 1733100001,
  "ack": {"locations": 101, "events": 55},
  "commands": [{"id": 78, "type": "alarm", "args": {"seconds": 60}, "created": 1733100000, "expires": 1733100600}],
  "config": {"version": 4}
}
```

- `ack.*` is the highest `seq` of this request that is now stored (or the previous value when none was sent); the app deletes every outbox row up to it.
- A command is sent again until the app acks it as `received`, `done` or `failed`; the app keeps the ids it ran and never runs one twice.
- `config` is the full device configuration (section 6).

### Status fields

`battery` 0–100, `charging`, `power_save`, `network` (`wifi|mobile|none|other`), `wifi_ssid`, `mobile_operator`,
`sims` (`[{slot, carrier, mcc, mnc, sub_id, number}]`), `mode`, `device_owner`, `admin`, `hardening`,
`permissions` (`{location, background_location, camera, sms, phone, notifications}`), `location_enabled`, `airplane`,
`screen_secure`, `reset_token`, `battery_exempt`, `files_access`, `app_version`, `app_build`, `android`, `sdk`,
`manufacturer`, `model`, `fcm_token`, `tracking` (live interval in seconds, 0 when off), `alarm`, `boot_t`, `outbox`.

### Location fields

`seq`, `t`, `lat`, `lng`, `acc` (m), `alt` (m), `spd` (m/s), `brg` (deg), `prov` (`gps|network|fused|passive`),
`src` (`periodic|live|command|sms|event|screen|boot|shutdown|battery|motion`), `bat`.

### Event types

| type | data |
|---|---|
| `boot` | `{locked: bool}` (started before the first unlock) |
| `shutdown` | `{}` |
| `sim_changed` | `{old: [sim], new: [sim]}` (`new` empty means the SIM was removed) |
| `unlock_failed` | `{count: n}` |
| `unlock_succeeded` | `{}` |
| `battery_low` / `battery_critical` | `{level: n}` |
| `mode_changed` | `{from, to, by: "command"|"sms"|"auto"|"owner"}` |
| `guard_motion` | `{}` |
| `wifi_connected` | `{ssid}` |
| `sms_command` | `{command, from, ok}` |
| `sms_auth_failed` | `{from}` |
| `tamper` | `{what: "admin_disable_request"|"permission_revoked"|"location_off"|"device_owner_lost"|"airplane_on"}` |
| `app_started` | `{version, build}` |

## 4. Commands

| type | args | result |
|---|---|---|
| `locate` | `{}` | `{lat, lng, acc, prov, t}` |
| `track` | `{interval: 10..600}`, `0` stops | `{}` |
| `alarm` | `{seconds: 5..600}` or `{stop: true}` | `{}` |
| `lock` | `{}` | `{}` |
| `message` | `{text: ≤200 chars, number?: string}` | `{}` |
| `mode` | `{mode: normal|guard|silent|lost}` | `{}` |
| `photo` | `{camera: front|back}` | `{photo_id}` |
| `info` | `{}` | `{sims, cells, wifi, network}` |
| `sync` | `{}` | `{}` |
| `passcode` | `{pin, new: 4..16 digits}` | `{}` |
| `wipe_data` | `{pin}` | `{cleared: [packages], files: n}` |
| `wipe` | `{pin}` | `{}` (sent before the wipe starts) |
| `release` | `{pin}` | `{}` |

`pin` is the owner PIN; the app checks it against `config.owner_pin` before running the command.
Failed results are `{"error": "<code>", "message": "..."}` with status `failed`.

## 5. Photo upload

`POST /api/v1/photo?cmd=<command id or 0>&cam=<front|back>&t=<ms>&reason=<command|intruder|unlock>`
with the raw JPEG as the body (`Content-Type: image/jpeg`, at most 4 MB), signed as in section 2
(the endpoint is `photo`, the query string is signed as sent). `200`: `{"ok": true, "photo_id": 12}`.

## 6. Device configuration

```json
{
  "version": 4, "mode": "normal", "interval_normal": 900, "interval_live": 30,
  "trusted_numbers": ["+970599000000"], "sms_prefix": "MX",
  "sms_code": {"salt": "<b64>", "iter": 60000, "hash": "<b64>"},
  "owner_pin": {"salt": "<b64>", "iter": 60000, "hash": "<b64>"},
  "lock_message": "", "contact_number": "",
  "auto_silent_on_sim_change": true, "intruder_photo_after": 2,
  "sms_alerts": true, "sms_interval_stolen": 30, "sms_daily_cap": 20,
  "hardening": true, "block_adb": true,
  "wipe_packages": ["com.whatsapp"], "frp_accounts": [],
  "firebase": null
}
```

PIN hashes: `PBKDF2-HMAC-SHA256(pin, salt, iter, 32 bytes)`; `sms_code` and `owner_pin` are `null` until set.
`firebase`, when set, is `{api_key, app_id, project_id, sender_id}` and the app registers for push.

## 7. Push

When a command is queued and Firebase is set up, the server sends a high-priority FCM data message `{"t": "sync"}`
(TTL 1 hour). The app syncs at once. Without Firebase the app syncs every `interval_normal` seconds, and every
`interval_live` seconds with `wait=25` in live tracking, silent and lost modes.

## 8. SMS commands (handled by the app, no server)

`<prefix> <command> <SMS code> [args]` — case-insensitive, Arabic or English words, Arabic-Indic digits accepted.
Replies are short ASCII to fit one SMS. Full list: `COMMANDS.md`.

## 9. Test vectors

```
secret (base64)   = AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=
method            = POST
endpoint          = sync
query             = wait=25
time              = 1733100000
nonce             = n0nce-Test_123456
body              = {"stream":1}
sha256(body)      = 6e6688ee2a05ff69e7aa1b571a9f5e14ababa7ca6b77095490c72ca5248e48bf
signature         = ZFI8aks2OLvA1tteubpGFgkBSLiGM++aCROT4C3CnbQ=

response body     = {"ok":true}
response sig      = qkGUZxj0udgIOqkrTIj2NrOboYsYrbGJpbQniVOqmiQ=

PBKDF2-HMAC-SHA256("123456", salt = c2FsdHNhbHRzYWx0c2FsdA==, 60000, 32)
                  = DtSLBvQHAQ/R5rXXS0Av6Sfuv/HVItDSLT6YN39doPo=
```

The same values are pinned in `server/tests/ProtocolTest.php` and `android/app/src/test/java/org/madix/guard/core/SignerTest.kt`
(checked against a third implementation in Python when written).
