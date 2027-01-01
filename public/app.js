'use strict';
const $ = id => document.getElementById(id);
const form = $('formular'), wahl = $('bilder'), stand = $('stand');
const TEIL = 16 * 320 * 1024;             // 5 MB; Microsoft verlangt Vielfache von 320 KB
const PAUSEN = [2, 5, 10, 20, 30, 60];    // Sekunden zwischen Wiederholungen im Funkloch
const wahltext = $('anzahl').textContent;
const begonnen = new Map();               // Video -> Upload-Kennung, zum Fortsetzen
let laeuft = false, offen = [], auftrag = null, sperre = null;

const istVideo = d => d.type.startsWith('video/') || /\.(mp4|mov|m4v)$/i.test(d.name);
const menge = (b, v) => [b && (b === 1 ? '1 Bild' : `${b} Bilder`), v && (v === 1 ? '1 Video' : `${v} Videos`)].filter(Boolean).join(' und ');
const zaehle = l => menge(l.filter(d => !istVideo(d)).length, l.filter(istVideo).length);
const warte = s => new Promise(ok => setTimeout(ok, s * 1000));

// Name merken, damit man ihn nur einmal tippt
try { $('name').value = localStorage.getItem('name') || ''; } catch {}

wahl.addEventListener('change', () => {
  $('anzahl').textContent = wahl.files.length ? `${zaehle([...wahl.files])} ausgewählt` : wahltext;
});

form.addEventListener('submit', e => {
  e.preventDefault();
  if (!wahl.files.length) { wahl.click(); return; }
  try { localStorage.setItem('name', $('name').value.trim()); } catch {}
  auftrag = { einsatz: new FormData(form).get('einsatz'), name: $('name').value.trim(), neu: [], doppelt: [], ordner: '' };
  offen = [...wahl.files];
  begonnen.clear();
  form.hidden = true;
  stand.hidden = false;
  los();
});

$('nochmal').addEventListener('click', los);
$('weitere').addEventListener('click', () => {
  form.reset();
  try { $('name').value = localStorage.getItem('name') || ''; } catch {}
  $('anzahl').textContent = wahltext;
  stand.hidden = true;
  form.hidden = false;
});
addEventListener('beforeunload', e => { if (laeuft) e.preventDefault(); });

// Fehler haben .text und .nochmal (lohnt sich eine Wiederholung?)
const fehler = (text, nochmal = false) => ({ text, nochmal });

function post(ziel, felder, fortschritt = () => {}) {
  return new Promise((ok, nein) => {
    const d = new FormData();
    for (const [k, v] of Object.entries(felder)) d.append(k, v);
    const x = new XMLHttpRequest();
    x.open('POST', ziel);
    x.setRequestHeader('X-Bilderarchiv', '1');
    x.responseType = 'json';
    x.timeout = 300000;
    x.upload.onprogress = e => fortschritt(e.loaded / e.total);
    x.onload = () => x.status === 200 && x.response ? ok(x.response)
      : nein(fehler(x.response?.fehler || `Serverfehler (${x.status}).`, x.status >= 500));
    x.onerror = () => nein(fehler('Keine Verbindung.', true));
    x.ontimeout = () => nein(fehler('Zeitüberschreitung.', true));
    x.send(d);
  });
}

async function sendeBild(datei, fortschritt) {
  if (datei.size > form.dataset.max * 1048576) throw fehler(`Zu groß (höchstens ${form.dataset.max} MB).`);
  return post('upload.php', { einsatz: auftrag.einsatz, name: auftrag.name, zeit: datei.lastModified, bild: datei }, fortschritt);
}

async function sendeVideo(datei, fortschritt) {
  const max = form.dataset.maxVideo;
  if (datei.size > max * 1048576) throw fehler(max > 0 ? `Zu groß (höchstens ${max} MB).` : 'Videos werden nicht angenommen.');
  const zeit = await aufnahmezeit(datei);
  let r = null, ab = 0, fehlversuche = 0, nachsehen = begonnen.has(datei);
  while (!r || ab < datei.size) {
    try {
      const upload = begonnen.get(datei), standAbfrage = Boolean(upload && nachsehen);
      if (standAbfrage) {
        r = await post('video.php', { aktion: 'stand', upload });   // was ist schon angekommen?
        nachsehen = false;
      } else {
        const teil = datei.slice(ab, ab + TEIL);
        const f = t => fortschritt((ab + t * teil.size) / datei.size);
        r = upload
          ? await post('video.php', { aktion: 'teil', upload, ab, teil }, f)
          : await post('video.php', { aktion: 'start', einsatz: auftrag.einsatz, name: auftrag.name, zeit, groesse: datei.size, teil }, f);
        if (r.upload) begonnen.set(datei, r.upload);
      }
      const voran = r.weiter > ab;
      ab = r.weiter;
      if (voran) fehlversuche = 0;
      else if (ab < datei.size && !standAbfrage) throw fehler('Das Archiv nimmt das Video gerade nicht an.', true);
      fortschritt(ab / datei.size);
    } catch (e) {
      if (!e.nochmal) { begonnen.delete(datei); throw e; }
      if (fehlversuche >= PAUSEN.length) throw e;    // „nochmal senden“ macht an derselben Stelle weiter
      await warte(PAUSEN[fehlversuche++]);
      nachsehen = true;
    }
  }
  return r;
}

// Aufnahmezeit aus dem Videokopf (moov/mvhd). Nicht lesbar: Dateidatum.
async function aufnahmezeit(datei) {
  try {
    const lies = async (ab, n) => new DataView(await datei.slice(ab, ab + n).arrayBuffer());
    const typ = (v, p) => String.fromCharCode(...[4, 5, 6, 7].map(i => v.getUint8(p + i)));
    for (let p = 0, i = 0; p + 16 <= datei.size && i < 50; i++) {
      const k = await lies(p, 16);
      let n = k.getUint32(0);
      if (n === 1) n = Number(k.getBigUint64(8));
      if (typ(k, 0) === 'moov') {
        const m = await lies(p + 8, 32);
        if (typ(m, 0) !== 'mvhd') break;
        const s = m.getUint8(8) === 1 ? Number(m.getBigUint64(12)) : m.getUint32(12);
        const ms = (s - 2082844800) * 1000;          // Zählung ab 1904
        if (ms > Date.UTC(2010) && ms < Date.now() + 864e5) return Math.min(ms, datei.lastModified || ms);
        break;
      }
      if (n < 8) break;
      p += n;
    }
  } catch {}
  return datei.lastModified;
}

async function los() {
  const liste = offen, probleme = [];
  const gesamt = liste.reduce((s, d) => s + d.size, 0) || 1;
  let fertig = 0;
  offen = [];
  laeuft = true;
  $('nochmal').hidden = $('weitere').hidden = true;
  $('balken').hidden = false;
  $('balken').value = 0;
  $('probleme').replaceChildren();
  try { sperre = await navigator.wakeLock?.request('screen'); } catch {}   // Bildschirm an lassen
  for (const [i, datei] of liste.entries()) {
    const video = istVideo(datei);
    $('text').textContent = `${video ? 'Video' : 'Bild'} ${i + 1} von ${liste.length} wird hochgeladen${video ? '. Bitte die Seite offen lassen.' : ''}`;
    try {
      const r = await (video ? sendeVideo : sendeBild)(datei, t => { $('balken').value = (fertig + t * datei.size) / gesamt; });
      auftrag[r.neu ? 'neu' : 'doppelt'].push(datei);
      auftrag.ordner = r.ordner;
    } catch (e) {
      offen.push(datei);
      probleme.push(`${datei.name}: ${e.text || 'Die Datei lässt sich nicht lesen.'}`);
    }
    fertig += datei.size;
    $('balken').value = fertig / gesamt;
  }
  laeuft = false;
  sperre?.release().catch(() => {});
  $('balken').hidden = true;
  const teile = [];
  if (auftrag.neu.length) teile.push(`${zaehle(auftrag.neu)} unter ${auftrag.ordner} gespeichert.`);
  if (auftrag.doppelt.length) teile.push(`${zaehle(auftrag.doppelt)} schon vorhanden.`);
  if (offen.length) teile.push(`${zaehle(offen)} nicht übertragen.`);
  else teile.push('Danke!');
  $('text').textContent = teile.join(' ');
  $('probleme').replaceChildren(...probleme.map(t => Object.assign(document.createElement('li'), { textContent: t })));
  $('nochmal').hidden = !offen.length;
  $('weitere').hidden = false;
}
