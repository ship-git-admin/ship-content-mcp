#!/usr/bin/env node
// Ship Content MCP 中継プログラム（Claude デスクトップアプリの拡張機能の中身。Node.js 18 以上。外部のパッケージは使わない）
//
// AI からは、ふつうの MCP サーバー（標準入出力）に見える。受け取った MCP のメッセージに、管理画面で発行したトークン
// （X-Ship-MCP-Token ヘッダー）を付けて WordPress の MCP の入口へ送り、返事をそのまま AI に渡す。
// トークンは Authorization ヘッダーを使わないので、サーバーの Basic 認証（SHIP_MCP_BASIC_AUTH）と一緒に送れる。
//
// 使い方：
//   Claude デスクトップアプリ：管理画面からダウンロードした拡張機能（.mcpb）を入れ、設定の欄にトークンを貼る（Node.js は不要）。
//   node ship-content-mcp-bridge.mjs check   … つながるか試す（ツールの一覧を表示）
//   node ship-content-mcp-bridge.mjs         … 中継（AI の設定から起動する）
//
// 設定（環境変数）：
//   SHIP_MCP_URL          MCP の入口（https://（サイト）/wp-json/ship-content/mcp）
//   SHIP_MCP_TOKEN        管理画面で発行したトークン（smcp_…）
//   SHIP_MCP_BASIC_AUTH   サーバーの Basic 認証（ある場合だけ。ID:パスワード）
//   SHIP_MCP_TIMEOUT_MS   1回の通信の待ち時間（既定 120000）
//   SHIP_MCP_UPLOAD_DIRS  写真を送ってよいフォルダ（区切りは : 。既定はホームフォルダ。隠しフォルダの中は不可）
//
// 写真：AI には、手元のツール ship-content-upload-local-image を見せる。AI はファイルのパスを渡すだけで、
// 読み込み・分割・送信（prepare-upload → upload-chunk × N → finish-upload）はこのプログラムが行う。

import { createHash } from 'node:crypto';
import { readFileSync, realpathSync, statSync } from 'node:fs';
import { basename, delimiter, extname, isAbsolute, relative, resolve } from 'node:path';
import { homedir } from 'node:os';
import { createInterface } from 'node:readline';
import { fileURLToPath } from 'node:url';

export const VERSION = '0.9.60';
const PROTOCOL_VERSION = '2025-11-25';
export const TOKEN_RE = /^smcp_(k[0-9a-f]{16})_[A-Za-z0-9_-]{43}$/;

// ---- 設定 ------------------------------------------------------------------

function log(msg) {
  process.stderr.write(`[ship-content-mcp-bridge] ${msg}\n`);
}

// 空の値と、置き換えられずに残った「${…}」（拡張機能の設定の欄が空のとき）は、設定なしとみなす。
function envValue(env, k) {
  const v = env[k];
  return typeof v === 'string' && v.trim() !== '' && !v.trim().startsWith('${') ? v.trim() : '';
}

function expandHome(p) {
  return p === '~' || p.startsWith('~/') ? homedir() + p.slice(1) : p;
}

export function loadConfig(env = process.env) {
  const urlText = envValue(env, 'SHIP_MCP_URL');
  const token = envValue(env, 'SHIP_MCP_TOKEN');
  const missing = [];
  if (!urlText) missing.push('SHIP_MCP_URL');
  if (!token) missing.push('SHIP_MCP_TOKEN');
  if (missing.length) throw new Error(`設定が足りません：${missing.join(', ')}（拡張機能の設定の「トークン」の欄に、管理者から届いたトークンを貼ってください）`);
  const m = TOKEN_RE.exec(token);
  if (!m) throw new Error('トークンの形が違います（管理画面で発行した「smcp_」で始まる文字列を、前後の空白なしでそのまま貼ってください）');
  let url;
  try { url = new URL(urlText); } catch { throw new Error('SHIP_MCP_URL の形が違います'); }
  if (url.protocol !== 'https:' && url.protocol !== 'http:') throw new Error('SHIP_MCP_URL は http:// か https:// で始めてください');
  if (url.username || url.password) throw new Error('SHIP_MCP_URL に ID・パスワードを入れないでください（SHIP_MCP_BASIC_AUTH を使う）');
  const basicText = envValue(env, 'SHIP_MCP_BASIC_AUTH');
  let basic = '';
  if (basicText) {
    if (!basicText.includes(':')) throw new Error('SHIP_MCP_BASIC_AUTH は「ID:パスワード」の形にしてください');
    basic = 'Basic ' + Buffer.from(basicText, 'utf8').toString('base64');
  }
  const timeoutMs = Math.max(5000, Math.min(600000, Number(envValue(env, 'SHIP_MCP_TIMEOUT_MS') || 120000) || 120000));
  const dirs = envValue(env, 'SHIP_MCP_UPLOAD_DIRS');
  const uploadRoots = (dirs ? dirs.split(delimiter) : [homedir()])
    .filter(Boolean)
    .map((d) => { try { return realpathSync(resolve(expandHome(d))); } catch { return null; } })
    .filter(Boolean);
  if (url.protocol === 'http:') {
    log('注意：HTTP で接続します。中身（文章・写真・トークン）は暗号化されません。公開前の確認用のサイトだけで使ってください。');
  }
  return { url, keyId: m[1], token, basic, timeoutMs, uploadRoots };
}

// ---- 写真（手元のファイル） ---------------------------------------------------

export const LOCAL_UPLOAD_TOOL = 'ship-content-upload-local-image';
const LOCAL_MAX_BYTES = 100 * 1024 * 1024;
const EXT_MIME = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp' };

export function sniffImage(buf) {
  if (buf.length >= 3 && buf[0] === 0xff && buf[1] === 0xd8 && buf[2] === 0xff) return 'image/jpeg';
  if (buf.length >= 8 && buf.subarray(0, 8).equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]))) return 'image/png';
  if (buf.length >= 12 && buf.toString('latin1', 0, 4) === 'RIFF' && buf.toString('latin1', 8, 12) === 'WEBP') return 'image/webp';
  return null;
}

// 送ってよいファイルか（許されたフォルダの中・隠しフォルダでない・画像）。読み込んだ中身と MIME を返す。
export function checkLocalImage(path, roots) {
  if (typeof path !== 'string' || !path.trim()) throw new Error('path（写真のファイルのパス）を入れてください');
  let real;
  try { real = realpathSync(resolve(expandHome(path.trim()))); } catch { throw new Error('ファイルが見つかりません'); }
  const root = roots.find((r) => { const rel = relative(r, real); return rel && !rel.startsWith('..') && !isAbsolute(rel); });
  if (!root) throw new Error('このフォルダの写真は送れません（SHIP_MCP_UPLOAD_DIRS で許されたフォルダの中だけ）');
  if (relative(root, real).split(/[\\/]/).some((seg) => seg.startsWith('.'))) throw new Error('隠しフォルダ・隠しファイルの中身は送れません');
  const st = statSync(real);
  if (!st.isFile()) throw new Error('ファイルではありません');
  if (st.size <= 0 || st.size > LOCAL_MAX_BYTES) throw new Error('ファイルの大きさが範囲外です');
  const buf = readFileSync(real);
  const mime = sniffImage(buf);
  const extMime = EXT_MIME[extname(real).slice(1).toLowerCase()];
  if (!mime) throw new Error('JPEG・PNG・WebP の画像ではありません');
  if (extMime !== mime) throw new Error(`拡張子と中身の形式が合いません（中身は ${mime}）`);
  return { real, buf, mime, name: basename(real) };
}

const LOCAL_TOOL_DEF = {
  name: LOCAL_UPLOAD_TOOL,
  title: '手元の写真をサイトに送る',
  description: 'Upload a photo file from this computer（制作担当者のパソコンにある写真（JPEG・PNG・WebP）をサイトに送る）。path にファイルのパスを渡すだけでよい（読み込み・分割・送信はこのプログラムが行う。AI が写真の中身を読む必要はない）。返った attachment_id を stage-photo に渡し、view-photo（area=check）で確かめ、edit-photo で隠す・仕上げてから register-photo で登録して、その attachment_id を使う。',
  inputSchema: {
    type: 'object',
    properties: {
      post_type: { type: 'string', description: '使う投稿タイプ（list-post-types の name）' },
      path: { type: 'string', description: '写真のファイルのパス（~ 可）' },
      title: { type: 'string', maxLength: 200 },
      alt: { type: 'string', maxLength: 300, description: '代替テキスト（写真の内容を短く。お客様の名前・住所は入れない）' },
      attach_to_post_id: { type: 'integer', minimum: 1, description: '任意。同じ投稿タイプの下書きに添付するとき' },
    },
    required: ['post_type', 'path'],
    additionalProperties: false,
  },
  annotations: { title: '手元の写真をサイトに送る', readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
};

// ---- 送受信 ----------------------------------------------------------------

export class Bridge {
  constructor(config, fetchImpl = globalThis.fetch) {
    this.cfg = config;
    this.fetch = fetchImpl;
    this.sessionId = '';
    this.protocolVersion = '';
  }

  async send(method, bodyText) {
    const body = Buffer.from(bodyText ?? '', 'utf8');
    const headers = {
      Accept: 'application/json, text/event-stream',
      'User-Agent': `ship-content-mcp-bridge/${VERSION}`,
      'X-Ship-MCP-Token': this.cfg.token,
    };
    if (method !== 'DELETE') headers['Content-Type'] = 'application/json';
    if (this.sessionId) headers['Mcp-Session-Id'] = this.sessionId;
    if (this.protocolVersion) headers['MCP-Protocol-Version'] = this.protocolVersion;
    if (this.cfg.basic) headers.Authorization = this.cfg.basic;

    let res;
    try {
      res = await this.fetch(this.cfg.url, {
        method, headers, body: method === 'DELETE' ? undefined : body, redirect: 'manual', signal: AbortSignal.timeout(this.cfg.timeoutMs),
      });
    } catch (e) {
      return { ok: false, message: `サイトにつながりません（${e?.name === 'TimeoutError' ? '時間切れ' : e?.message || e}）` };
    }
    const resBody = Buffer.from(await res.arrayBuffer());
    // WordPress の JSON でない返事（サーバーの Basic 認証・転送・見つからない）だけを、分かる言葉にする。
    const json = (res.headers.get('content-type') || '').includes('json');
    if ((res.status >= 300 && res.status < 400) || ((res.status === 401 || res.status === 403 || res.status === 404) && !json)) {
      return { ok: false, status: res.status, message: plainMessage(res.status) };
    }
    const resSession = res.headers.get('mcp-session-id') || '';
    if (resSession) this.sessionId = resSession;
    return { ok: true, status: res.status, body: resBody };
  }

  // MCP のメッセージ1つ（JSON の1行）を送り、AI に返す行（なければ null）を返す。
  async handleLine(line) {
    let msg;
    try {
      msg = JSON.parse(line);
    } catch {
      return rpcError(null, -32700, 'JSON として読めません');
    }
    const isRequest = msg && typeof msg === 'object' && typeof msg.method === 'string' && msg.id !== undefined && msg.id !== null;
    if (isRequest && msg.method === 'tools/call' && msg.params?.name === LOCAL_UPLOAD_TOOL) {
      return JSON.stringify({ jsonrpc: '2.0', id: msg.id, result: await this.localUpload(msg.params.arguments || {}) });
    }
    const r = await this.send('POST', JSON.stringify(msg));
    if (!r.ok) return isRequest ? rpcError(msg.id, -32001, r.message) : (log(r.message), null);
    if (r.status === 202 || r.body.length === 0) return null;
    let out;
    try {
      out = JSON.parse(r.body.toString('utf8'));
    } catch {
      return isRequest ? rpcError(msg.id, -32002, `サーバーの返事が JSON ではありません（HTTP ${r.status}）`) : null;
    }
    if (out && typeof out === 'object' && out.jsonrpc === '2.0') {
      if (isRequest && msg.method === 'initialize' && out.result?.protocolVersion) {
        this.protocolVersion = String(out.result.protocolVersion);
      }
      // サーバーが写真の転送に対応していれば、手元の写真のツールを一覧に足す。
      if (isRequest && msg.method === 'tools/list' && Array.isArray(out.result?.tools) && out.result.tools.some((t) => t.name === 'ship-content-prepare-upload')) {
        out.result.tools.push(LOCAL_TOOL_DEF);
      }
      return JSON.stringify(out);
    }
    // REST のエラー（{code, message, data}）を JSON-RPC のエラーにする。
    if (!isRequest) return null;
    const text = typeof out?.message === 'string' ? out.message : 'サーバーが拒否しました';
    return rpcError(msg.id, -32003, `${text}（HTTP ${r.status}${out?.code ? '、' + out.code : ''}）`);
  }

  // サーバーのツールを、この中継プログラムから呼ぶ（写真の転送用）。
  async callServerTool(name, args) {
    this.seq = (this.seq || 0) + 1;
    const r = await this.send('POST', JSON.stringify({ jsonrpc: '2.0', id: `bridge-${this.seq}`, method: 'tools/call', params: { name, arguments: args } }));
    if (!r.ok) return { ok: false, message: r.message };
    let out;
    try { out = JSON.parse(r.body.toString('utf8')); } catch { return { ok: false, message: `返事が JSON ではありません（HTTP ${r.status}）` }; }
    if (out.error) return { ok: false, message: out.error.message || 'エラー' };
    const res = out.result || {};
    const text = (res.content || []).map((c) => c.text || '').join('');
    if (res.isError) return { ok: false, message: text || 'エラー' };
    let body = res.structuredContent;
    if (!body) { try { body = JSON.parse(text); } catch { body = null; } }
    return { ok: true, body };
  }

  async localUpload(args) {
    const fail = (message) => ({ isError: true, content: [{ type: 'text', text: JSON.stringify({ ok: false, error: { code: 'MEDIA-001', message } }) }] });
    const allowed = ['post_type', 'path', 'title', 'alt', 'attach_to_post_id'];
    const extra = Object.keys(args).filter((k) => !allowed.includes(k));
    if (extra.length) return fail(`使えない項目があります：${extra.join(', ')}`);
    if (typeof args.post_type !== 'string' || !args.post_type) return fail('post_type を入れてください');
    let file;
    try { file = checkLocalImage(args.path, this.cfg.uploadRoots || []); } catch (e) { return fail(e.message); }
    const sha = createHash('sha256').update(file.buf).digest('hex');
    const prep = await this.callServerTool('ship-content-prepare-upload', { post_type: args.post_type, filename: file.name, mime_type: file.mime, size_bytes: file.buf.length, sha256: sha });
    if (!prep.ok) return fail(prep.message);
    const warnings = [...(prep.body?.warnings || [])];
    let data = prep.body?.data || {};
    if (!data.already_uploaded) {
      const sid = data.upload_session_id;
      const size = Number(data.chunk_size);
      const count = Number(data.chunks);
      if (!sid || !(size > 0) || count !== Math.ceil(file.buf.length / size)) return fail('サーバーの返事（分割の大きさ）が合いません');
      for (let i = 0; i < count; i++) {
        const part = file.buf.subarray(i * size, Math.min(file.buf.length, (i + 1) * size));
        const args2 = { upload_session_id: sid, index: i, content_base64: part.toString('base64'), chunk_sha256: createHash('sha256').update(part).digest('hex') };
        let r = await this.callServerTool('ship-content-upload-chunk', args2);
        if (!r.ok) r = await this.callServerTool('ship-content-upload-chunk', args2); // 1回だけ送り直す（同じ中身なら受け付けられる）
        if (!r.ok) return fail(`分割 ${i + 1}/${count} を送れませんでした：${r.message}`);
      }
      const fin = { upload_session_id: sid };
      for (const k of ['title', 'alt', 'attach_to_post_id']) if (args[k] !== undefined) fin[k] = args[k];
      const done = await this.callServerTool('ship-content-finish-upload', fin);
      if (!done.ok) return fail(done.message);
      data = done.body?.data || {};
      warnings.push(...(done.body?.warnings || []));
    }
    const body = { ok: true, data: { ...data, file: file.name, bytes: file.buf.length }, warnings: [...new Set(warnings)] };
    return { content: [{ type: 'text', text: JSON.stringify(body) }], structuredContent: body };
  }

  async close() {
    if (!this.sessionId) return;
    const r = await this.send('DELETE', '');
    if (!r.ok) log(`終了の連絡ができませんでした：${r.message}`);
    this.sessionId = '';
  }
}

function plainMessage(status) {
  if (status >= 300 && status < 400) return `転送（リダイレクト）には従いません（HTTP ${status}）。入口の URL（http と https、www の有無）を確かめてください。`;
  if (status === 401) return 'サーバーの Basic 認証で止まった可能性があります（HTTP 401）。管理者に、プラグインの入口の例外（.htaccess）か、拡張機能の Basic 認証を確かめてもらってください。';
  if (status === 403) return 'サーバーに断られました（HTTP 403）。管理者に、接続元の IP の制限やサーバーの設定を確かめてもらってください。';
  return 'MCP の入口が見つかりません（HTTP 404）。管理者に、プラグインが有効か・「MCP を受け付ける」がオンかを確かめてもらってください。';
}

function rpcError(id, code, message) {
  return JSON.stringify({ jsonrpc: '2.0', id: id ?? null, error: { code, message } });
}

// ---- コマンド ----------------------------------------------------------------

// つながるか確かめる（初期化 → ツールの一覧 → 終了）。
export async function probe(env, fetchImpl) {
  const bridge = new Bridge(loadConfig(env), fetchImpl);
  try {
    const init = await bridge.handleLine(JSON.stringify({
      jsonrpc: '2.0', id: 1, method: 'initialize',
      params: { protocolVersion: PROTOCOL_VERSION, capabilities: {}, clientInfo: { name: 'ship-content-mcp-bridge-check', version: VERSION } },
    }));
    const initObj = JSON.parse(init);
    if (initObj.error) throw new Error(`初期化できません：${initObj.error.message}`);
    await bridge.handleLine(JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }));
    const list = JSON.parse(await bridge.handleLine(JSON.stringify({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} })));
    if (list.error) throw new Error(`ツールの一覧を取れません：${list.error.message}`);
    return { server: initObj.result?.serverInfo ?? {}, protocol: initObj.result?.protocolVersion ?? '?', tools: (list.result?.tools ?? []).map((t) => t.name) };
  } finally {
    await bridge.close();
  }
}

async function check() {
  const r = await probe(process.env);
  process.stdout.write(`接続できました：${r.server.name ?? '?'} ${r.server.version ?? ''}（MCP ${r.protocol}）\n`);
  for (const t of r.tools) process.stdout.write(`- ${t}\n`);
}

async function serve() {
  const bridge = new Bridge(loadConfig());
  const rl = createInterface({ input: process.stdin, crlfDelay: Infinity });
  let chain = Promise.resolve();
  rl.on('line', (line) => {
    if (!line.trim()) return;
    chain = chain.then(async () => {
      const out = await bridge.handleLine(line);
      if (out !== null) process.stdout.write(out + '\n');
    }).catch((e) => log(`処理できませんでした：${e?.message || e}`));
  });
  rl.on('close', () => {
    chain.then(() => bridge.close()).finally(() => process.exit(0));
  });
}

async function main() {
  const [cmd] = process.argv.slice(2);
  try {
    if (cmd === 'check') return await check();
    if (cmd === '--version') return process.stdout.write(VERSION + '\n');
    if (cmd && cmd !== 'serve') throw new Error(`知らないコマンドです：${cmd}（使えるのは check と --version）`);
    return await serve();
  } catch (e) {
    log(e?.message || String(e));
    process.exit(1);
  }
}

const isMain = process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isMain) main();
