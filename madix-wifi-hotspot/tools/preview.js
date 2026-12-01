// Renders the pages with sample router values (like a MikroTik would) into a folder, for viewing in a browser:
//   node tools/preview.js [out-dir]   then serve that folder, e.g. python3 -m http.server -d <out-dir>
const fs = require('fs'), path = require('path');
const { servlet } = require('./servlet');
const SRC = path.join(__dirname, '..', 'hotspot'), OUT = process.argv[2] || path.join(require('os').tmpdir(), 'madix-wifi-preview');
fs.rmSync(OUT, { recursive: true, force: true });
fs.mkdirSync(OUT, { recursive: true });
for (const d of ['css', 'js', 'fonts', 'img']) fs.cpSync(path.join(SRC, d), path.join(OUT, d), { recursive: true });
fs.copyFileSync(path.join(SRC, 'md5.js'), path.join(OUT, 'md5.js'));
const base = {
  'link-login-only': 'login.html', 'link-login': 'login.html', 'link-orig': 'http://example.com/', 'link-orig-esc': 'http%3A%2F%2Fexample.com%2F',
  'link-logout': 'logout.html', 'link-status': 'status.html', 'link-redirect': 'http://example.com/', 'chap-id': '\\371', 'chap-challenge': '\\123\\045\\377',
  mac: '48:E7:DA:ED:0E:CB', 'mac-esc': '48%3AE7%3ADA%3AED%3A0E%3ACB', ip: '10.220.0.252', username: '', error: '', identity: 'MadixWiFi',
  'session-time-left': '1h24m35s', 'session-time-left-secs': '5075', uptime: '2s', 'uptime-secs': '2', 'bytes-in': '641', 'bytes-out': '809',
  'bytes-in-nice': '641 B', 'bytes-out-nice': '809 B', 'remain-bytes-total': '', 'limit-bytes-total': '', 'refresh-timeout': '1m', 'refresh-timeout-secs': '60',
  trial: 'no', 'logged-in': 'yes', hostname: 'madix.wifi'
};
const scenarios = {
  'login': ['login.html', {}],
  'login-error': ['login.html', { error: 'invalid username or password', username: '123456789' }],
  'login-trial': ['login.html', { trial: 'yes' }],
  'login-pap': ['login.html', { 'chap-id': '', 'chap-challenge': '' }],
  'alogin': ['alogin.html', { username: '123456789' }],
  'status': ['status.html', { username: '123456789' }],
  'status-quota': ['status.html', { username: 'd0012345', 'uptime': '1h5m10s', 'uptime-secs': '3910', 'bytes-in': '48234496', 'bytes-out': '734003200', 'bytes-in-nice': '46 MiB', 'bytes-out-nice': '700 MiB', 'remain-bytes-total': '1415577600', 'limit-bytes-total': '2147483648', 'session-time-left': '2d5h3m', 'session-time-left-secs': '190980' }],
  'status-unlimited': ['status.html', { username: 'ahmad', 'session-time-left': '', 'session-time-left-secs': '0' }],
  'logout': ['logout.html', { username: '123456789', uptime: '1h24m37s', 'uptime-secs': '5077', 'bytes-in': '15938355', 'bytes-out': '268435456' }],
  'error': ['error.html', { error: 'user 123456789 has reached uptime limit' }],
  'rlogin': ['rlogin.html', { 'http-status': '', 'http-header': '' }],
};
for (const [name, [file, over]] of Object.entries(scenarios)) {
  const html = fs.readFileSync(path.join(SRC, file), 'utf8');
  fs.writeFileSync(path.join(OUT, name + '.html'), servlet(html, Object.assign({}, base, over)));
}
console.log('preview ->', OUT, Object.keys(scenarios).join(' '));
