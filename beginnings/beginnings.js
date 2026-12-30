/* Early beginnings (/early-beginnings/): the line between two pictures moves, and the lists show one at a time, picked
   from their drawing. Without this the page shows both halves and every note. */
const make = (tag, props = {}, ...kids) => { const el = Object.assign(document.createElement(tag), props); el.append(...kids); return el; };

for (const box of document.querySelectorAll('.bg-frames')) {
  const range = make('input', { type: 'range', min: 0, max: 100, value: 50, step: 1 });
  range.setAttribute('aria-label', `${box.querySelector('.l').textContent} or ${box.querySelector('.r').textContent.toLowerCase()}: ${box.querySelector('.now').alt}`);
  const set = () => { box.style.setProperty('--cut', `${range.value}%`); box.querySelector('.l').hidden = range.value < 16; box.querySelector('.r').hidden = range.value > 84; };
  range.addEventListener('input', set);
  box.append(make('i', { className: 'bg-grip' }), range);
}

/** One at a time: `list`'s children, each opened by its links in `scene`. An old note's address opens it. */
function oneAtATime(list, scene, what) {
  const items = [...list.children];
  const links = scene ? [...scene.querySelectorAll('a')] : [];
  let at = 0;
  const count = make('span');
  count.setAttribute('aria-live', 'polite');
  const show = (i, slide = true) => {
    at = (i + items.length) % items.length;
    items.forEach((el, k) => el.classList.toggle('on', k === at));
    links.forEach((el, k) => { el.classList.toggle('on', k === at); if (k === at) el.setAttribute('aria-current', 'true'); else el.removeAttribute('aria-current'); });
    count.textContent = `${at + 1} of ${items.length}`;
    if (slide && scene && scene.scrollWidth > scene.clientWidth) {
      const a = links[at].getBoundingClientRect(); const s = scene.getBoundingClientRect();
      scene.scrollBy({ left: a.left + a.width / 2 - s.left - s.width / 2, behavior: 'smooth' });
    }
  };
  list.classList.add('one');
  links.forEach((el, k) => {
    el.setAttribute('aria-label', items[k].querySelector('h3').textContent);
    el.addEventListener('click', (e) => { e.preventDefault(); show(k); });
  });
  if (scene) {
    const step = (d, text) => make('button', { type: 'button', textContent: text, onclick: () => show(at + d) });
    list.after(make('div', { className: 'bg-step' }, step(-1, `Earlier ${what}`), step(1, `Next ${what}`), count));
  }
  show(0, false);
  const open = () => {
    const k = items.findIndex((el) => el.id && el.id === location.hash.slice(1));
    if (k < 0) return;
    show(k);
    if (scene) list.style.setProperty('--up', `${scene.offsetHeight + 110}px`); // the drawing stays in view above the note, whoever scrolls: this or the browser
    items[k].scrollIntoView();
  };
  open();
  addEventListener('hashchange', open);
  return show;
}

const sky = document.querySelector('.bg-sky');
if (sky) oneAtATime(sky.querySelector('ol'), sky.querySelector('.bg-scene'), 'note');
const bloom = document.querySelector('.bg-bloom');
if (bloom) oneAtATime(bloom.querySelector('ol'), bloom.querySelector('.bg-scene'), 'day');

const reel = document.querySelector('.bg-reel');
if (reel) {
  const tabs = [...reel.children].map((shot, k) => make('button', { type: 'button', textContent: shot.querySelector('b').textContent.replace(/\.$/, ''), onclick: () => pick(k) }));
  const show = oneAtATime(reel, null, '');
  function pick(k) { show(k); tabs.forEach((t, i) => t.setAttribute('aria-pressed', String(i === k))); }
  reel.before(make('div', { className: 'bg-tabs' }, ...tabs));
  pick(0);
  // The other versions are ready before they are asked for, so the street stays still as it changes.
  const near = new IntersectionObserver(([e]) => { if (e.isIntersecting) { near.disconnect(); reel.querySelectorAll('img').forEach((img) => { img.loading = 'eager'; }); } }, { rootMargin: '600px' });
  near.observe(reel);
}
