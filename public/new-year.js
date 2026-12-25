// New Year decorations: a garland under the nav, a Santa hat on the mascot, snow in the hero.
// Seasonal: delete this file, new-year.css and their two lines in index.html to take it all down.

const svg = 'http://www.w3.org/2000/svg';
const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
const colours = ['#ffb347', '#ff5a4a', '#7cc4ff', '#fff1c9'];

function garland(nav) {
    const width = nav.clientWidth;
    const spans = Math.max(3, Math.round(width / 150));
    const step = width / spans;
    const sag = 13;

    const root = document.createElementNS(svg, 'svg');
    root.setAttribute('class', 'ny-garland');
    root.setAttribute('width', width);
    root.setAttribute('height', 40);
    root.setAttribute('aria-hidden', 'true');

    let wire = 'M0 2';
    let bulbs = '';
    let n = 0;
    for (let s = 0; s < spans; s++) {
        const x0 = s * step;
        const x1 = x0 + step;
        wire += ` Q${x0 + step / 2} ${2 + sag * 2} ${x1} 2`;
        const count = Math.max(3, Math.round(step / 30));
        for (let k = 1; k <= count; k++) {
            const t = k / (count + 1);
            const x = x0 + step * t;
            const y = 2 + sag * 2 * 2 * t * (1 - t);
            const tilt = (t - 0.5) * -40;
            const colour = colours[n % colours.length];
            const delay = (Math.random() * 4).toFixed(2);
            const pace = (1.6 + Math.random() * 2.4).toFixed(2);
            bulbs += `<g transform="translate(${x.toFixed(1)} ${y.toFixed(1)}) rotate(${tilt.toFixed(1)})">`
                + `<rect x="-2" y="0" width="4" height="4" rx="1" fill="#2a2a30"/>`
                + `<ellipse class="ny-bulb" cx="0" cy="9.5" rx="3.6" ry="5.6" fill="${colour}" style="color:${colour};animation-delay:-${delay}s;animation-duration:${pace}s"/>`
                + `</g>`;
            n++;
        }
    }
    root.innerHTML = `<path d="${wire}" fill="none" stroke="#2f2f36" stroke-width="1.5"/>${bulbs}`;
    return root;
}

function hang(nav) {
    nav.querySelector('.ny-garland')?.remove();
    nav.append(garland(nav));
}

const hat = `
<svg class="ny-hat" viewBox="0 0 100 90" aria-hidden="true">
  <defs>
    <linearGradient id="ny-velvet" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0" stop-color="#d8392b"/><stop offset=".55" stop-color="#a51f17"/><stop offset="1" stop-color="#5c0d09"/>
    </linearGradient>
    <radialGradient id="ny-fur" cx=".35" cy=".3" r=".9">
      <stop offset="0" stop-color="#fbf7f0"/><stop offset=".7" stop-color="#e2dacd"/><stop offset="1" stop-color="#a99f92"/>
    </radialGradient>
  </defs>
  <path d="M12 68 C18 40 36 14 62 10 C80 8 92 20 92 38 C86 30 78 28 72 33 C64 42 70 58 88 66 Z"
        fill="url(#ny-velvet)" stroke="#140506" stroke-width="2.5" stroke-linejoin="round"/>
  <path d="M17 61 C23 40 38 19 60 14" fill="none" stroke="#f0a24a" stroke-width="1.6" stroke-linecap="round" opacity=".85"/>
  <rect x="5" y="60" width="90" height="20" rx="10" fill="url(#ny-fur)" stroke="#140506" stroke-width="2.5"/>
  <circle class="ny-hat__pompom" cx="91" cy="41" r="9" fill="url(#ny-fur)" stroke="#140506" stroke-width="2.5"/>
</svg>`;

function snow(hero) {
    const layer = document.createElement('div');
    layer.className = 'ny-snow';
    layer.setAttribute('aria-hidden', 'true');
    for (let i = 0; i < 80; i++) {
        const flake = document.createElement('span');
        const size = 1.5 + Math.random() * 3.5;
        flake.style.cssText = `left:${(Math.random() * 100).toFixed(1)}%;width:${size.toFixed(1)}px;height:${size.toFixed(1)}px;`
            + `opacity:${(0.3 + Math.random() * 0.55).toFixed(2)};`
            + `animation-duration:${(9 + Math.random() * 9).toFixed(1)}s,${(3 + Math.random() * 3).toFixed(1)}s;`
            + `animation-delay:-${(Math.random() * 18).toFixed(1)}s,-${(Math.random() * 6).toFixed(1)}s`;
        layer.append(flake);
    }
    hero.append(layer);
}

function decorate() {
    const head = document.querySelector('.mascot__head');
    if (head !== null && head.querySelector('.ny-hat') === null) head.insertAdjacentHTML('beforeend', hat);

    const hero = document.querySelector('.hero');
    if (hero !== null && !still && hero.querySelector('.ny-snow') === null) snow(hero);
}

const nav = document.querySelector('.nav');
hang(nav);
let resizing = 0;
addEventListener('resize', () => {
    clearTimeout(resizing);
    resizing = setTimeout(() => hang(nav), 150);
});

decorate();
new MutationObserver(decorate).observe(document.querySelector('#view'), { childList: true });
