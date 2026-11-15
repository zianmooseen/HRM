from __future__ import annotations

import json
import os
from dataclasses import dataclass
from pathlib import Path
from urllib.parse import urlparse

ROOT = Path(__file__).resolve().parents[2]
LEVELS = (
    'platform_admin', 'company_admin', 'hr_manager', 'payroll_manager',
    'branch_manager', 'department_manager', 'employee', 'custom_role',
    'unlinked_employee',
)


@dataclass
class Settings:
    frontend: str
    api: str
    accounts: dict
    browser: str = 'chrome'
    headed: bool = False
    allow_writes: bool = False
    timeout: float = 20
    remote: str = ''
    min_case_interval: float = 20

    @classmethod
    def load(cls, path: Path, **overrides):
        raw = json.loads(path.read_text())
        for field in ('frontend', 'api'):
            value = raw[field].rstrip('/')
            parsed = urlparse(value)
            if parsed.scheme not in ('http', 'https') or not parsed.netloc:
                raise ValueError(f'{field} must be an absolute HTTP(S) URL')
            raw[field] = value
        for level, account in raw['accounts'].items():
            if level not in LEVELS:
                raise ValueError(f'Unknown account level: {level}')
            # Expected grants are reviewed configuration, never inferred from /me.
            for probe in account.get('probes', []):
                if probe['status'] not in (200, 401, 403, 404):
                    raise ValueError('Read probe has unsupported expected status')
                if not probe['path'].startswith('/') or '://' in probe['path']:
                    raise ValueError('Read probes must use relative API paths')
        if float(raw.get('min_case_interval', 20)) < 0:
            raise ValueError('min_case_interval cannot be negative')
        raw.update({key: value for key, value in overrides.items() if value is not None})
        return cls(**raw)

    def password(self, account):
        return os.environ.get(account.get('password_env', ''), '')
