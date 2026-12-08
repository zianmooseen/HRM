#!/usr/bin/env python3
"""Independent Decimal arithmetic, no imports from the PHP application."""
from decimal import Decimal as D, ROUND_HALF_UP
from datetime import date
import json,pathlib
p=pathlib.Path(__file__).parent/'fixtures/calculations.json'; f=json.loads(p.read_text())
def money(v):return str(v.quantize(D('.01'),rounding=ROUND_HALF_UP))
for r in f['sick']:
 # Sum each day independently rather than reuse the production tier splitter.
 paid=sum((D(r['daily'])*(D(1) if day<=15 else D('.5') if day<=45 else D(0)) for day in range(r['used']+1,r['used']+r['days']+1)),D(0))
 assert money(paid)==r['gross'],r['id']
 assert money(D(r['days'])*D(r['daily'])-paid)==r['deduction'],r['id']
for r in f['gratuity']:
 years=D(r['days'])/D(365)
 amount=D(0) if years<1 else min((min(years,D(5))*21+max(years-5,D(0))*30)*100,D(72000))
 assert money(amount)==r['amount'],r['id']
for r in f['payroll']:
 start=max(date.fromisoformat(r['hire']),date.fromisoformat(r['start']));end=date.fromisoformat(r['end'])
 days=max(0,(end-start).days+1)
 assert money(D(9000)/30*days)==r['expected'],r['id']
print('13 independent Decimal fixtures verified; not a legal applicability certification.')
