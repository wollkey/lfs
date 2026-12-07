import { esc } from '../helpers.js';

function link(label, href) {
    if (!/^(https?:\/\/|\/)/.test(href)) return label;
    const external = href.startsWith('http') ? ' target="_blank" rel="noopener"' : '';
    return `<a href="${href}"${external}>${label}</a>`;
}

function inline(text) {
    return esc(text)
        .replace(/`([^`]+)`/g, '<code>$1</code>')
        .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
        .replace(/\*(.+?)\*/g, '<em>$1</em>')
        .replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (_, label, href) => link(label, href));
}

// The subset of Markdown the rules use: headings, paragraphs, lists, quotes and fenced blocks.
function markdown(source) {
    const lines = source.replace(/\r\n?/g, '\n').split('\n');
    const html = [];
    let i = 0;

    const collect = (pattern) => {
        const items = [];
        while (i < lines.length && pattern.test(lines[i])) {
            items.push(lines[i].replace(pattern, ''));
            i++;
        }
        return items;
    };

    while (i < lines.length) {
        const line = lines[i];

        if (line.trim() === '') {
            i++;
        } else if (line.startsWith('```')) {
            const code = [];
            for (i++; i < lines.length && !lines[i].startsWith('```'); i++) code.push(lines[i]);
            i++;
            html.push(`<pre><code>${esc(code.join('\n'))}</code></pre>`);
        } else if (/^#{1,3}\s/.test(line)) {
            const level = line.indexOf(' ');
            html.push(`<h${level}>${inline(line.slice(level + 1).trim())}</h${level}>`);
            i++;
        } else if (/^[-*]\s/.test(line)) {
            const items = collect(/^[-*]\s+/).map((item) => `<li>${inline(item)}</li>`).join('');
            html.push(`<ul>${items}</ul>`);
        } else if (/^\d+\.\s/.test(line)) {
            const items = collect(/^\d+\.\s+/).map((item) => `<li>${inline(item)}</li>`).join('');
            html.push(`<ol>${items}</ol>`);
        } else if (line.startsWith('>')) {
            html.push(`<blockquote><p>${inline(collect(/^>\s?/).join(' '))}</p></blockquote>`);
        } else {
            const text = [];
            while (i < lines.length && lines[i].trim() !== '' && !/^(#{1,3}\s|[-*]\s|\d+\.\s|>|```)/.test(lines[i])) {
                text.push(lines[i].trim());
                i++;
            }
            html.push(`<p>${inline(text.join(' '))}</p>`);
        }
    }

    return html.join('\n');
}

export async function render(root) {
    const response = await fetch('/rules.md', { cache: 'no-cache' });
    if (!response.ok) throw new Error(`Статус ${response.status}`);
    root.innerHTML = `<article class="rules">${markdown(await response.text())}</article>`;
}
