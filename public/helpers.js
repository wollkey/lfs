export function esc(value) {
    return String(value).replace(/[&<>"']/g, (ch) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[ch]));
}

export function filmUrl(slug) {
    return `/films/${encodeURIComponent(slug)}`;
}

export function memberUrl(username) {
    return `/members#${encodeURIComponent(username)}`;
}

export function roundUrl(number) {
    return `/rounds#${number}`;
}

export function roundLink(number) {
    return `<a class="round-link" href="${roundUrl(number)}">Круг ${number}</a>`;
}

// Opens the linked round or member, brings it into view and briefly lights it up.
export function spotlight(el) {
    if (el instanceof HTMLDetailsElement) el.open = true;
    el.scrollIntoView({ block: 'center' });
    el.classList.add('spotlight');
}

export function letterboxdUrl(username) {
    return `https://letterboxd.com/${encodeURIComponent(username)}/`;
}

export function letterboxdLink(username, label = username) {
    return `<a class="lb-link" href="${letterboxdUrl(username)}" target="_blank" rel="noopener">${esc(label)}</a>`;
}

const posterSizes = {
    'poster--sm': {dir: 'w300', loading: 'lazy'},
    'poster--card': {dir: 'w300', loading: 'lazy'},
    'poster--lg': {dir: 'w500', loading: 'eager'},
};

export function posterSrc(slug, dir = 'w500') {
    return `/posters/${dir}/${encodeURIComponent(slug)}.jpg`;
}

export function backdropSrc(slug) {
    return `/posters/backdrops/${encodeURIComponent(slug)}.jpg`;
}

let grainUrl = null;
export function filmGrain() {
    if (grainUrl !== null) return grainUrl;

    const size = 240;
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = size;
    const context = canvas.getContext('2d');
    const image = context.createImageData(size, size);
    for (let i = 0; i < image.data.length; i += 4) {
        const value = 128 + (Math.random() + Math.random() + Math.random() - 1.5) * 44;
        image.data.set([value, value, value - 4, 255], i);
    }
    context.putImageData(image, 0, 0);

    return grainUrl = canvas.toDataURL('image/png');
}

export function dayAndMonth(isoDate) {
    const [y, m, d] = isoDate.split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString('ru-RU', { day: 'numeric', month: 'long' });
}

export function posterImg(film, className = '') {
    const cls = className ? `poster ${className}` : 'poster';
    const {dir, loading} = posterSizes[className] ?? {dir: 'w500', loading: 'lazy'};
    return `
    <img class="${cls}" src="${posterSrc(film.slug, dir)}"
         alt="${esc(film.title)}" width="125" height="187" loading="${loading}" decoding="async">`;
}

const pluralRules = new Intl.PluralRules('ru-RU');

export function plural(n, forms) {
    const category = pluralRules.select(n);
    const index = { one: 0, few: 1, many: 2, other: 2 }[category];
    return forms[index];
}

export function pluralWith(n, forms) {
    return `${n} ${plural(n, forms)}`;
}
