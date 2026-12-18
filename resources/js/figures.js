const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
const amount = text => text.match(/^[+−-]?(?:£-?)?\d[\d,]*(?:\.\d+)?%?/)?.[0];
const numeric = text => Number(text.replace('−', '-').replace(/[£,%]/g, ''));

function readFigure(figure) {
    const text = amount(figure.textContent.trim());
    if (!text) return null;
    // Shortfalls can show an absolute amount next to a label. Compare signed balances.
    return { text, value: Number(figure.dataset.figureValue ?? numeric(text)) };
}

function finishRoll(reel) {
    const parent = reel.parentElement;
    if (!parent) return;
    reel.replaceWith(reel.textContent);
    parent.normalize();
}

// Only the decoration rolls. The real text stays selectable and exposes the
// final value to screen readers throughout the transition.
function roll({ node, previous, next, direction }) {
    const oldDigits = previous.replace(/\D/g, '');
    const newDigits = next.replace(/\D/g, '');
    // A sign change or a drop from £500.00 to £0.00 can leave every
    // remaining digit identical. Roll them together in that case.
    const rollAll = oldDigits.endsWith(newDigits);
    let index = oldDigits.length - newDigits.length;
    const reel = document.createElement('span');
    reel.className = 'figure-roll';
    const value = document.createElement('span');
    value.textContent = next;
    const display = document.createElement('span');
    display.setAttribute('aria-hidden', 'true');
    reel.append(value, display);

    // Match columns from the pennies upwards, even across a thousands separator.
    for (const character of next) {
        const column = document.createElement('span');
        column.dataset.current = character;
        display.append(column);
        if (!/\d/.test(character)) continue;
        const before = oldDigits[index++] ?? '';
        if (before === character && !rollAll) continue;
        column.dataset.previous = before;
        column.style.setProperty('--offset', `${direction * 100}%`);
        column.style.animationDelay = `${Math.min(oldDigits.length - index, 6) * 12}ms`;
    }

    const text = node.textContent;
    const start = text.indexOf(next);
    node.replaceWith(text.slice(0, start), reel, text.slice(start + next.length));
    return reel;
}

export function installFigureMotion(Livewire) {
    const snapshots = new WeakMap();
    Livewire.hook('morph', ({ el }) => {
        // Restore the original text nodes before Livewire diffs a rapid second update.
        el.querySelectorAll('.figure-roll').forEach(finishRoll);
        if (reducedMotion.matches) return;
        const values = new Map();
        for (const figure of el.querySelectorAll('[data-figure]')) {
            values.set(figure.dataset.figure, readFigure(figure));
        }
        snapshots.set(el, values);
    });

    Livewire.hook('morphed', ({ el }) => {
        const values = snapshots.get(el);
        snapshots.delete(el);
        if (!values?.size || reducedMotion.matches) return;

        // Measure before writing, leaving wrapped or hidden figures alone.
        const changes = [];
        const range = document.createRange();
        for (const figure of el.querySelectorAll('[data-figure]')) {
            const previous = values.get(figure.dataset.figure);
            const next = readFigure(figure);
            if (!previous || !next || previous.value === next.value || figure.childElementCount) continue;
            const node = [...figure.childNodes].find(child => child.nodeType === Node.TEXT_NODE && child.data.includes(next.text));
            if (!node) continue;
            range.selectNodeContents(node);
            if (range.getClientRects().length !== 1) continue;
            changes.push({
                node,
                previous: previous.text,
                next: next.text,
                direction: next.value > previous.value ? 1 : -1,
            });
        }
        for (const reel of changes.map(roll)) {
            const animations = reel.getAnimations({ subtree: true });
            Promise.allSettled(animations.map(animation => animation.finished)).then(() => finishRoll(reel));
        }
    });
}
