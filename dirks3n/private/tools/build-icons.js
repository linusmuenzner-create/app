/* Entwickler-Werkzeug (nicht auf dem Server nötig): baut public/assets/js/icons.js aus Lucide (ISC).
 * Aufruf: node private/tools/build-icons.js <pfad-zu-lucide-static/icons>
 * Eigene Symbole (Sportarten ohne Lucide-Gegenstück) stehen unten in CUSTOM. */
const fs = require('fs');
const path = require('path');
const dir = process.argv[2];
const MAP = {
  prev: 'chevron-left', next: 'chevron-right', up: 'chevron-up', down: 'chevron-down', refresh: 'refresh-cw', check: 'check', info: 'info', x: 'x',
  plus: 'plus', minus: 'minus', edit: 'pencil', trash: 'trash-2', warn: 'triangle-alert', dash: 'minus', dumbbell: 'dumbbell', bolt: 'zap',
  bars: 'chart-no-axes-column', moon: 'moon', sun: 'sun', heart: 'heart', pulse: 'activity', wave: 'waves', drop: 'droplet', thermo: 'thermometer',
  steps: 'footprints', flame: 'flame', scale: 'weight', calendar: 'calendar', clock: 'clock', timer: 'timer', gauge: 'gauge', watch: 'watch',
  link: 'link', unlink: 'unlink', target: 'target', phone: 'smartphone', camera: 'camera', bowl: 'soup', search: 'search', list: 'list',
  medal: 'medal', spark: 'sparkles', server: 'server', logout: 'log-out', bell: 'bell', chat: 'message-square', user: 'user', habit: 'circle-check',
  play: 'play', pause: 'pause', skip: 'skip-forward', back: 'skip-back', upload: 'upload', download: 'download', trophy: 'trophy', flag: 'flag',
  chart: 'chart-column', book: 'book-open', leaf: 'leaf', snow: 'snowflake', pill: 'pill', lock: 'lock', star: 'star', thumbup: 'thumbs-up',
  thumbdown: 'thumbs-down', home: 'house', undo: 'undo-2', swap: 'arrow-left-right', shield: 'shield', settings: 'settings',
  glove: 'hand-fist', brain: 'brain', grid: 'layout-grid', sliders: 'sliders-horizontal', keyboard: 'keyboard', grip: 'grip-vertical',
  repeat: 'repeat', apple: 'apple', water: 'glass-water', bed: 'bed', smile: 'smile', note: 'notebook-pen', inbox: 'inbox', arrowleft: 'arrow-left',
  menu: 'menu', sidebar: 'panel-left', more: 'ellipsis', pin: 'map-pin', calplus: 'calendar-plus', caldays: 'calendar-days', sunrise: 'sunrise',
  mic: 'mic', body: 'person-standing', bike: 'bike', command: 'command',
};
// Eigene Linien-Symbole im gleichen Stil (24er-Raster, runde Enden)
const CUSTOM = {
  ball: '<circle cx="12" cy="12" r="9"/><path d="m12 7.6 4.2 3-1.6 4.9H9.4l-1.6-4.9z"/><path d="M12 3v4.6M16.2 10.6l4.3-1.4M14.6 15.5l2.7 3.7M9.4 15.5l-2.7 3.7M7.8 10.6 3.5 9.2"/>', // Fußball (Lucide hat nur Volleyball)
  run: '<circle cx="15" cy="4.5" r="2"/><path d="M8 21l3-6 3 2v5"/><path d="M6 12l3-3.5 4 1 3 3.5 3 .5"/><path d="M11 15l-1-6.5"/>',
  stretch: '<circle cx="12" cy="4.5" r="2"/><path d="M4 9.5c3 1 5.5 1.5 8 1.5s5-.5 8-1.5M12 11v4l-4 6M12 15l4 6"/>',
  lotus: '<circle cx="12" cy="5" r="2"/><path d="M12 8v5M6 11l6 2 6-2M4 19c2.5-3 5-4 8-4s5.5 1 8 4M7 19h10"/>',
  walk: '<circle cx="13" cy="4.5" r="2"/><path d="M10 21l2-6 3 2.5V21M8.5 13.5 10 8.5l3.5 1 2 3.5 2.5 1M10 8.5 7 11"/>',
  jump: '<circle cx="12" cy="4" r="2"/><path d="M12 7v6M7 9l5 2 5-2M9 21l3-8 3 8"/><path d="M4 21h4M16 21h4"/>',
  lungs: '<path d="M12 4v8M12 12c-1 1-2 1.5-3 1.5M12 12c1 1 2 1.5 3 1.5"/><path d="M8.5 7C5 8 3 13 3.5 18c.2 1.6 1.8 2.4 3.3 1.8L10 18.5V9.5C10 8 9.5 7 8.5 7zM15.5 7C19 8 21 13 20.5 18c-.2 1.6-1.8 2.4-3.3 1.8L14 18.5V9.5C14 8 14.5 7 15.5 7z"/>',
  tooth: '<path d="M7 4c-2.2 0-3.5 1.8-3 4.5.4 2.2 1.5 3.4 2 6 .4 2.4.8 5.5 2.2 5.5 1.6 0 1.4-4.5 3.8-4.5s2.2 4.5 3.8 4.5c1.4 0 1.8-3.1 2.2-5.5.5-2.6 1.6-3.8 2-6C20.5 5.8 19.2 4 17 4c-2 0-3 1-5 1S9 4 7 4z"/>',
};
let out = '';
for (const [k, n] of Object.entries(MAP)) {
  const svg = fs.readFileSync(path.join(dir, n + '.svg'), 'utf8');
  const inner = svg.replace(/<!--[\s\S]*?-->/g, '').replace(/^[\s\S]*?<svg[^>]*>/, '').replace(/<\/svg>[\s\S]*$/, '').replace(/\s*\n\s*/g, '').replace(/ \/>/g, '/>');
  out += `<symbol id="i-${k}" viewBox="0 0 24 24">${inner}</symbol>`;
}
for (const [k, v] of Object.entries(CUSTOM)) out += `<symbol id="i-${k}" viewBox="0 0 24 24">${v}</symbol>`;
const js = `/* dirks3n – Symbol-Sprite (automatisch erzeugt von private/tools/build-icons.js, nicht von Hand ändern)
 * Linien-Symbole von Lucide (ISC-Lizenz, siehe docs/licenses.md) plus wenige eigene Sport-Symbole. */
(function () {
  'use strict';
  window.D3_ICONS = ${JSON.stringify(Object.keys(MAP).concat(Object.keys(CUSTOM)))};
  var s = ${JSON.stringify(out)};
  var d = document.createElement('div');
  d.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" style="position:absolute;width:0;height:0;overflow:hidden" aria-hidden="true" focusable="false">' + s + '</svg>';
  (document.body || document.documentElement).prepend(d.firstChild);
})();
`;
fs.writeFileSync(path.join(__dirname, '../../public/assets/js/icons.js'), js);
console.log('icons.js:', Object.keys(MAP).length + Object.keys(CUSTOM).length, 'Symbole,', js.length, 'Bytes');
