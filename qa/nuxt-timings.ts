import { appendFileSync } from 'node:fs';
import { performance } from 'node:perf_hooks';

// This plugin is installed only by the isolated QA build.
export default defineNitroPlugin((nitro) => {
  const started = new WeakMap<object, number>();
  nitro.hooks.hook('request', (event) => {
    const id = event.node.req.headers['x-hrm-qa-request-id'];
    if (typeof id !== 'string' || !/^[a-f0-9]{32}$/.test(id) || !process.env.TEN001_STATE) return;
    started.set(event, performance.now());
    appendFileSync(`${process.env.TEN001_STATE}/nuxt-timings.jsonl`, JSON.stringify({ id, phase: 'enter', at: Date.now() }) + '\n');
  });
  nitro.hooks.hook('afterResponse', (event) => {
    const start = started.get(event);
    if (start === undefined) return;
    appendFileSync(`${process.env.TEN001_STATE}/nuxt-timings.jsonl`, JSON.stringify({
      id: event.node.req.headers['x-hrm-qa-request-id'], phase: 'finish',
      at: Date.now(), ms: performance.now() - start, status: event.node.res.statusCode,
    }) + '\n');
  });
});
