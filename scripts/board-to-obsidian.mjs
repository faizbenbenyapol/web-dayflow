#!/usr/bin/env node
// Mirrors the project board into an Obsidian vault folder.
//
//   node scripts/board-to-obsidian.mjs "<vault>/DayFlow"
//   (or set DAYFLOW_OBSIDIAN_DIR and run without an argument)
//
// Source of truth is docs/board.content.json, the same file the Excalidraw
// board is built from, so the two never tell different stories. Only the notes
// this script names are overwritten; notes the owner adds by hand are left
// alone. Exits 1 if any [[wiki link]] in the folder points at a missing note.
import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const repo = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const out = process.argv[2] || process.env.DAYFLOW_OBSIDIAN_DIR;
if (!out) {
  console.error('usage: node scripts/board-to-obsidian.mjs <vault folder>  (or set DAYFLOW_OBSIDIAN_DIR)');
  process.exit(2);
}
const b = JSON.parse(fs.readFileSync(path.join(repo, 'docs/board.content.json'), 'utf8'));
const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Asia/Bangkok' });
const HUB = '00 ภาพรวม DayFlow';

/** หัวไฟล์: frontmatter + ป้ายบอกว่าแก้ที่ไหน */
const head = (title, tags = []) => [
  '---',
  `tags: [dayflow${tags.map(t => ', ' + t).join('')}]`,
  `synced: ${today}`,
  'source: docs/board.content.json',
  '---',
  `# ${title}`,
  '',
  `> [!info] สร้างจากบอร์ดของโปรเจกต์ · กลับไป [[${HUB}]]`,
  '> แก้ที่ `docs/board.content.json` ใน repo แล้วซิงก์ใหม่ ถ้าแก้ในโน้ตนี้ตรง ๆ รอบหน้าจะถูกเขียนทับ',
  '', '',
].join('\n');

const cell = s => String(s ?? '').replace(/</g, '&lt;').replace(/\|/g, '\\|').replace(/\[\[/g, '\\[\\[').replace(/\n/g, '<br>');
const table = (header, rows) =>
  [`| ${header.map(cell).join(' | ')} |`, `| ${header.map(() => '---').join(' | ')} |`,
   ...rows.map(r => `| ${r.map(cell).join(' | ')} |`)].join('\n');
/** การ์ดหนึ่งใบ: หัวตัวหนา + บรรทัดย่อย + อ้างอิง */
const card = (c, mark = '-') =>
  [`${mark} **${c.title}**`, ...(c.lines || []).map(l => `    - ${l}`), c.ref ? `    - <small>${c.ref}</small>` : '']
    .filter(Boolean).join('\n');

const notes = {};
const n = b.now;

notes['01 ตอนนี้กำลังทำ'] = head('ตอนนี้กำลังทำอะไร', ['now']) + [
  `## ${n.headline}`, '', `**เป้าหมาย:** ${n.goal}`, '', `**สถานะ:** ${n.context}`, '',
  `**ความคืบหน้า:** ${n.progress.done}/${n.progress.total} ขั้น`, '',
  '## ✅ เสร็จแล้ว', n.done.map(c => card(c)).join('\n'), '',
  '## ⏳ ถัดไป', n.next.length ? n.next.map(c => card(c)).join('\n') : '_ไม่มี_', '',
  '## ⬜ ยังไม่เริ่ม', n.later.length ? n.later.map(c => card(c)).join('\n') : '_ไม่มี_', '',
].join('\n');

notes['02 รอคุณตัดสิน'] = head('รอคุณตัดสิน', ['decision']) + [
  'ตอบได้ที่บอร์ดหลัก หรือบอก AI ในแชท ข้อที่ยังไม่ตอบ AI ทำตามบรรทัด "ถ้ายังไม่ตอบ"', '',
  ...b.ask.map(a => [
    `> [!question] ${a.title}`, ...a.lines.map(l => `> - ${l}`),
    '>', `> **คำตอบ:** ${a.answer || '_ยังไม่ตอบ_'}`, '',
  ].join('\n')),
].join('\n');

notes['03 ตกลงกันแล้ว'] = head('ตกลงกันแล้ว', ['decision']) +
  b.agreed.map(c => card(c)).join('\n') + '\n\nฉบับเต็มพร้อมเอกสารอ้างอิง: [[ฌ การตัดสินใจฉบับเต็ม]]\n';

notes['04 แบ่งงานกัน'] = head('แบ่งงานกันแบบนี้', ['roles']) + [
  '## คุณ (เจ้าของ)', ...b.roles.you.map(l => `- ${l}`), '',
  '## AI', ...b.roles.ai.map(l => `- ${l}`), '',
].join('\n');

// แผนภาพ Mermaid: แถวบนเป็นทางของคำขอ แถวล่างเป็นงานเบื้องหลังและระบบภายนอก
const [top, bottom] = b.system.rows;
const label = it => `"<b>${it.title}</b><br>${(it.lines || []).join('<br>')}"`.replace(/[()]/g, ' ');
const mm = ['```mermaid', 'flowchart LR'];
top.items.forEach((it, i) => mm.push(`  T${i}[${label(it)}]`));
top.items.slice(1).forEach((_, i) => mm.push(`  T${i} --> T${i + 1}`));
bottom.items.forEach((it, i) => {
  mm.push(`  B${i}[${label(it)}]`);
  mm.push(it.external ? `  T2 -.- B${i}` : `  B${i} --> T3`);
  if (it.external) mm.push(`  class B${i} ext`);
});
mm.push('  classDef ext stroke-dasharray: 5 5', '```');
notes['05 ระบบในภาพเดียว'] = head('ระบบในภาพเดียว', ['system']) + [
  mm.join('\n'), '', `> [!note] ${b.system.note}`, '',
  '## รายละเอียดแต่ละส่วน',
  ...[...top.items, ...bottom.items].map(it =>
    card({ ...it, ref: it.ref?.replace(/ภาคผนวก (\S)/, (_, k) => {
      const a = b.appendix.find(x => x.key === k);
      return a ? `[[${a.key} ${a.title}|ภาคผนวก ${k}]]` : _;
    }) })),
  '',
].join('\n');

notes['06 คำศัพท์'] = head('คำที่เราใช้ตรงกัน', ['glossary']) +
  table(['คำ', 'ความหมาย', 'ภาษาอังกฤษ'], b.glossary) + '\n\nคำศัพท์ระดับโค้ด: [[ช คำศัพท์เต็ม ↔ ชื่อในโค้ด]]\n';

notes['07 ประวัติและบันทึก'] = head('ทางที่ผ่านมา และบันทึก', ['history']) + [
  `## เส้นเวลา ${b.historyYear}`,
  ...b.history.map(h => `- **${h.title}** — ${h.line}${h.current ? ' ⬅ ล่าสุด' : ''}`), '',
  '## บันทึกการเปลี่ยนแปลง (ใหม่อยู่บน)', ...b.log.map(l => `- ${l}`), '',
].join('\n');

// git log ล่าสุด เพื่อให้เห็นว่าโค้ดจริงไปถึงไหน (ข้อมูลระดับโค้ด จึงแยกโน้ต)
const gitLog = execSync('git log -25 --no-merges --date=short --format="%ad|%h|%s"', { cwd: repo, encoding: 'utf8' })
  .trim().split('\n').map(l => l.split('|'));
notes['08 commit ล่าสุด'] = head('commit ล่าสุดบน main', ['git']) +
  table(['วันที่', 'commit', 'หัวข้อ'], gitLog.map(([d, h, s]) => [d, '`' + h + '`', s.replace(/\|/g, '/')])) + '\n';

// ภาคผนวก: ไฟล์ละหัวข้อ
const app = {};
for (const a of b.appendix) {
  let body;
  if (a.type === 'table') body = table(a.header, a.rows);
  else if (a.type === 'flow') body = a.items.map((it, i) => card(it, `${i + 1}.`)).join('\n');
  else body = Array.isArray(a.text) ? a.text.join('\n') : a.text;
  if (a.highlight?.length) body += `\n\n> [!tip] ส่วนที่ขั้นล่าสุดแตะ\n> ${a.highlight.join(' · ')}`;
  app[`${a.key} ${a.title}`] = head(`ภาคผนวก ${a.key} · ${a.title}`, ['appendix']) + body + '\n';
}

notes[HUB] = [
  '---', 'tags: [dayflow, hub]', `synced: ${today}`, 'aliases: [DayFlow]', '---',
  '# DayFlow · ภาพรวมโปรเจกต์', '',
  'แอปวางแผนชีวิตและงานแบบสมุด (PHP 8 MVC + MariaDB) ทดสอบที่ http://localhost:8080', '',
  `> [!abstract] ตอนนี้: ${n.headline} · ${n.progress.done}/${n.progress.total} ขั้น`,
  `> ${n.context}`, '',
  `> [!warning] รอคุณตัดสิน ${b.ask.length} ข้อ → [[02 รอคุณตัดสิน]]`,
  ...b.ask.map(a => `> - ${a.title}`), '',
  '## ครึ่งบน: ภาษาคน',
  ...Object.keys(notes).filter(k => k !== HUB).map(k => `- [[${k}]]`), '',
  '## ครึ่งล่าง: ภาคผนวกระดับโค้ด',
  ...Object.keys(app).map(k => `- [[${k}]]`), '',
  '## ที่อยู่ของจริง',
  '- บอร์ดหลัก: Excalidraw ที่ draw.benyapol.com (ลิงก์แก้ไขอยู่ใน `docs/board.local.md` ในเครื่อง)',
  `- repo: \`${repo}\``,
  '- ต้นฉบับเนื้อหาโน้ตชุดนี้: `docs/board.content.json` · ซิงก์ใหม่: `node scripts/board-to-obsidian.mjs <โฟลเดอร์นี้>`', '',
  `<small>ซิงก์ล่าสุด ${today}</small>`, '',
].join('\n');

fs.mkdirSync(path.join(out, 'ภาคผนวก'), { recursive: true });
for (const [k, v] of Object.entries(notes)) fs.writeFileSync(path.join(out, k + '.md'), v);
for (const [k, v] of Object.entries(app)) fs.writeFileSync(path.join(out, 'ภาคผนวก', k + '.md'), v);
console.log(`wrote ${Object.keys(notes).length} notes + ${Object.keys(app).length} appendix notes to ${out}`);

/** Every unescaped [[link]] in the folder must name a note that exists (Obsidian resolves by file name). */
function checkLinks(root) {
  const files = [];
  (function walk(d) {
    for (const f of fs.readdirSync(d, { withFileTypes: true })) {
      if (f.name.startsWith('.')) continue;
      const q = path.join(d, f.name);
      if (f.isDirectory()) walk(q); else if (f.name.endsWith('.md')) files.push(q);
    }
  })(root);
  const names = new Set(files.map(f => path.basename(f, '.md')));
  let missing = 0;
  for (const f of files) {
    for (const m of fs.readFileSync(f, 'utf8').matchAll(/(?<!\\)\[\[([^\]|#]+)/g)) {
      if (!names.has(m[1])) { missing++; console.error(`missing link [[${m[1]}]] in ${path.relative(root, f)}`); }
    }
  }
  return missing;
}
if (checkLinks(out)) process.exit(1);
