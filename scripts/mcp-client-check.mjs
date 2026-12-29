import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { createInterface } from 'node:readline';
import { fileURLToPath } from 'node:url';

const scriptDir = dirname(fileURLToPath(import.meta.url));
const projectRoot = resolve(scriptDir, '..');
const binPath = resolve(projectRoot, 'bin', 'mcp-server');

async function runSession(messages) {
    const child = spawn('php', [binPath], {
        cwd: projectRoot,
        env: { ...process.env, API_TOKENS: 'node-check-secret|svc|t1|api:read' },
        stdio: ['pipe', 'pipe', 'pipe'],
    });

    const responses = [];
    let stderr = '';
    const rl = createInterface({ input: child.stdout, crlfDelay: Infinity });
    rl.on('line', (line) => {
        const trimmed = line.trim();
        if (trimmed === '') return;
        assert.equal(trimmed.includes('node-check-secret'), false, 'Token nunca pode vazar em STDOUT');
        const parsed = JSON.parse(trimmed);
        assert.equal(parsed.jsonrpc, '2.0');
        responses.push(parsed);
    });
    child.stderr.on('data', (chunk) => { stderr += chunk.toString('utf8'); });

    for (const msg of messages) {
        child.stdin.write(typeof msg === 'string' ? `${msg}\n` : `${JSON.stringify(msg)}\n`);
    }
    child.stdin.end();

    const exitCode = await new Promise((res, rej) => {
        child.on('error', rej);
        child.on('close', res);
    });
    rl.close();
    return { exitCode, stderr, responses };
}

for (const version of ['2025-06-18', '2025-03-26']) {
    const s = await runSession([
        { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: version } },
        { jsonrpc: '2.0', method: 'notifications/initialized' },
        { jsonrpc: '2.0', id: 2, method: 'ping' },
        { jsonrpc: '2.0', id: 3, method: 'tools/list' },
        { jsonrpc: '2.0', id: 4, method: 'tools/call', params: { name: 'api_health', arguments: {} } },
        { jsonrpc: '2.0', id: 5, method: 'tools/call', params: { name: 'api_list_endpoints', arguments: { auth: 'bearer' } } },
        { jsonrpc: '2.0', id: 6, method: 'tools/call', params: { name: 'api_list_endpoints', arguments: { auth: 'invalid' } } },
    ]);

    assert.equal(s.exitCode, 0, s.stderr);
    assert.equal(s.stderr.trim(), '', s.stderr);
    assert.equal(s.responses.length, 6);
    assert.equal(s.responses[0].result.protocolVersion, version);
    assert.deepEqual(s.responses[1].result, {});
    assert.equal(s.responses[2].result.tools.length, 2);
    assert.equal(s.responses[3].result.structuredContent.status, 'ok');
    assert.equal(s.responses[4].result.structuredContent.count, 2);
    assert.equal(s.responses[5].error.code, -32602);
}

const err = await runSession([
    { jsonrpc: '2.0', id: 1, method: 'tools/list' },
    '{invalido',
]);
assert.equal(err.exitCode, 0);
assert.equal(err.stderr.trim(), '');
assert.equal(err.responses[0].error.code, -32600);
assert.equal(err.responses[1].error.code, -32700);

console.log('Starter Kit API/MCP External Node Client Check OK.');
