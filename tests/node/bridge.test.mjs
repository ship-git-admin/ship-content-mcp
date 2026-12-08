// 中継プログラムの試験：node --test tests/node/
// 模擬サーバー相手に、トークンでの初期化・セッション・ツール一覧・通知・終了、Basic 認証、分かる言葉の誤り、手元の写真の送信を確かめる。

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { spawnSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { copyFileSync, mkdirSync, mkdtempSync, readFileSync, realpathSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { Bridge, loadConfig, probe, checkLocalImage, sniffImage, LOCAL_UPLOAD_TOOL } from '../../bridge/ship-content-mcp-bridge.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const bridgeFile = join(here, '..', '..', 'bridge', 'ship-content-mcp-bridge.mjs');
const fixtures = join(here, '..', 'fixtures');
const TOKEN = 'smcp_k0123456789abcdef_' + 'A'.repeat(42) + 'b';
const BASIC = 'Basic ' + Buffer.from('gate:pw').toString('base64');

// ---- 模擬サーバー ------------------------------------------------------------

function startMock({ mode = 'normal', chunkSize = 300, existing = '' } = {}) {
  const uploads = new Map();
  const log = [];
  const sessions = new Set();
  const server = createServer((req, res) => {
    const chunks = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
      const body = Buffer.concat(chunks);
      const h = (n) => req.headers[n.toLowerCase()] || '';
      log.push({ method: req.method, auth: h('Authorization'), token: h('X-Ship-MCP-Token'), session: h('Mcp-Session-Id'), body: body.toString() });
      const reply = (status, obj, extra = {}) => {
        res.writeHead(status, { 'Content-Type': 'application/json', ...extra });
        res.end(obj === null ? '' : JSON.stringify(obj));
      };
      if (mode === 'basic401') {
        res.writeHead(401, { 'WWW-Authenticate': 'Basic realm="x"', 'Content-Type': 'text/html' });
        return res.end('<html>401</html>');
      }
      if (mode === 'redirect') {
        res.writeHead(301, { Location: 'https://example.invalid/' });
        return res.end();
      }
      if (h('X-Ship-MCP-Token') !== TOKEN) return reply(401, { code: 'ship_content_mcp_auth', message: '認証に失敗しました（MCP-002）', data: { status: 401 } });
      if (req.method === 'DELETE') {
        sessions.delete(h('Mcp-Session-Id'));
        return reply(200, null);
      }
      const msg = JSON.parse(body.toString());
      if (msg.method === 'initialize') {
        const sid = 'sess-' + randomBytes(4).toString('hex');
        sessions.add(sid);
        return reply(200, { jsonrpc: '2.0', id: msg.id, result: { protocolVersion: msg.params.protocolVersion, serverInfo: { name: 'Mock', version: '1' }, capabilities: { tools: {} } } }, { 'Mcp-Session-Id': sid });
      }
      if (!sessions.has(h('Mcp-Session-Id'))) return reply(400, { jsonrpc: '2.0', id: msg.id ?? null, error: { code: -32600, message: 'Missing Mcp-Session-Id header' } });
      if (msg.id === undefined) return reply(202, null);
      if (msg.method === 'tools/list') return reply(200, { jsonrpc: '2.0', id: msg.id, result: { tools: [{ name: 'ship-content-list-post-types' }, { name: 'ship-content-prepare-upload' }] } });
      if (msg.method === 'tools/call') {
        const ok = (data) => reply(200, { jsonrpc: '2.0', id: msg.id, result: { content: [{ type: 'text', text: JSON.stringify({ ok: true, data }) }], structuredContent: { ok: true, data, warnings: ['公開の注意'] } } });
        const ng = (text) => reply(200, { jsonrpc: '2.0', id: msg.id, result: { isError: true, content: [{ type: 'text', text }] } });
        const a = msg.params.arguments;
        if (msg.params.name === 'ship-content-prepare-upload') {
          if (existing && a.sha256 === existing) return ok({ already_uploaded: true, attachment_id: 777 });
          const id = randomBytes(16).toString('hex');
          uploads.set(id, { a, parts: [] });
          return ok({ already_uploaded: false, upload_session_id: id, chunk_size: chunkSize, chunks: Math.ceil(a.size_bytes / chunkSize) });
        }
        if (msg.params.name === 'ship-content-upload-chunk') {
          const u = uploads.get(a.upload_session_id);
          const raw = Buffer.from(a.content_base64, 'base64');
          if (!u || createHash('sha256').update(raw).digest('hex') !== a.chunk_sha256) return ng('{"ok":false,"error":{"code":"MEDIA-001"}}');
          u.parts[a.index] = raw;
          return ok({ received: u.parts.filter(Boolean).length });
        }
        if (msg.params.name === 'ship-content-finish-upload') {
          const u = uploads.get(a.upload_session_id);
          const all = Buffer.concat(u.parts);
          if (createHash('sha256').update(all).digest('hex') !== u.a.sha256) return ng('{"ok":false,"error":{"code":"MEDIA-001","message":"hash"}}');
          return ok({ attachment_id: 4242, chunks_received: u.parts.length, title: a.title || '' });
        }
      }
      return reply(200, { jsonrpc: '2.0', id: msg.id, error: { code: -32601, message: 'Method not found' } });
    });
  });
  return new Promise((resolveStart) => {
    server.listen(0, '127.0.0.1', () => {
      const url = `http://127.0.0.1:${server.address().port}/wp-json/ship-content/mcp`;
      const cfg = loadConfig({ SHIP_MCP_URL: url, SHIP_MCP_TOKEN: TOKEN, SHIP_MCP_BASIC_AUTH: ['gate', 'pw'].join(':'), SHIP_MCP_TIMEOUT_MS: '5000' });
      resolveStart({ url, cfg, log, close: () => new Promise((r) => server.close(r)), sessions });
    });
  });
}

const init = (id = 1) => JSON.stringify({ jsonrpc: '2.0', id, method: 'initialize', params: { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 't', version: '1' } } });

// ---- 送受信 ------------------------------------------------------------------

test('トークンで初期化・セッション・ツール一覧・通知・終了（Basic 認証も付ける）', async () => {
  const m = await startMock();
  try {
    const b = new Bridge(m.cfg);
    const r1 = JSON.parse(await b.handleLine(init()));
    assert.equal(r1.result.serverInfo.name, 'Mock');
    assert.match(b.sessionId, /^sess-/);
    assert.equal(b.protocolVersion, '2025-11-25');
    assert.equal(await b.handleLine(JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' })), null);
    const r2 = JSON.parse(await b.handleLine(JSON.stringify({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} })));
    assert.deepEqual(r2.result.tools.map((t) => t.name), ['ship-content-list-post-types', 'ship-content-prepare-upload', LOCAL_UPLOAD_TOOL]);
    await b.close();
    assert.equal(m.sessions.size, 0);
    assert.equal(m.log.at(-1).method, 'DELETE');
    assert.ok(m.log.every((l) => l.auth === BASIC), 'Basic 認証は Authorization で送る');
    assert.ok(m.log.every((l) => l.token === TOKEN), 'トークンは X-Ship-MCP-Token で送る');
  } finally {
    await m.close();
  }
});

test('違うトークンは、サーバーの断りをそのまま伝える', async () => {
  const m = await startMock();
  try {
    const bad = new Bridge(loadConfig({ SHIP_MCP_URL: m.url, SHIP_MCP_TOKEN: 'smcp_k0123456789abcdef_' + 'B'.repeat(43) }));
    const e = JSON.parse(await bad.handleLine(init()));
    assert.equal(e.error.code, -32003);
    assert.match(e.error.message, /MCP-002/);
  } finally {
    await m.close();
  }
});

test('サーバーの Basic 認証の 401・転送は、分かる言葉で返す', async () => {
  for (const [mode, re] of [['basic401', /Basic 認証/], ['redirect', /転送/]]) {
    const m = await startMock({ mode });
    try {
      const out = JSON.parse(await new Bridge(m.cfg).handleLine(init()));
      assert.equal(out.error.code, -32001);
      assert.match(out.error.message, re);
    } finally {
      await m.close();
    }
  }
});

test('つながるかの確かめ（probe）は、ツールの名前を返して終わる', async () => {
  const m = await startMock();
  try {
    const r = await probe({ SHIP_MCP_URL: m.url, SHIP_MCP_TOKEN: TOKEN });
    assert.equal(r.server.name, 'Mock');
    assert.ok(r.tools.includes(LOCAL_UPLOAD_TOOL));
    assert.equal(m.sessions.size, 0);
  } finally {
    await m.close();
  }
});

// ---- 設定 --------------------------------------------------------------------

test('設定の誤りを止める（足りない・トークンの形・URL・Basic 認証）。空の欄の「${…}」は無視', () => {
  const url = 'https://example.invalid/wp-json/ship-content/mcp';
  const cfg = loadConfig({ SHIP_MCP_URL: url, SHIP_MCP_TOKEN: ` ${TOKEN} `, SHIP_MCP_UPLOAD_DIRS: '${user_config.photo_dir}', SHIP_MCP_BASIC_AUTH: '${user_config.basic}' });
  assert.equal(cfg.token, TOKEN);
  assert.equal(cfg.keyId, 'k0123456789abcdef');
  assert.equal(cfg.basic, '');
  assert.equal(cfg.uploadRoots.length, 1, '欄が空なら既定（ホーム）');
  assert.throws(() => loadConfig({ SHIP_MCP_URL: url }), /足りません/);
  assert.throws(() => loadConfig({ SHIP_MCP_URL: url, SHIP_MCP_TOKEN: '${user_config.token}' }), /足りません/);
  assert.throws(() => loadConfig({ SHIP_MCP_TOKEN: TOKEN }), /足りません/);
  assert.throws(() => loadConfig({ SHIP_MCP_URL: url, SHIP_MCP_TOKEN: 'abc' }), /トークンの形/);
  assert.throws(() => loadConfig({ SHIP_MCP_URL: 'https://u:p@example.invalid/x', SHIP_MCP_TOKEN: TOKEN }), /ID・パスワード/);
  assert.throws(() => loadConfig({ SHIP_MCP_URL: 'ftp://example.invalid/', SHIP_MCP_TOKEN: TOKEN }), /http/);
  assert.throws(() => loadConfig({ SHIP_MCP_URL: url, SHIP_MCP_TOKEN: TOKEN, SHIP_MCP_BASIC_AUTH: 'nocolon' }), /ID:パスワード/);
});

test('コマンド：--version と、知らないコマンドは止める（秘密を画面に出さない）', () => {
  const v = spawnSync(process.execPath, [bridgeFile, '--version']);
  assert.equal(v.status, 0);
  assert.match(v.stdout.toString(), /^\d+\.\d+\.\d+/);
  const bad = spawnSync(process.execPath, [bridgeFile, 'setup'], { env: { ...process.env, SHIP_MCP_TOKEN: TOKEN } });
  assert.notEqual(bad.status, 0);
  assert.match(bad.stderr.toString(), /知らないコマンド/);
  assert.ok(!bad.stderr.toString().includes(TOKEN));
});

// ---- 手元の写真 ------------------------------------------------------------

test('写真の判定：画像の印と拡張子', () => {
  assert.equal(sniffImage(readFileSync(join(fixtures, 'synthetic_gps_orient6.jpg'))), 'image/jpeg');
  assert.equal(sniffImage(readFileSync(join(fixtures, 'not_image.jpg'))), null);
  const dir = realpathSync(mkdtempSync(join(tmpdir(), 'scm-img-')));
  copyFileSync(join(fixtures, 'synthetic.png'), join(dir, 'p.png'));
  copyFileSync(join(fixtures, 'synthetic.png'), join(dir, 'renamed.jpg'));
  copyFileSync(join(fixtures, 'not_image.jpg'), join(dir, 'text.jpg'));
  mkdirSync(join(dir, '.secret'));
  copyFileSync(join(fixtures, 'synthetic.png'), join(dir, '.secret', 'in-hidden.png'));
  assert.equal(checkLocalImage(join(dir, 'p.png'), [dir]).mime, 'image/png');
  assert.throws(() => checkLocalImage(join(dir, 'renamed.jpg'), [dir]), /拡張子と中身/);
  assert.throws(() => checkLocalImage(join(dir, 'text.jpg'), [dir]), /画像ではありません/);
  assert.throws(() => checkLocalImage(join(dir, '.secret', 'in-hidden.png'), [dir]), /隠し/);
  assert.throws(() => checkLocalImage(join(fixtures, 'synthetic.png'), [dir]), /このフォルダの写真は送れません/);
  assert.throws(() => checkLocalImage(join(dir, 'nothing.png'), [dir]), /見つかりません/);
  assert.throws(() => checkLocalImage(join(dir, '..', 'escape.png'), [dir]), /見つかりません|送れません/);
});

test('手元の写真を分割して送り、添付 ID を返す（ツール一覧にも出る）', async () => {
  const m = await startMock({ chunkSize: 300 });
  try {
    const b = new Bridge({ ...m.cfg, uploadRoots: [realpathSync(fixtures)] });
    await b.handleLine(init());
    const list = JSON.parse(await b.handleLine(JSON.stringify({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} })));
    assert.ok(list.result.tools.some((t) => t.name === LOCAL_UPLOAD_TOOL));
    const out = JSON.parse(await b.handleLine(JSON.stringify({ jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: LOCAL_UPLOAD_TOOL, arguments: { post_type: 'works', path: join(fixtures, 'synthetic_gps_orient6.jpg'), title: '架空' } } })));
    assert.equal(out.result.isError, undefined);
    assert.equal(out.result.structuredContent.data.attachment_id, 4242);
    assert.equal(out.result.structuredContent.data.chunks_received, Math.ceil(statSync(join(fixtures, 'synthetic_gps_orient6.jpg')).size / 300));
    assert.ok(out.result.structuredContent.warnings.includes('公開の注意'));
  } finally {
    await m.close();
  }
});

test('同じ写真が登録済みなら、送らずに添付 ID を返す', async () => {
  const buf = readFileSync(join(fixtures, 'synthetic.png'));
  const m = await startMock({ existing: createHash('sha256').update(buf).digest('hex') });
  try {
    const b = new Bridge({ ...m.cfg, uploadRoots: [realpathSync(fixtures)] });
    await b.handleLine(init());
    const out = JSON.parse(await b.handleLine(JSON.stringify({ jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: LOCAL_UPLOAD_TOOL, arguments: { post_type: 'works', path: join(fixtures, 'synthetic.png') } } })));
    assert.equal(out.result.structuredContent.data.attachment_id, 777);
    assert.equal(out.result.structuredContent.data.already_uploaded, true);
  } finally {
    await m.close();
  }
});

test('手元の写真ツール：画像でない・使えない項目は送らない', async () => {
  const m = await startMock();
  try {
    const b = new Bridge({ ...m.cfg, uploadRoots: [realpathSync(fixtures)] });
    await b.handleLine(init());
    const call = async (args) => JSON.parse(await b.handleLine(JSON.stringify({ jsonrpc: '2.0', id: 9, method: 'tools/call', params: { name: LOCAL_UPLOAD_TOOL, arguments: args } }))).result;
    const r1 = await call({ post_type: 'works', path: join(fixtures, 'not_image.jpg') });
    assert.equal(r1.isError, true);
    assert.match(r1.content[0].text, /画像ではありません/);
    const r2 = await call({ post_type: 'works', path: join(fixtures, 'synthetic.png'), url: 'https://example.invalid/a.png' });
    assert.equal(r2.isError, true);
    assert.match(r2.content[0].text, /使えない項目/);
    assert.ok(!m.log.some((l) => l.body.includes('prepare-upload')), '拒否したときはサーバーに送らない');
  } finally {
    await m.close();
  }
});
