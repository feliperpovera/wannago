// Arma el plugin de WordPress listo para subir: wordpress/wannago-panel.zip
// Lleva el panel (panel/), la fuente y semilla.json (el contenido actual de contenido/, que se carga al activarlo).
// Uso: npm run plugin
import { cpSync, mkdirSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { PAGINAS } from '../../panel/esquema.js';

const SAL = 'wordpress/build/wannago-panel';
const leer = r => JSON.parse(readFileSync(r, 'utf8'));
const jsons = dir => readdirSync(dir).filter(f => f.endsWith('.json')).map(f => leer(`${dir}/${f}`));
const archivo = f => (f || '').split('/').pop();

rmSync('wordpress/build', { recursive: true, force: true });
mkdirSync(SAL + '/panel', { recursive: true });
mkdirSync(SAL + '/fuentes');
cpSync('wordpress/wannago-panel/wannago-panel.php', SAL + '/wannago-panel.php');
for (const f of ['panel.js', 'esquema.js', 'panel.css', 'logo.svg']) cpSync('panel/' + f, `${SAL}/panel/${f}`);
cpSync('publico/fuentes/montserrat.woff2', SAL + '/fuentes/montserrat.woff2');

// Mismas filas que tenían las tablas de Supabase
const viajes = leer('contenido/viajes.json');
const semilla = {
  paginas: PAGINAS.map(p => ({ id: p.id, contenido: leer(`contenido/paginas/${p.id}.json`) })),
  temporadas: viajes.temporadas.map((t, i) => ({ ...t, id: randomUUID(), orden: i + 1, hasta: t.hasta || null, foto: archivo(t.foto) })),
  cuadros: viajes.colombia.map((c, i) => ({ id: randomUUID(), orden: i + 1, destino: c.destino, aviso: c.aviso || null })),
  destinos: jsons('contenido/destinos').map(d => ({ ...d, publicado: true, foto: archivo(d.foto), foto2: archivo(d.foto2) })),
  blog: jsons('contenido/blog').map(e => ({ publicado: true, ...e, foto: archivo(e.foto) })),
  publicaciones: [], solicitudes: [],
};
writeFileSync(SAL + '/semilla.json', JSON.stringify(semilla));

rmSync('wordpress/wannago-panel.zip', { force: true });
execFileSync('zip', ['-qr', '../wannago-panel.zip', 'wannago-panel'], { cwd: 'wordpress/build' });
console.log(`wordpress/wannago-panel.zip · ${semilla.paginas.length} páginas, ${semilla.destinos.length} destinos, ${semilla.blog.length} entradas, ${semilla.temporadas.length} temporadas`);
