/**
 * "Download all my snaps" on your own Snaps tab (/players/<name>/snaps/, src/PlayerPages.php allSnapsButton; idea
 * I964): the site answers which pictures there are and what to call them (POST groddle/v1/snaps/all, your own only,
 * a few times a day), and this fetches them a few at a time and writes one zip here, in the browser. The pictures are
 * JPEGs already, so the zip stores them as they are.
 */

const AT_ONCE = 3;
const SAID = {
  progress: (n, of) => `${n} of ${of}...`,
  done: (n, missed) => `${n === 1 ? '1 snap' : `${n} snaps`} in one zip.${missed ? ` ${missed} would not load.` : ''}`,
  failed: 'That didn\'t work. Try again in a moment.',
  signedOut: 'You are signed out. Sign in and try again.',
};

const TABLE = Uint32Array.from({ length: 256 }, (_, n) => {
  let c = n;
  for (let k = 0; k < 8; k += 1) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
  return c >>> 0;
});

export function crc32(bytes) {
  let c = 0xffffffff;
  for (let i = 0; i < bytes.length; i += 1) c = TABLE[(c ^ bytes[i]) & 0xff] ^ (c >>> 8);
  return (c ^ 0xffffffff) >>> 0;
}

/** A zip's parts, its files stored as they are: [{ name, data: Blob, size, crc }], names in UTF-8, dated by `at`. */
export function zipParts(files, at = new Date()) {
  const time = (at.getHours() << 11) | (at.getMinutes() << 5) | (at.getSeconds() >> 1);
  const day = ((Math.max(1980, at.getFullYear()) - 1980) << 9) | ((at.getMonth() + 1) << 5) | at.getDate();
  const parts = [];
  const list = [];
  let offset = 0;
  const record = (sig, fields, name) => {
    const head = new DataView(new ArrayBuffer(4 + fields.reduce((n, [size]) => n + size, 0)));
    head.setUint32(0, sig, true);
    let p = 4;
    for (const [size, value] of fields) {
      if (size === 2) head.setUint16(p, value, true);
      else head.setUint32(p, value, true);
      p += size;
    }
    return [new Uint8Array(head.buffer), name];
  };
  for (const f of files) {
    const name = new TextEncoder().encode(f.name);
    // Version, the UTF-8 flag, stored, time, date, crc, both sizes, the name's length, no extra.
    const same = [[2, 20], [2, 0x0800], [2, 0], [2, time], [2, day], [4, f.crc], [4, f.size], [4, f.size], [2, name.length], [2, 0]];
    const local = record(0x04034b50, same, name);
    list.push(...record(0x02014b50, [[2, 20], ...same, [2, 0], [2, 0], [2, 0], [4, 0], [4, offset]], name));
    parts.push(...local, f.data);
    offset += local[0].length + name.length + f.size;
  }
  const size = list.reduce((n, b) => n + b.length, 0);
  const [end] = record(0x06054b50, [[2, 0], [2, 0], [2, files.length], [2, files.length], [4, size], [4, offset], [2, 0]], null);
  return [...parts, ...list, end];
}

/** Every picture, AT_ONCE at a time, each tried twice; one that will not load is left out. */
export async function load(files, onOne, fetcher = fetch) {
  const got = new Array(files.length).fill(null);
  let next = 0;
  let done = 0;
  const one = async (f) => {
    for (let go = 0; go < 2; go += 1) {
      try {
        const r = await fetcher(f.url, { credentials: 'same-origin' });
        if (!r.ok) continue;
        const bytes = new Uint8Array(await r.arrayBuffer());
        if (!bytes.length) continue;
        return { name: f.name, size: bytes.length, crc: crc32(bytes), data: new Blob([bytes], { type: 'image/jpeg' }) };
      } catch { /* once more */ }
    }
    return null;
  };
  await Promise.all(Array.from({ length: AT_ONCE }, async () => {
    while (next < files.length) {
      const i = next;
      next += 1;
      got[i] = await one(files[i]);
      done += 1;
      onOne?.(done, files.length);
    }
  }));
  return got.filter(Boolean);
}

async function list() {
  const n = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
  const nonce = (await n.text()).trim();
  if (!n.ok || !/^[0-9a-f]{10}$/.test(nonce)) throw new Error(SAID.signedOut);
  const r = await fetch('/wp-json/groddle/v1/snaps/all', { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'X-WP-Nonce': nonce } });
  const data = await r.json().catch(() => null);
  if (!r.ok) throw new Error(typeof data?.message === 'string' && data.message ? data.message : SAID.failed);
  return (Array.isArray(data?.files) ? data.files : []).filter((f) => /^\/players\/\d+\/snaps\/\d+\/picture(\?v=[0-9a-f]{8})?$/.test(f?.url) && typeof f.name === 'string');
}

function take(box) {
  const button = box.querySelector('button');
  const say = box.querySelector('[role="status"]');
  if (!button || !say) return;
  box.hidden = false;
  button.addEventListener('click', async () => {
    button.disabled = true;
    try {
      const files = await list();
      say.textContent = SAID.progress(0, files.length);
      const got = await load(files, (n, of) => { say.textContent = SAID.progress(n, of); });
      if (!got.length) throw new Error(SAID.failed);
      const now = new Date();
      const url = URL.createObjectURL(new Blob(zipParts(got, now), { type: 'application/zip' }));
      const a = Object.assign(document.createElement('a'), { href: url, download: `Groddle Afternoon snaps ${now.toISOString().slice(0, 10)}.zip` });
      document.body.append(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 60000);
      say.textContent = SAID.done(got.length, files.length - got.length);
    } catch (err) {
      say.textContent = err?.message || SAID.failed;
    }
    button.disabled = false;
  });
}

if (typeof document !== 'undefined') for (const box of document.querySelectorAll('[data-snaps-all]')) take(box);
