/*
 * QR code as SVG, drawn with OPNsense's own generator (/ui/js/qrcode.js, Kazuhiko Arase, MIT; the
 * same file OPNsense's user page uses). Nothing is loaded from outside the router. Built with
 * createElementNS only (never markup from data).
 */
const NS = 'http://www.w3.org/2000/svg';
let lib = null;

function load() {
    if (window.qrcode) {
        return Promise.resolve(window.qrcode);
    }
    if (!lib) {
        lib = new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = '/ui/js/qrcode.js';
            s.onload = () => (window.qrcode ? resolve(window.qrcode) : reject(new Error('no qrcode')));
            s.onerror = () => { lib = null; reject(new Error('no qrcode')); };
            document.head.append(s);
        });
    }
    return lib;
}

/** an <svg> of the text, or null when the generator is not there (the text key is shown anyway) */
export async function qrSvg(text, size = 200) {
    let qrcode;
    try {
        qrcode = await load();
    } catch (e) {
        return null;
    }
    const q = qrcode(0, 'M');
    q.addData(text);
    q.make();
    const n = q.getModuleCount();
    const quiet = 4;
    const svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', `0 0 ${n + quiet * 2} ${n + quiet * 2}`);
    svg.setAttribute('width', String(size));
    svg.setAttribute('height', String(size));
    svg.setAttribute('class', 'cw-qr');
    svg.setAttribute('role', 'img');
    const bg = document.createElementNS(NS, 'rect');
    bg.setAttribute('width', '100%');
    bg.setAttribute('height', '100%');
    bg.setAttribute('fill', '#fff');
    svg.append(bg);
    let d = '';
    for (let r = 0; r < n; r++) {
        for (let c = 0; c < n; c++) {
            if (q.isDark(r, c)) {
                d += `M${c + quiet} ${r + quiet}h1v1h-1z`;
            }
        }
    }
    const path = document.createElementNS(NS, 'path');
    path.setAttribute('d', d);
    path.setAttribute('fill', '#000');
    svg.append(path);
    return svg;
}
