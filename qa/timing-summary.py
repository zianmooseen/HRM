#!/usr/bin/env python3
"""Summarize an isolated run without exposing request bodies, queries or cookies."""
import argparse
from collections import defaultdict
import json
import math
from pathlib import Path
import re
import statistics

ROUTES = {'/api/login', '/api/organization-scope', '/platform/companies', '/api/employees', '/api/employees/7001'}


def percentile(values, percentile):
    return round(sorted(values)[math.ceil(percentile * len(values)) - 1], 1) if values else None


def events(folder, filename):
    rows = defaultdict(dict)
    file = folder / filename
    if file.exists():
        for line in file.read_text().splitlines():
            event = json.loads(line)
            rows[event['id']][event['phase']] = event
    return rows


def milliseconds(value):
    try:
        return float(value) * 1000
    except ValueError:
        return None


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('evidence', type=Path)
    options = parser.parse_args()
    folder = options.evidence
    laravel = events(folder, 'laravel-timings.jsonl')
    nuxt = events(folder, 'nuxt-timings.jsonl')
    fpm = {}
    for line in (folder/'fpm-access.log').read_text().splitlines():
        parts = line.split()
        if len(parts) == 5 and re.fullmatch('[a-f0-9]{32}', parts[0]):
            fpm[parts[0]] = float(parts[-1])
    groups = defaultdict(list)
    for line in (folder/'nginx.log').read_text().splitlines():
        parts = line.split()
        if len(parts) != 12 or parts[2] not in ROUTES or not re.fullmatch('[a-f0-9]{32}', parts[8]):
            continue
        end, verb, route, status, total, upstream, _, _, key, connect, headers, _ = parts
        php = laravel[key].get('finish', {})
        node = nuxt[key].get('finish', {})
        groups[(verb, route)].append({'request_id': key, 'status': status, 'nginx_ms': milliseconds(total),
            'upstream_ms': milliseconds(upstream), 'connect_ms': milliseconds(connect), 'headers_ms': milliseconds(headers),
            'fpm_ms': fpm.get(key), 'laravel_ms': php.get('ms'), 'pgsql_ms': php.get('pgsql_ms'),
            'tenant_enter_ms': php.get('tenant_enter_ms'), 'tenant_restore_ms': php.get('tenant_restore_ms'),
            'nuxt_ms': node.get('ms'), 'laravel_entered': 'enter' in laravel[key], 'nuxt_entered': 'enter' in nuxt[key]})
    for (verb, route), rows in sorted(groups.items()):
        good = [row for row in rows if row['status'].startswith('2')]
        fields = [key for key in rows[0] if key.endswith('_ms')]
        summary = {}
        for field in fields:
            values = [r[field] for r in good if r[field] is not None]
            if values:
                summary[field] = {'n': len(values), 'median': round(statistics.median(values), 1),
                                  'p95': percentile(values, .95), 'max': round(max(values), 1)}
        notable = [row for row in rows if row['status'] == '499' or (row['nginx_ms'] or 0) > 5000]
        print(json.dumps({'method': verb, 'route': route, 'requests': len(rows), 'successful': len(good),
                          'successful_timings': summary, 'slow_or_disconnected': notable}))


if __name__ == '__main__':
    main()
