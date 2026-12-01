// Puts the shared icon sprite (sprite.html) and footer (footer.html) between the markers of every page.
// The markers stay in the pages, so this can run again after editing either part.
//   node tools/build.js
const fs = require('fs'), path = require('path');
const dir = path.join(__dirname, '..', 'hotspot');
const sprite = fs.readFileSync(path.join(__dirname, 'sprite.html'), 'utf8').trim();
const footer = fs.readFileSync(path.join(__dirname, 'footer.html'), 'utf8').replace(/\s+$/, '');
for (const f of ['login.html', 'alogin.html', 'status.html', 'logout.html', 'error.html']) {
  const p = path.join(dir, f);
  let s = fs.readFileSync(p, 'utf8');
  s = s.replace(/<!--sprite:start-->[\s\S]*?<!--sprite:end-->/, () => '<!--sprite:start-->\n' + sprite + '\n<!--sprite:end-->');
  s = s.replace(/<!--footer:start-->[\s\S]*?<!--footer:end-->/, () => '<!--footer:start-->\n' + footer + '\n<!--footer:end-->');
  fs.writeFileSync(p, s);
  console.log(f, Buffer.byteLength(s), 'bytes');
}
