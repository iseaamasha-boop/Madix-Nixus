// What a MikroTik router does to a hotspot page before sending it: $(var), $(var-esc), $(if)/$(elif)/$(else)/$(endif)
function servlet(html, vars) {
  const val = (name) => {
    if (name.endsWith('-esc')) return encodeURIComponent(String(vars[name.slice(0, -4)] ?? '')).replace(/%20/g, '+');
    return String(vars[name] ?? '');
  };
  const test = (expr) => {
    const m = expr.match(/^\s*([\w-]+)\s*(?:(==|!=)\s*["']?([^"']*?)["']?\s*)?$/);
    if (!m) return false;
    if (!m[2]) return val(m[1]) !== '';
    return m[2] === '==' ? val(m[1]) === m[3] : val(m[1]) !== m[3];
  };
  let out = '', last = 0;
  const stack = [];
  const live = () => stack.every((s) => s.on);
  const re = /\$\((if|elif|else|endif)(?:\s+([^)]*))?\)|\$\(([\w-]+)\)/g;
  let m;
  while ((m = re.exec(html))) {
    if (live()) out += html.slice(last, m.index);
    last = m.index + m[0].length;
    const kw = m[1] || '';
    if (kw === 'if') { const on = live() && test(m[2] || ''); stack.push({ on, done: on }); }
    else if (kw === 'elif' && stack.length) { const s = stack[stack.length - 1]; s.on = !s.done && test(m[2] || ''); s.done = s.done || s.on; }
    else if (kw === 'else' && stack.length) { const s = stack[stack.length - 1]; s.on = !s.done; s.done = true; }
    else if (kw === 'endif') stack.pop();
    else if (!kw && live()) out += val(m[3]);
  }
  return out + html.slice(last);
}
module.exports = { servlet };
