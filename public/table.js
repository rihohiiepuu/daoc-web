const compare = new Intl.Collator('en', {numeric: true, sensitivity: 'base'});
function prepare(tools) {
    const input = tools.querySelector('input');
    const output = tools.querySelector('output');
    const table = tools.nextElementSibling.querySelector('table');
    const body = table.tBodies[0];
    const rows = Array.from(body.rows, row => {
        const cells = Array.from(row.cells, cell => cell.textContent);
        return {row, cells, text: cells.join(' ').toLowerCase()};
    });
    function filter() {
        const terms = input.value.toLowerCase().trim().split(/\s+/);
        let count = 0;
        for (const item of rows) {
            item.row.hidden = !terms.every(term => item.text.includes(term));
            if (!item.row.hidden) count++;
        }
        output.textContent = count + ' of ' + rows.length;
    }
    input.addEventListener('input', filter);
    filter();
    const headers = Array.from(table.tHead.rows[0].cells);
    headers.forEach((th, i) => {
        const button = document.createElement('button');
        button.textContent = th.textContent;
        th.replaceChildren(button);
        button.onclick = () => {
            const asc = th.getAttribute('aria-sort') !== 'ascending';
            for (const header of headers) header.removeAttribute('aria-sort');
            th.setAttribute('aria-sort', asc ? 'ascending' : 'descending');
            const value = item => item.cells[i].replaceAll(',', '');
            const numeric = rows.every(item => /^-?\d+$/.test(value(item)));
            rows.sort((a,b) => {
                const order = numeric ? Number(value(a)) - Number(value(b)) : compare.compare(value(a), value(b));
                return order * (asc ? 1 : -1);
            });
            body.replaceChildren(...rows.map(item => item.row));
        };
    });
}

document.querySelectorAll('.tools').forEach(prepare);
const live = document.getElementById('live');
async function refreshLive() {
    try {
        const response = await fetch('/?page=live', {cache:'no-store', signal:AbortSignal.timeout(8000)});
        if (!response.ok) throw new Error();
        const next = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('live');
        if (!next) throw new Error();
        // Keep filters, focus, sort direction and scroll position across polls.
        const old = new Map(Array.from(live.querySelectorAll('.tools'), tools =>
            [tools.nextElementSibling.querySelector('th').textContent, tools]));
        const restore = [];
        for (const tools of next.querySelectorAll('.tools')) {
            const panel = tools.nextElementSibling;
            const prev = old.get(panel.querySelector('th').textContent);
            prepare(tools);
            if (!prev) continue;
            const input = tools.querySelector('input');
            const prior = prev.querySelector('input');
            input.value = prior.value;
            input.dispatchEvent(new Event('input'));
            const sorted = prev.nextElementSibling.querySelector('[aria-sort]');
            if (sorted) {
                const button = panel.querySelectorAll('button')[sorted.cellIndex];
                button.click();
                if (sorted.getAttribute('aria-sort') === 'descending') button.click();
            }
            const {scrollTop, scrollLeft} = prev.nextElementSibling;
            const selected = document.activeElement === prior;
            const {selectionStart, selectionEnd} = prior;
            restore.push(() => {
                panel.scrollTop = scrollTop;
                panel.scrollLeft = scrollLeft;
                if (selected) {
                    input.focus({preventScroll:true});
                    input.setSelectionRange(selectionStart, selectionEnd);
                }
            });
        }
        live.replaceChildren(...next.childNodes);
        restore.forEach(fn => fn());
    } catch {
        live.textContent = 'Connection lost. Retrying in 10 seconds…';
    } finally {
        setTimeout(refreshLive, 10000);
    }
}
if (live) setTimeout(refreshLive, 10000);
