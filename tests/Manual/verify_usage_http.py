#!/usr/bin/env python3
"""Exercise POST /usage against a disposable, freshly seeded local MySQL application.

Use a fresh Redis prefix and a multi-worker local PHP server. This script inserts
usage and a renewal customer into the disposable database. Do not use a real tenant.
"""
import argparse
import concurrent.futures
import datetime as dt
import json
import re
import subprocess
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--url', default='http://127.0.0.1:8091')
parser.add_argument('--database', required=True)
args = parser.parse_args()
if not re.fullmatch(r'billing_metering_usage_verify(?:_[a-zA-Z0-9]+)?', args.database):
    parser.error('Use a disposable billing_metering_usage_verify database.')
if urllib.parse.urlparse(args.url).hostname not in ('127.0.0.1', 'localhost'):
    parser.error('Use a local HTTP server.')

ALPHA = 'billing-demo-alpha-local-only-2026'
BETA = 'billing-demo-beta-local-only-2026'
RUN = 'http-' + uuid.uuid4().hex[:12]


def sql(query):
    result = subprocess.check_output(['mysql', '-uroot', '-N', '-B', args.database, '-e', query], text=True)
    return result.strip().splitlines()


def request(key, payload, merchant_key=ALPHA):
    headers = {'Content-Type': 'application/json', 'Accept': 'application/json'}
    if merchant_key is not None:
        headers['X-API-Key'] = merchant_key
    if key is not None:
        headers['Idempotency-Key'] = key
    req = urllib.request.Request(args.url.rstrip('/') + '/usage', json.dumps(payload).encode(), headers)
    try:
        response = urllib.request.urlopen(req, timeout=20)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        text = response.read().decode()
        return response.status, json.loads(text), dict(response.headers)


def expect(label, response, status):
    if response[0] != status:
        raise AssertionError(f'{label}: expected {status}, got {response[0]} {response[1]}')
    print(f'PASS {label}: HTTP {status}')
    return response[1]


def count_key(merchant_id, key):
    return int(sql(f"SELECT COUNT(*) FROM usage_events WHERE merchant_id={merchant_id} AND idempotency_key='{key}'")[0])


def concurrent_calls(payloads, key, merchant_key=ALPHA):
    barrier = threading.Barrier(len(payloads))
    def submit(payload):
        barrier.wait()
        return request(key, payload, merchant_key)
    with concurrent.futures.ThreadPoolExecutor(max_workers=len(payloads)) as executor:
        return list(executor.map(submit, payloads))


alpha_id, alpha_customer, alpha_start = sql("SELECT c.merchant_id,c.id,DATE_FORMAT(b.starts_at,'%Y-%m-%dT%H:%i:%s.%fZ') FROM customers c JOIN billing_cycles b ON b.customer_id=c.id WHERE c.external_reference='steady' AND b.status='open' ORDER BY c.merchant_id LIMIT 1")[0].split('\t')
beta_id, beta_customer, beta_start = sql("SELECT c.merchant_id,c.id,DATE_FORMAT(b.starts_at,'%Y-%m-%dT%H:%i:%s.%fZ') FROM customers c JOIN billing_cycles b ON b.customer_id=c.id WHERE c.external_reference='steady' AND b.status='open' ORDER BY c.merchant_id DESC LIMIT 1")[0].split('\t')
alpha_id, alpha_customer, beta_id, beta_customer = map(int, (alpha_id, alpha_customer, beta_id, beta_customer))
baseline = int(sql('SELECT COUNT(*) FROM usage_events')[0])
now = dt.datetime.now(dt.timezone.utc)
late = max(dt.datetime.fromisoformat(alpha_start), now - dt.timedelta(days=1))
payload = {'customer_id': alpha_customer, 'units': 17, 'occurred_at': late.isoformat(timespec='microseconds')}

expect('missing API key', request(RUN+'-auth', payload, None), 401)
expect('invalid API key', request(RUN+'-auth', payload, 'invalid-merchant-api-key-0000000'), 401)
expect('missing idempotency key', request(None, payload), 422)
expect('invalid units', request(RUN+'-negative', payload | {'units': -1}), 422)
expect('boolean units', request(RUN+'-boolean', payload | {'units': True}), 422)
expect('fractional units', request(RUN+'-fraction', payload | {'units': 1.5}), 422)
expect('future timestamp', request(RUN+'-future', payload | {'occurred_at': (now+dt.timedelta(days=1)).isoformat()}), 422)
expect('invalid date', request(RUN+'-bad-date', payload | {'occurred_at': '2026-02-30T00:00:00Z'}), 422)
expect('spoofed merchant field', request(RUN+'-spoof', payload | {'merchant_id': beta_id}), 422)
expect('unknown customer', request(RUN+'-unknown', payload | {'customer_id': 999999999}), 404)
expect('another merchant customer', request(RUN+'-cross', payload | {'customer_id': beta_customer}), 404)

key = RUN+'-duplicate'
first = expect('valid late usage in open cycle', request(key, payload), 201)
repeat = expect('exact retry', request(key, payload), 201)
assert first == repeat and count_key(alpha_id, key) == 1
print('PASS retry returns identical body and stores one event')
equivalent = payload | {'occurred_at': late.astimezone(dt.timezone(dt.timedelta(hours=5, minutes=30))).isoformat(timespec='microseconds')}
assert expect('equivalent timezone retry', request(key, equivalent), 201) == first
expect('same key changed units', request(key, payload | {'units': 18}), 409)
assert count_key(alpha_id, key) == 1

parallel_key = RUN+'-concurrent'
replies = concurrent_calls([payload]*16, parallel_key)
assert all(reply[0] == 201 and reply[1] == replies[0][1] for reply in replies), replies
assert count_key(alpha_id, parallel_key) == 1
print('PASS 16 simultaneous identical requests: all HTTP 201, one stored event, identical results')

conflict_key = RUN+'-concurrent-conflict'
replies = concurrent_calls([payload, payload | {'units': 19}], conflict_key)
assert sorted(reply[0] for reply in replies) == [201,409], replies
assert count_key(alpha_id, conflict_key) == 1
print('PASS simultaneous conflicting payloads: HTTP 201/409, one stored event')

closed_customer, closed_units, closed_at, closed_key, closed_id = sql(f"SELECT e.customer_id,e.units,DATE_FORMAT(e.occurred_at,'%Y-%m-%dT%H:%i:%s.%fZ'),e.idempotency_key,e.id FROM usage_events e JOIN billing_cycles b ON b.id=e.billing_cycle_id WHERE e.merchant_id={alpha_id} AND b.status='invoiced' ORDER BY e.id LIMIT 1")[0].split('\t')
closed_payload = {'customer_id': int(closed_customer), 'units': int(closed_units), 'occurred_at': closed_at}
expect('new late event in invoiced cycle', request(RUN+'-closed', closed_payload), 409)
closed_replay = expect('accepted retry after invoice', request(closed_key, closed_payload), 201)
assert closed_replay['data']['id'] == int(closed_id)
expect('changed retry after invoice', request(closed_key, closed_payload | {'units': int(closed_units)+1}), 409)

# A missing cycle for an existing entitlement may be created once, under an exclusive customer lock.
renewal_customer = int(sql(f"INSERT INTO customers (merchant_id,external_reference,name,active) VALUES ({alpha_id},'{RUN}-renewal','HTTP renewal fixture',1); SELECT LAST_INSERT_ID();")[0])
price_id = int(sql(f"SELECT id FROM plan_versions WHERE merchant_id={alpha_id} AND billing_interval='monthly' ORDER BY id LIMIT 1")[0])
sql(f"INSERT INTO subscriptions (merchant_id,customer_id,plan_version_id,starts_at) VALUES ({alpha_id},{renewal_customer},{price_id},'2025-01-01 00:00:00');")
renewal_payload = payload | {'customer_id': renewal_customer}
expect('missing past cycle does not get reopened', request(RUN+'-missing-past', renewal_payload | {'occurred_at': closed_at}), 409)
renewal_key = RUN+'-renewal'
replies = concurrent_calls([renewal_payload]*8, renewal_key)
assert all(reply[0] == 201 and reply[1] == replies[0][1] for reply in replies), replies
assert count_key(alpha_id, renewal_key) == 1
# Earlier unbilled periods are created too, so the subscription is covered once with no gap or overlap.
cycles = [row.split('\t') for row in sql(f'SELECT starts_at,ends_at FROM billing_cycles WHERE merchant_id={alpha_id} AND customer_id={renewal_customer} ORDER BY starts_at')]
assert cycles[0][0].startswith('2025-01-01 00:00:00'), cycles[0]
assert all(left[1] == right[0] for left, right in zip(cycles, cycles[1:])), cycles
assert int(sql(f'SELECT COUNT(*) FROM billing_cycles b JOIN usage_events e ON e.occurred_at >= b.starts_at AND e.occurred_at < b.ends_at WHERE b.merchant_id={alpha_id} AND b.customer_id={renewal_customer} AND e.merchant_id={alpha_id} AND e.idempotency_key=\'{renewal_key}\'')[0]) == 1
print(f'PASS 8 concurrent first-use requests: one current cycle, one event, {len(cycles)} contiguous periods')

# A completely separate key for the second merchant starts with an independent rate window.
beta_payload = {'customer_id': beta_customer, 'units': 3, 'occurred_at': beta_start}
beta_key = key  # The same idempotency key can be accepted independently by different merchants.
started = time.monotonic()
with concurrent.futures.ThreadPoolExecutor(max_workers=12) as executor:
    limited = list(executor.map(lambda _: request(beta_key, beta_payload, BETA), range(120)))
assert all(result[0] == 201 for result in limited), [(r[0],r[1]) for r in limited if r[0] != 201]
assert all(result[1] == limited[0][1] for result in limited)
rate_reply = request(beta_key, beta_payload, BETA)
expect('121st request within the rate window', rate_reply, 429)
assert rate_reply[2].get('Retry-After') is not None
assert count_key(beta_id, beta_key) == 1
assert count_key(alpha_id, beta_key) == 1
assert limited[0][1]['data']['id'] != first['data']['id']
print('PASS same idempotency key is independent between merchants')
print(f'PASS 120 admitted requests, one rejected, one stored event in {time.monotonic()-started:.2f}s')
expect('other merchant unaffected by rate limit', request(RUN+'-alpha-after-beta-limit', payload), 201)

# Verify the closing boundary separately from the already-invoiced case.
sql(f"UPDATE billing_cycles SET status='closing' WHERE id={first['data']['billing_cycle_id']} AND merchant_id={alpha_id};")
expect('new event in closing cycle', request(RUN+'-closing', payload), 409)
assert expect('accepted retry during closing', request(key, payload), 201) == first
assert int(sql('SELECT COUNT(*) FROM usage_events')[0]) - baseline == 6
print('PASS database grew by exactly six events across the complete verification')
