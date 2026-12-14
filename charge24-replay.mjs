// Offline only. No network, cache writes or notifications.
// node charge24-replay.mjs catalog.json documents.json <as-of-ms> <ttl-ms>
// Input: Bosh /api/stations response and a flat array of point documents.
// Reported availability is historical, never a release signal for the radar.
import {readFileSync} from 'node:fs';
import {pathToFileURL} from 'node:url';

export function replayCharge24(catalog, documents, now, ttl) {
  if (![now, ttl].every(n => Number.isSafeInteger(n) && n > 0)) throw Error('Expected positive milliseconds');
  const ports = new Map(), latest = new Map();
  const stats = {accepted:0, duplicate:0, conflict:0, older:0, invalid:0, unmatched:0};
  for (const s of catalog.stations) {
    if (s.operator !== 'Charge24') continue;
    ports.set(s.id, new Map(s.connectors.map(c => [String(c.id), 'UNKNOWN'])));
  }
  for (const p of documents) {
    const key = 'charge24:' + p?.id;
    if (!ports.has(key)) { stats.unmatched++; continue; }
    if (!Number.isSafeInteger(p.updatedAt) || p.updatedAt <= 0 || p.updatedAt > now) {
      stats.invalid++; continue;
    }
    const prev = latest.get(key);
    if (prev && prev.time > p.updatedAt) { stats.older++; continue; }
    const values = new Map();
    if (p.deleted !== true && Array.isArray(p.connectors)) {
      for (const c of p.connectors) {
        const id = String(c?.connectorId);
        if (!ports.get(key).has(id)) { stats.unmatched++; continue; }
        let state = 'UNKNOWN';
        if (p.status === 'off' || p.isOpen === false) state = 'UNAVAILABLE';
        else if (p.status === 'active' && p.isOpen === true) {
          state = new Map([['Available','AVAILABLE'], ['Charging','OCCUPIED'],
            ['Finishing','FINISHING'], ['Preparing','PREPARING'], ['Faulted','FAULTED'],
            ['Reserved','RESERVED'], ['Unavailable','UNAVAILABLE']]).get(c.status) ?? 'UNKNOWN';
        }
        values.set(id, values.has(id) ? 'UNKNOWN' : state);
      }
    }
    const signature = JSON.stringify([...values].sort());
    if (prev && prev.time === p.updatedAt) {
      if (prev.signature === signature) stats.duplicate++;
      else { prev.values.clear(); stats.conflict++; }
      continue;
    }
    latest.set(key, {time:p.updatedAt, values, signature});
    stats.accepted++;
  }
  const counts = {};
  for (const [key, station] of ports) {
    const sample = latest.get(key);
    for (const id of station.keys()) {
      const state = sample && now - sample.time < ttl ? sample.values.get(id) ?? 'UNKNOWN' : 'UNKNOWN';
      counts[state] = (counts[state] ?? 0) + 1;
    }
  }
  return {stations:ports.size, observed:latest.size, counts, stats};
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [, , catalog, docs, now, ttl] = process.argv;
  const read = file => JSON.parse(readFileSync(file,'utf8'));
  console.log(JSON.stringify(replayCharge24(read(catalog), read(docs), Number(now), Number(ttl))));
}
